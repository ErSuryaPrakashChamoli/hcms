<?php

namespace App\Livewire\Resolution;

use App\Domain\Identity\Models\User;
use App\Domain\Organisation\Resolution\MasterCatalogue;
use App\Domain\Organisation\Resolution\MasterResolver;
use App\Domain\Organisation\Resolution\Models\MasterReferenceMapping;
use App\Domain\Organisation\Resolution\NameKey;
use App\Domain\Organisation\Resolution\ReferenceMappings;
use App\Domain\Organisation\Resolution\Resolution;
use App\Domain\Organisation\Resolution\ResolutionRefusedException;
use App\Domain\Organisation\Resolution\ResolutionReport;
use App\Domain\Organisation\Resolution\ResolutionSession;
use App\Domain\Organisation\Resolution\ResolutionStatus;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * The review of an upload's references (docs/architecture/name-resolution.md): each distinct name the file uses that is
 * not in HumIQ, once, however many rows use it, grouped by what it is (departments, units, divisions, companies …).
 *
 * Names first, in bulk (owner request 2026-12-02): the person decides every name (take a suggested record, pick
 * another, or add it as new), with one click per group where that is safe ("add the 12 departments not found as new",
 * "use the suggestion for all 4"), then applies all the decisions at once; the host checks the rows again ONCE. Nothing
 * is written until Apply, so a choice can be changed freely. Every action goes through ReferenceMappings, which re-checks
 * the person's rights, their access and the company's applicability; this component only presents and collects.
 *
 * Ask once (owner request 2026-12-03): a name is ONE question, whichever companies its rows are of, and every blank cell
 * of a column (empty, an Excel error, a formula with no answer) is one question too. The report's entries stay per company
 * and so do the choices ($decision, one per entry), because records belong to companies: choosing "Finance" takes each
 * company's own Finance. Where one company has no such record, the question splits and only that company is left to
 * answer; a person may also split a question to answer each company differently.
 *
 * The host page passes the session's report and the upload's scope (both locked: the browser cannot change them) and
 * re-checks the upload on `references-resolved` (once per Apply). With `namesFirst` (master uploads), the review is a
 * step of its own before the rows and offers "Continue to the rows" (`references-skipped`).
 *
 *     @livewire(\App\Livewire\Resolution\ReferenceReview::class, ['report' => $report, 'scope' => "employee_imports:{$id}"], key("refs-{$id}"))
 */
class ReferenceReview extends Component
{
    /** Picker options shown per entry; a master with more records is settled by its code in the file instead. */
    public const OPTIONS = 300;

    /** Names shown at a time; "Show more" adds as many again. Group actions cover every name of the group, shown or not. */
    public const PAGE = 100;

    /** A decision to add the name as a new record (otherwise a decision is the id of the record it means). */
    public const NEW = 'new';

    /** A decision to leave a column's blank cells blank. */
    public const NONE = 'none';

    /** @var array{scope?: ?string, entries?: list<array<string, mixed>>, overflow?: int, hidden?: array<string, int>} */
    #[Locked]
    public array $report = [];

    #[Locked]
    public ?string $scope = null;

    /** The review is the upload's first step (master uploads): it offers to continue to the rows without deciding. */
    #[Locked]
    public bool $namesFirst = false;

    /** Show every reference (matched ones too), not only those that need attention. */
    public bool $all = false;

    /** How many names are shown (raised by showMore() only). */
    #[Locked]
    public int $shown = self::PAGE;

    /**
     * entry key => what the name means: self::NEW, or the id of an existing record. Only a choice: nothing is written
     * until apply(), which checks every one again.
     *
     * @var array<string, int|string|null>
     */
    public array $decision = [];

    /** Keep the names mapped to existing records for every later upload (where the person may manage that list). */
    public bool $remember = false;

    /** The entry whose full list of records is open (one at a time: a list can hold hundreds). */
    public ?string $picking = null;

    /** @var array<string, true> questions answered company by company (ResolutionReport::question()) */
    #[Locked]
    public array $split = [];

    /** @var array<string, string> entry key => why Apply could not settle it */
    #[Locked]
    public array $failed = [];

    private ?ResolutionSession $session = null;

    /** @var array<string, bool> master|company => may create (one answer per request) */
    private array $creatable = [];

    /** @param  array{scope?: ?string, entries?: list<array<string, mixed>>, overflow?: int, hidden?: array<string, int>}  $report */
    public function mount(array $report = [], ?string $scope = null, bool $namesFirst = false): void
    {
        // Kept compact: the report travels with every click (a large file may name hundreds of people).
        $this->report = ResolutionReport::fromArray($report)->forReview()->toArray();
        $this->scope = $scope ?? ($this->report['scope'] ?? null);
        $this->namesFirst = $namesFirst;
    }

    // ---- choosing --------------------------------------------------------------------------------------------------

    /**
     * Choose what a name means, for every company that uses it: a record (its id), self::NEW, or self::NONE (blank cells).
     * The same choice again clears it.
     */
    public function decide(string $key, int|string $choice): void
    {
        $entry = $this->entry($key);
        if ($entry === null || ! $this->open($entry)) {
            return;
        }
        $choice = in_array($choice, [self::NEW, self::NONE], true) ? $choice : (int) $choice;
        if (($this->decision[$key] ?? null) == $choice && $this->decided($entry)) {
            $this->undecide($key);
        } else {
            $this->choose($entry, $choice);
        }
        $this->picking = null;
    }

    /** The list of records (a select) was used: the choice counts for every company of the question. */
    public function updatedDecision(mixed $value, ?string $key = null): void
    {
        $entry = $key === null ? null : $this->entry($key);
        if ($entry === null || ! $this->open($entry)) {
            return;
        }
        if ($value === null || $value === '') {
            $this->undecide($key);
        } else {
            $this->choose($entry, in_array($value, [self::NEW, self::NONE], true) ? $value : (int) $value);
        }
    }

    /** Clear the choice for one name. */
    public function undecide(string $key): void
    {
        $entry = $this->entry($key);
        foreach ($entry === null ? [] : $this->members($entry) as $member) {
            unset($this->decision[$member['key']], $this->failed[$member['key']]);
        }
        unset($this->decision[$key], $this->failed[$key]);
    }

    /** Answer a question company by company. */
    public function splitUp(string $key): void
    {
        $entry = $this->entry($key);
        if ($entry !== null && count($this->members($entry)) > 1) {
            $this->undecide($key);
            $this->split[$this->questionOf($entry)] = true;
            $this->regroup();
            $this->picking = null;
        }
    }

    /** Back to one answer for all its companies. */
    public function joinUp(string $key): void
    {
        $entry = $this->entry($key);
        if ($entry !== null) {
            unset($this->split[$this->questionOf($entry)]);
            $this->regroup();
            $this->undecide($key);
            $this->picking = null;
        }
    }

    /** Open (or close) the full list of records for one name. */
    public function pick(string $key): void
    {
        $this->picking = $this->picking === $key ? null : $key;
    }

    /**
     * One choice for a whole group (a master, or '*' for every name): "new" adds every name that matched nothing (no
     * similar record: a near miss is never added as new in bulk, it may be a typo), "suggested" takes the closest
     * suggestion of every near miss, "clear" forgets the group's choices.
     */
    public function decideAll(string $master, string $how): void
    {
        foreach ($this->questions() as $question) {
            if ($master !== '*' && $question['master'] !== $master) {
                continue;
            }
            if ($how === 'new' && $this->newable($question)) {
                $this->choose($question, self::NEW);
            } elseif ($how === 'suggested' && $this->suggestible($question)) {
                $this->choose($question, (int) $question['candidates'][0]['id']);
            } elseif ($how === 'clear') {
                $this->undecide($question['key']);
            }
        }
        $this->picking = null;
    }

    /**
     * Put a choice on every entry of the question. Where it cannot be kept for one company (no such record there, or it may
     * not be added there), that company stays open and the question splits, so what is left to answer is plain to see.
     *
     * @param  array<string, mixed>  $entry
     */
    private function choose(array $entry, int|string $choice): void
    {
        $members = $this->members($entry);
        $set = 0;
        foreach ($members as $member) {
            $mine = match (true) {
                $choice === self::NEW => $this->mayAdd($member) ? self::NEW : null,
                $choice === self::NONE => $this->mayLeaveBlank($member) ? self::NONE : null,
                default => $choice > 0 ? (count($members) === 1 ? $choice : $this->recordIn($member, $choice)) : null,
            };
            unset($this->failed[$member['key']], $this->decision[$member['key']]);
            if ($mine !== null) {
                $this->decision[$member['key']] = $mine;
                $set++;
            }
        }
        if ($set > 0 && $set < count($members)) {
            $this->split[$this->questionOf($entry)] = true;
            $this->regroup();
        }
    }

    /**
     * The record a choice means for one company: the record itself where it applies, else that company's own record of the
     * same name (the only one). Null when the company has none.
     *
     * @param  array<string, mixed>  $member
     */
    private function recordIn(array $member, int $id): ?int
    {
        $index = $this->session()->index($member['master']);
        $row = $index->find($id);
        $company = $member['company_id'] ?? null;
        if ($row === null || $company === null || $member['master'] === MasterCatalogue::EMPLOYEE || $index->appliesTo($id, (int) $company)) {
            return $id; // an id the person may not use is refused by Apply, with the reason
        }
        $same = array_values(array_filter($index->byName(NameKey::key($row['name']), $row['name']), fn (int $other) => $index->appliesTo($other, (int) $company)));
        $live = array_values(array_filter($same, fn (int $other) => $index->row($other)['live']));
        $same = $live !== [] ? $live : $same;

        return count($same) === 1 ? $same[0] : null;
    }

    // ---- applying --------------------------------------------------------------------------------------------------

    /**
     * Apply every choice: map the names to the records chosen (for this upload, or remembered), add the new ones (a name
     * of a list shared by companies — a designation, a grade — once, for every company that names it), then ask the host
     * to check the rows again, once. A choice that is refused (a right, a company, a name taken meanwhile) stays open
     * with the reason; the rest still count.
     */
    public function apply(): void
    {
        $catalogue = app(MasterCatalogue::class);
        $mappings = app(ReferenceMappings::class);
        $actor = $this->actor();
        $done = ['created' => 0, 'mapped' => [], 'blank' => []];
        $creates = [];
        foreach ($this->decision as $key => $choice) {
            $entry = $this->entry((string) $key);
            if ($entry === null || ! $this->open($entry) || $choice === null || $choice === '') {
                unset($this->decision[$key]);

                continue;
            }
            if ($choice === self::NEW) {
                $spec = $catalogue->for($entry['master']);
                $shared = $spec->ownerColumn === null && ! $spec->isEmployee() && ! $spec->isCompany();
                $creates[$shared ? $entry['master'].'|'.NameKey::key($this->value($entry)) : (string) $key][] = $entry;

                continue;
            }
            $value = $this->value($entry);
            $leave = $choice === self::NONE;
            try {
                $mappings->map($actor, $entry['master'], $value, $leave ? MasterReferenceMapping::LEFT_BLANK : (int) $choice, $entry['company_id'] ?? null, $this->scope, $this->remember && $this->canRemember($entry));
            } catch (ResolutionRefusedException $e) {
                $this->failed[$key] = $e->getMessage();

                continue;
            }
            $row = $leave ? null : $this->session()->index($entry['master'])->find((int) $choice);
            $this->settle((string) $key, (int) $choice, 'mapping', $leave ? 'Left blank' : ($row === null ? '#'.(int) $choice : $this->label($row)));
            $done[$leave ? 'blank' : 'mapped'][$this->questionOf($entry)] = true;
        }
        foreach ($creates as $entries) {
            $first = $entries[0];
            $name = $this->value($first);
            $companies = array_values(array_unique(array_filter(array_map(fn (array $e) => $e['company_id'] ?? null, $entries), fn ($id) => $id !== null)));
            try {
                foreach ($entries as $entry) {
                    if (! $this->mayAdd($entry)) {
                        throw new ResolutionRefusedException("You may not add {$entry['master_label']} records.");
                    }
                }
                $record = $mappings->create($actor, $first['master'], $name, $first['company_id'] ?? ($companies[0] ?? null), $first['code'] ?? null, companyIds: $companies);
            } catch (ResolutionRefusedException $e) {
                foreach ($entries as $entry) {
                    $this->failed[$entry['key']] = $e->getMessage();
                }

                continue;
            }
            $spec = $catalogue->for($first['master']);
            $code = $spec->codeColumn !== null ? $record->getAttribute($spec->codeColumn) : null;
            foreach ($entries as $entry) {
                $this->settle($entry['key'], (int) $record->getKey(), 'created', $name.($code ? " ({$code})" : ''));
            }
            $done['created']++;
        }

        $mapped = count($done['mapped']);
        $blank = count($done['blank']);
        $settled = $done['created'] + $mapped + $blank;
        $parts = array_filter([$done['created'] ? $done['created'].' added as new' : null, $mapped ? $mapped.' matched to existing records' : null, $blank ? $blank.' left blank' : null]);
        if ($this->failed !== []) {
            Notification::make()->warning()->title(count($this->failed).' name'.(count($this->failed) === 1 ? '' : 's').' could not be settled')
                ->body(($parts !== [] ? 'Done: '.implode(', ', $parts).'. ' : '').'The reason is shown under each one; the others count.')->persistent()->send();
        } elseif ($settled > 0) {
            Notification::make()->success()->title('Names settled: '.implode(', ', $parts))
                ->body('The rows are checked again with them'.($this->remember ? '; mappings are remembered for later uploads where you may.' : '.'))->send();
        }
        if ($settled > 0) {
            $this->session = null;
            $this->dispatch('references-resolved', scope: $this->scope, key: '', applied: true);
        }
    }

    /** Move on to the rows without deciding the rest (names-first review): rows that use them keep their errors. */
    public function continueToRows(): void
    {
        $this->dispatch('references-skipped', scope: $this->scope);
    }

    /** "Check again": the person added what was missing on its own screen; the host checks the file again. */
    public function checkAgain(): void
    {
        $this->session = null;
        $this->dispatch('references-resolved', scope: $this->scope, key: '', applied: false);
    }

    public function showMore(): void
    {
        $this->shown += self::PAGE;
    }

    // ---- what the view shows ---------------------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>> what needs attention first (the names most rows use first), then the rest; a
     *                                    name to decide is one line, whichever companies use it
     */
    public function entries(): array
    {
        $rest = array_filter($this->report['entries'] ?? [], fn (array $e) => ! $this->open($e) && ! $this->empty($e)
            // What needs attention, plus what was settled here (so the person sees the outcome of what they just did).
            && ($this->all || ! ResolutionStatus::from($e['status'])->ok() || in_array($e['via'] ?? null, ['mapping', 'created'], true)));
        $questions = array_filter($this->questions(), fn (array $q) => ! $this->empty($q));
        usort($rest, fn (array $a, array $b) => [! ResolutionStatus::from($a['status'])->reviewable(), $a['master_label'], -(int) $a['count'], (string) $a['supplied']]
            <=> [! ResolutionStatus::from($b['status'])->reviewable(), $b['master_label'], -(int) $b['count'], (string) $b['supplied']]);
        // The companies of a split question stay next to each other.
        usort($questions, fn (array $a, array $b) => [$a['master_label'], -$a['rows'], (string) $a['supplied'], $a['question'], (string) $a['company']]
            <=> [$b['master_label'], -$b['rows'], (string) $b['supplied'], $b['question'], (string) $b['company']]);

        return [...$questions, ...$rest];
    }

    /** @return list<array<string, mixed>> the columns with empty cells that may stay empty (each can be filled for all rows) */
    public function empties(): array
    {
        $empties = array_values(array_filter($this->questions(), fn (array $q) => $this->empty($q)));
        usort($empties, fn (array $a, array $b) => [$a['question'], (string) $a['company']] <=> [$b['question'], (string) $b['company']]);

        return $empties;
    }

    /** @var list<array<string, mixed>>|null the questions, worked out once per change of the report or of */
    private ?array $questions = null;

    /** @var array<string, list<array<string, mixed>>>|null question => its open entries */
    private ?array $openEntries = null;

    /** @var array<string, string> entry key => its question */
    private array $questionOf = [];

    /**
     * The questions: every open entry of the same name together (one per company when the question is split), as one entry
     * with the rows of all, the companies, the candidates of each and the most cautious status.
     *
     * @return list<array<string, mixed>>
     */
    public function questions(): array
    {
        if ($this->questions !== null) {
            return $this->questions;
        }
        $questions = [];
        foreach ($this->openEntries() as $question => $entries) {
            $split = isset($this->split[$question]);
            $rows = array_sum(array_map(fn (array $e) => (int) $e['count'], $entries));
            foreach ($split ? array_map(fn (array $e) => [$e], $entries) : [$entries] as $members) {
                $questions[] = $this->together($members) + ['question' => $question, 'rows' => $rows, 'is_split' => $split && count($entries) > 1];
            }
        }

        return $this->questions = $questions;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function openEntries(): array
    {
        if ($this->openEntries === null) {
            $this->openEntries = [];
            foreach ($this->report['entries'] ?? [] as $entry) {
                if ($this->open($entry)) {
                    $this->openEntries[$this->questionOf($entry)][] = $entry;
                }
            }
        }

        return $this->openEntries;
    }

    /** @param  array<string, mixed>  $entry */
    private function questionOf(array $entry): string
    {
        return $this->questionOf[$entry['key']] ??= $entry['question'] ?? ResolutionReport::question($entry);
    }

    /** After the report or $split changed. */
    private function regroup(): void
    {
        $this->questions = null;
        $this->openEntries = null;
    }

    /** @param  list<array<string, mixed>>  $members */
    private function together(array $members): array
    {
        $first = $members[0];
        $names = array_values(array_unique(array_map(fn (array $m) => (string) ($m['company'] ?? 'Any'), $members)));
        $more = count($names) - 3;
        $order = [ResolutionStatus::Ambiguous->value, ResolutionStatus::Suggested->value, ResolutionStatus::Unmatched->value, ResolutionStatus::Blank->value];
        usort($members, fn (array $a, array $b) => array_search($a['status'], $order, true) <=> array_search($b['status'], $order, true));
        $candidates = [];
        foreach ($members as $member) {
            foreach ($member['candidates'] ?? [] as $candidate) {
                // "Finance" of each company is one candidate: what it would mean for each member tells them apart.
                $means = count($members) === 1 ? (string) $candidate['id'] : implode('|', array_map(fn (array $m) => $this->recordIn($m, (int) $candidate['id']) ?? '', $members));
                $candidates[$means] ??= $candidate;
            }
        }

        return [
            'company' => implode(', ', array_slice($names, 0, 3)).($more > 0 ? " and {$more} more" : ''),
            'companies' => count($names), 'count' => array_sum(array_map(fn (array $m) => (int) $m['count'], $members)),
            'status' => $members[0]['status'], 'message' => $members[0]['message'] ?? null, 'candidates' => array_slice(array_values($candidates), 0, 4),
            'required' => in_array(true, array_column($members, 'required'), true),
        ] + $first;
    }

    /**
     * The open entries answered together with this one: its question, or itself when the question is split.
     *
     * @param  array<string, mixed>  $entry
     * @return list<array<string, mixed>>
     */
    private function members(array $entry): array
    {
        $question = $this->questionOf($entry);
        $members = $this->openEntries()[$question] ?? [];

        return isset($this->split[$question]) ? array_values(array_filter($members, fn (array $m) => $m['key'] === $entry['key'])) : $members;
    }

    /** Whether every company of the question has its answer. */
    public function decided(array $entry): bool
    {
        foreach ($members = $this->members($entry) as $member) {
            if (($this->decision[$member['key']] ?? '') === '') {
                return false;
            }
        }

        return $members !== [];
    }

    /** Why Apply could not settle the question (the first reason), or null. */
    public function failure(array $entry): ?string
    {
        foreach ($this->members($entry) as $member) {
            if (isset($this->failed[$member['key']])) {
                return $this->failed[$member['key']];
            }
        }

        return null;
    }

    /** A column's blank cells, as one question. */
    public function blank(array $entry): bool
    {
        return (bool) ($entry['blank'] ?? false);
    }

    /** Empty cells of an optional column: they may stay empty, so nothing waits for an answer. */
    public function empty(array $entry): bool
    {
        return $this->blank($entry) && $entry['status'] === ResolutionStatus::Blank->value && ($entry['via'] ?? null) === Resolution::VIA_EMPTY;
    }

    public function mayLeaveBlank(array $entry): bool
    {
        return $this->blank($entry) && ! $this->empty($entry) && ! ($entry['required'] ?? false);
    }

    /** The column a blank question is about ("Employment type"). */
    public function column(array $entry): string
    {
        return trim(mb_substr($this->value($entry), mb_strlen(ResolutionSession::NOTHING)));
    }

    /**
     * The names to decide, by what they are: label, how many names and rows, how many are chosen, and what the group
     * actions would cover (names that matched nothing, near misses with a suggestion).
     *
     * @return array<string, array{master: string, label: string, names: int, rows: int, decided: int, newable: int, suggested: int}>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->questions() as $question) {
            if ($this->empty($question)) {
                continue;
            }
            $g = &$groups[$question['master']];
            $g ??= ['master' => $question['master'], 'label' => $question['master_label'], 'names' => 0, 'rows' => 0, 'decided' => 0, 'newable' => 0, 'suggested' => 0];
            $g['names']++;
            $g['rows'] += (int) $question['count'];
            $g['decided'] += $this->decided($question) ? 1 : 0;
            $g['newable'] += $this->newable($question) ? 1 : 0;
            $g['suggested'] += $this->suggestible($question) ? 1 : 0;
            unset($g);
        }
        uasort($groups, fn (array $a, array $b) => [-$a['rows'], $a['label']] <=> [-$b['rows'], $b['label']]);

        return $groups;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $hidden = $this->report['hidden'] ?? [];
        // open_rows: the rows behind the names this review can settle (the banner and the tiles say the same number).
        // filled: empty cells of optional columns the person chose to fill (choices beyond the names to decide).
        $counts = ['matched' => (int) ($hidden['matched_count'] ?? 0), 'attention' => (int) ($hidden['attention_count'] ?? 0), 'settled' => 0, 'open' => 0, 'open_rows' => 0, 'decided' => 0, 'new' => 0, 'map' => 0, 'blank' => 0, 'filled' => 0, 'records' => 0, 'remember' => 0];
        foreach ($this->report['entries'] ?? [] as $e) {
            if ($this->empty($e)) {
                continue;
            }
            $counts[ResolutionStatus::from($e['status'])->ok() ? 'matched' : 'attention'] += (int) $e['count'];
            $counts['settled'] += in_array($e['via'] ?? null, ['mapping', 'created'], true) ? 1 : 0;
        }
        foreach ($this->questions() as $question) {
            $choice = $this->decided($question) ? $this->decision[$question['key']] : null;
            if ($this->empty($question)) {
                $counts['filled'] += $choice !== null ? 1 : 0;

                continue;
            }
            $counts['open']++;
            $counts['open_rows'] += (int) $question['count'];
            if ($choice !== null) {
                $counts['decided']++;
                $counts[match ($choice) {
                    self::NEW => 'new', self::NONE => 'blank', default => 'map'
                }]++;
                // A shared list's new name is one record; a company's own (a department) is one in each company.
                $counts['records'] += $choice !== self::NEW ? 0 : (app(MasterCatalogue::class)->for($question['master'])->ownerColumn === null ? 1 : count($this->members($question)));
                $counts['remember'] += is_int($choice) && ! $this->blank($question) ? 1 : 0;
            }
        }

        return $counts;
    }

    /** What the question's choice reads as ("Add as new", "Finance (FIN)"), or null when undecided. */
    public function choiceLabel(array $entry): ?string
    {
        if (! $this->decided($entry)) {
            return null;
        }
        $members = $this->members($entry);
        $choice = $this->decision[$members[0]['key']];
        if ($choice === self::NONE) {
            return 'Leave blank';
        }
        if ($choice === self::NEW) {
            $owned = app(MasterCatalogue::class)->for($entry['master'])->ownerColumn !== null && count($members) > 1;

            return 'Add '.$entry['supplied'].' as a new '.mb_strtolower($entry['master_label']).($owned ? ' in each company ('.$entry['company'].')' : '');
        }
        $verb = $this->blank($entry) ? 'Use ' : 'Means ';
        if (count(array_unique(array_map(fn (array $m) => (int) $this->decision[$m['key']], $members))) > 1) {
            $row = $this->session()->index($entry['master'])->find((int) $choice);

            return $verb.($row['name'] ?? '#'.(int) $choice).', each company’s own';
        }
        foreach ($entry['candidates'] ?? [] as $candidate) {
            if ((int) $candidate['id'] === (int) $choice) {
                return $verb.$candidate['name'].($candidate['code'] && $candidate['code'] !== $candidate['name'] ? ' ('.$candidate['code'].')' : '');
            }
        }
        $row = $this->session()->index($entry['master'])->find((int) $choice);

        return $verb.($row === null ? '#'.(int) $choice : $this->label($row));
    }

    /**
     * Records the person may pick for the question: those of its master they can see that apply to its companies, live
     * first. For several companies the same name in each is one line, those every company has come first, and one that
     * only some have says which.
     *
     * @param  array<string, mixed>  $entry
     * @return array<int, string>
     */
    public function options(array $entry): array
    {
        $members = $this->members($entry);
        if ($members === []) {
            return [];
        }
        $index = $this->session()->index($entry['master']);
        $rows = [];
        foreach ($index->suggestible() as $row) {
            $here = array_filter($members, fn (array $m) => ($m['company_id'] ?? null) === null || $index->appliesTo($row['id'], (int) $m['company_id']));
            if ($here === []) {
                continue;
            }
            if (count($members) === 1) {
                $rows[] = $row + ['missing' => 0, 'text' => $this->label($row)];

                continue;
            }
            $means = array_map(fn (array $m) => $this->recordIn($m, $row['id']), $members);
            $has = array_filter($means, fn (?int $id) => $id !== null);
            $only = array_values(array_unique(array_map(fn (array $m) => (string) ($m['company'] ?? 'Any'), array_intersect_key($members, $has))));
            $missing = count($members) - count($has);
            $rows[implode('|', array_map(fn (?int $id) => $id ?? '', $means))] ??= $row + ['missing' => $missing,
                'text' => (count(array_unique($has)) > 1 ? $row['name'] : $this->label($row)).($missing > 0 ? ' · only '.implode(', ', $only) : '')];
        }
        usort($rows, fn (array $a, array $b) => [$a['missing'], ! $a['live'], mb_strtolower($a['name'])] <=> [$b['missing'], ! $b['live'], mb_strtolower($b['name'])]);

        return array_column(array_map(fn (array $r) => ['id' => $r['id'], 'label' => $r['text'].($r['live'] ? '' : ' · inactive')], array_slice($rows, 0, self::OPTIONS)), 'label', 'id');
    }

    /** Whether the name may be added as new, for at least one of its companies. */
    public function canCreate(array $entry): bool
    {
        foreach ($this->members($entry) ?: [$entry] as $member) {
            if ($this->mayAdd($member)) {
                return true;
            }
        }

        return false;
    }

    /** Whether one entry's name may be added as new for its company. @param  array<string, mixed>  $entry */
    private function mayAdd(array $entry): bool
    {
        if ($this->blank($entry)) {
            return false; // there is no name to add
        }
        $catalogue = app(MasterCatalogue::class);
        $spec = $catalogue->for($entry['master']);
        if (! $spec->creatable || ! in_array($entry['status'], [ResolutionStatus::Unmatched->value, ResolutionStatus::Suggested->value], true)
            || ($spec->ownerColumn !== null && ($entry['company_id'] ?? null) === null)) {
            return false;
        }

        return $this->creatable[$spec->key.'|'.($entry['company_id'] ?? '')] ??= $catalogue->mayCreate($this->actor(), $spec, $entry['company_id'] ?? null);
    }

    /**
     * Names first (2026-11-26): where a value that is not on file can be added when the review cannot add it itself — a
     * list that carries rules (a leave type, a shift, a salary structure, a pay item …) is set up on its own screen, then
     * the file is checked again. Null when the person may not add one there, or for people (added by the employee upload).
     *
     * @param  array<string, mixed>  $entry
     * @return array{url: string, label: string}|null
     */
    public function setUp(array $entry): ?array
    {
        $spec = app(MasterCatalogue::class)->for($entry['master']);
        if ($spec->isEmployee() || $this->blank($entry) || $this->canCreate($entry)
            || ! in_array($entry['status'], [ResolutionStatus::Unmatched->value, ResolutionStatus::Suggested->value], true)) {
            return null;
        }

        return $this->setUpPages()[$spec->model] ?? null;
    }

    /** @param  array<string, mixed>  $entry */
    public function canRemember(array $entry): bool
    {
        $spec = app(MasterCatalogue::class)->for($entry['master']);

        return ! $this->blank($entry) && ! $spec->isEmployee() && $spec->permission !== null && $this->actor()->hasPermission($spec->permission, $entry['company_id'] ?? null);
    }

    /** Whether a name still waits for a decision this review can take (not already settled here). */
    public function open(array $entry): bool
    {
        return ($this->empty($entry) || ResolutionStatus::from($entry['status'])->reviewable()) && ! in_array($entry['via'] ?? null, ['mapping', 'created'], true);
    }

    public function render(): View
    {
        $entries = $this->entries();
        $hidden = $this->report['hidden'] ?? [];

        return view('livewire.resolution.reference-review', [
            'entries' => array_slice($entries, 0, $this->shown),
            'more' => max(0, count($entries) - $this->shown),
            'counts' => $this->counts(),
            'groups' => $this->groups(),
            'empties' => $this->empties(),
            // Left out of the screen altogether (forReview): too many to settle here; the file is corrected instead.
            'unlisted' => (int) ($hidden['attention'] ?? 0) + (int) ($this->report['overflow'] ?? 0),
            'unlistedMatched' => (int) ($hidden['matched'] ?? 0),
        ]);
    }

    // ---- internals -------------------------------------------------------------------------------------------------

    /** A question that matched nothing (nothing similar either), which the person may add: "add all as new" takes it. */
    private function newable(array $entry): bool
    {
        return $entry['status'] === ResolutionStatus::Unmatched->value && $this->canCreate($entry);
    }

    /** A near miss with a suggestion: "use the suggestions" takes the closest one. */
    private function suggestible(array $entry): bool
    {
        return $entry['status'] === ResolutionStatus::Suggested->value && ! empty($entry['candidates'][0]['id']);
    }

    private function value(array $entry): string
    {
        return (string) ($entry['value'] ?? $entry['name'] ?? '');
    }

    /** @var array<string, array{url: string, label: string}>|null model => where a record of it is added */
    private ?array $pages = null;

    /**
     * The screens on which the person may add records: each panel resource's create page (or its list, which adds in a
     * dialog), when the resource lets them create.
     *
     * @return array<string, array{url: string, label: string}>
     */
    private function setUpPages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $this->pages = [];
        $panel = Filament::getPanel('admin');
        foreach ($panel->getResources() as $resource) {
            try {
                $model = $resource::getModel();
                if (isset($this->pages[$model]) || ! $resource::canCreate()) {
                    continue;
                }
                $page = $resource::hasPage('create') ? 'create' : 'index';
                $this->pages[$model] = ['url' => $resource::getUrl($page, panel: $panel->getId()), 'label' => $resource::getPluralModelLabel()];
            } catch (Throwable) {
                continue; // a resource that cannot answer for this person is simply not offered
            }
        }

        return $this->pages;
    }

    /** @return array<string, mixed>|null */
    private function entry(string $key): ?array
    {
        foreach ($this->report['entries'] ?? [] as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }

    private function settle(string $key, int $id, string $via, string $record): void
    {
        foreach ($this->report['entries'] as $i => $entry) {
            if ($entry['key'] === $key) {
                $this->report['entries'][$i] = ['status' => ResolutionStatus::Matched->value, 'id' => $id, 'via' => $via, 'record' => $record, 'message' => null, 'candidates' => []] + $entry;
            }
        }
        unset($this->decision[$key], $this->failed[$key]);
        $this->regroup();
    }

    /** @param  array{name: string, code: ?string}  $row */
    private function label(array $row): string
    {
        return $row['name'].($row['code'] !== null && $row['code'] !== '' && $row['code'] !== $row['name'] ? " ({$row['code']})" : '');
    }

    private function session(): ResolutionSession
    {
        return $this->session ??= app(MasterResolver::class)->session($this->actor(), $this->scope);
    }

    private function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
