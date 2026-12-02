<?php

namespace App\Livewire\Resolution;

use App\Domain\Identity\Models\User;
use App\Domain\Organisation\Resolution\MasterCatalogue;
use App\Domain\Organisation\Resolution\MasterResolver;
use App\Domain\Organisation\Resolution\NameKey;
use App\Domain\Organisation\Resolution\ReferenceMappings;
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

    /** Choose what one name means: a record (its id), or self::NEW. The same choice again clears it. */
    public function decide(string $key, int|string $choice): void
    {
        $entry = $this->entry($key);
        if ($entry === null || ! $this->open($entry)) {
            return;
        }
        $choice = $choice === self::NEW ? self::NEW : (int) $choice;
        if (($choice === self::NEW && ! $this->canCreate($entry)) || ($choice !== self::NEW && $choice <= 0)) {
            return;
        }
        if (($this->decision[$key] ?? null) == $choice) {
            unset($this->decision[$key]);
        } else {
            $this->decision[$key] = $choice;
        }
        unset($this->failed[$key]);
        $this->picking = null;
    }

    /** Clear the choice for one name. */
    public function undecide(string $key): void
    {
        unset($this->decision[$key], $this->failed[$key]);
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
        foreach ($this->report['entries'] ?? [] as $entry) {
            if (($master !== '*' && $entry['master'] !== $master) || ! $this->open($entry)) {
                continue;
            }
            $key = $entry['key'];
            if ($how === 'new' && $this->newable($entry)) {
                $this->decision[$key] = self::NEW;
            } elseif ($how === 'suggested' && $this->suggestible($entry)) {
                $this->decision[$key] = (int) $entry['candidates'][0]['id'];
            } elseif ($how === 'clear') {
                unset($this->decision[$key]);
            }
            unset($this->failed[$key]);
        }
        $this->picking = null;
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
        $done = ['created' => 0, 'mapped' => 0];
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
            try {
                $mappings->map($actor, $entry['master'], $value, (int) $choice, $entry['company_id'] ?? null, $this->scope, $this->remember && $this->canRemember($entry));
            } catch (ResolutionRefusedException $e) {
                $this->failed[$key] = $e->getMessage();

                continue;
            }
            $row = $this->session()->index($entry['master'])->find((int) $choice);
            $this->settle((string) $key, (int) $choice, 'mapping', $row === null ? '#'.(int) $choice : $this->label($row));
            $done['mapped']++;
        }
        foreach ($creates as $entries) {
            $first = $entries[0];
            $name = $this->value($first);
            $companies = array_values(array_unique(array_filter(array_map(fn (array $e) => $e['company_id'] ?? null, $entries), fn ($id) => $id !== null)));
            try {
                foreach ($entries as $entry) {
                    if (! $this->canCreate($entry)) {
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

        $settled = $done['created'] + $done['mapped'];
        $parts = array_filter([$done['created'] ? $done['created'].' added as new' : null, $done['mapped'] ? $done['mapped'].' matched to existing records' : null]);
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

    /** @return list<array<string, mixed>> what needs attention first (the names most rows use first), then the rest */
    public function entries(): array
    {
        $entries = $this->report['entries'] ?? [];
        if (! $this->all) {
            // What needs attention, plus what was settled here (so the person sees the outcome of what they just did).
            $entries = array_filter($entries, fn (array $e) => ! ResolutionStatus::from($e['status'])->ok() || in_array($e['via'] ?? null, ['mapping', 'created'], true));
        }
        usort($entries, fn (array $a, array $b) => [! $this->open($a), ! ResolutionStatus::from($a['status'])->reviewable(), $a['master_label'], -(int) $a['count'], (string) $a['supplied']]
            <=> [! $this->open($b), ! ResolutionStatus::from($b['status'])->reviewable(), $b['master_label'], -(int) $b['count'], (string) $b['supplied']]);

        return array_values($entries);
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
        foreach ($this->report['entries'] ?? [] as $entry) {
            if (! $this->open($entry)) {
                continue;
            }
            $g = &$groups[$entry['master']];
            $g ??= ['master' => $entry['master'], 'label' => $entry['master_label'], 'names' => 0, 'rows' => 0, 'decided' => 0, 'newable' => 0, 'suggested' => 0];
            $g['names']++;
            $g['rows'] += (int) $entry['count'];
            $g['decided'] += isset($this->decision[$entry['key']]) && $this->decision[$entry['key']] !== '' ? 1 : 0;
            $g['newable'] += $this->newable($entry) ? 1 : 0;
            $g['suggested'] += $this->suggestible($entry) ? 1 : 0;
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
        $counts = ['matched' => (int) ($hidden['matched_count'] ?? 0), 'attention' => (int) ($hidden['attention_count'] ?? 0), 'settled' => 0, 'open' => 0, 'open_rows' => 0, 'decided' => 0, 'new' => 0, 'map' => 0];
        foreach ($this->report['entries'] ?? [] as $e) {
            $ok = ResolutionStatus::from($e['status'])->ok();
            $counts[$ok ? 'matched' : 'attention'] += (int) $e['count'];
            $counts['settled'] += in_array($e['via'] ?? null, ['mapping', 'created'], true) ? 1 : 0;
            if ($this->open($e)) {
                $counts['open']++;
                $counts['open_rows'] += (int) $e['count'];
                $choice = $this->decision[$e['key']] ?? null;
                if ($choice !== null && $choice !== '') {
                    $counts['decided']++;
                    $counts[$choice === self::NEW ? 'new' : 'map']++;
                }
            }
        }

        return $counts;
    }

    /** What the entry's choice reads as ("Add as new", "Finance (FIN)"), or null when undecided. */
    public function choiceLabel(array $entry): ?string
    {
        $choice = $this->decision[$entry['key']] ?? null;
        if ($choice === null || $choice === '') {
            return null;
        }
        if ($choice === self::NEW) {
            return 'Add '.$entry['supplied'].' as a new '.mb_strtolower($entry['master_label']);
        }
        foreach ($entry['candidates'] ?? [] as $candidate) {
            if ((int) $candidate['id'] === (int) $choice) {
                return 'Means '.$candidate['name'].($candidate['code'] && $candidate['code'] !== $candidate['name'] ? ' ('.$candidate['code'].')' : '');
            }
        }
        $row = $this->session()->index($entry['master'])->find((int) $choice);

        return 'Means '.($row === null ? '#'.(int) $choice : $this->label($row));
    }

    /**
     * Records the person may pick for the entry: those of its master they can see that apply to its company, live first.
     *
     * @param  array<string, mixed>  $entry
     * @return array<int, string>
     */
    public function options(array $entry): array
    {
        if (! ResolutionStatus::from($entry['status'])->reviewable()) {
            return [];
        }
        $index = $this->session()->index($entry['master']);
        $rows = [];
        foreach ($index->suggestible() as $row) {
            if (($entry['company_id'] ?? null) !== null && ! $index->appliesTo($row['id'], (int) $entry['company_id'])) {
                continue;
            }
            $rows[] = $row;
        }
        usort($rows, fn (array $a, array $b) => [! $a['live'], mb_strtolower($a['name'])] <=> [! $b['live'], mb_strtolower($b['name'])]);

        return array_column(array_map(fn (array $r) => ['id' => $r['id'], 'label' => $this->label($r).($r['live'] ? '' : ' · inactive')], array_slice($rows, 0, self::OPTIONS)), 'label', 'id');
    }

    /** @param  array<string, mixed>  $entry */
    public function canCreate(array $entry): bool
    {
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
        if ($spec->isEmployee() || $this->canCreate($entry)
            || ! in_array($entry['status'], [ResolutionStatus::Unmatched->value, ResolutionStatus::Suggested->value], true)) {
            return null;
        }

        return $this->setUpPages()[$spec->model] ?? null;
    }

    /** @param  array<string, mixed>  $entry */
    public function canRemember(array $entry): bool
    {
        $spec = app(MasterCatalogue::class)->for($entry['master']);

        return ! $spec->isEmployee() && $spec->permission !== null && $this->actor()->hasPermission($spec->permission, $entry['company_id'] ?? null);
    }

    /** Whether a name still waits for a decision this review can take (not already settled here). */
    public function open(array $entry): bool
    {
        return ResolutionStatus::from($entry['status'])->reviewable() && ! in_array($entry['via'] ?? null, ['mapping', 'created'], true);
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
            // Left out of the screen altogether (forReview): too many to settle here; the file is corrected instead.
            'unlisted' => (int) ($hidden['attention'] ?? 0) + (int) ($this->report['overflow'] ?? 0),
            'unlistedMatched' => (int) ($hidden['matched'] ?? 0),
        ]);
    }

    // ---- internals -------------------------------------------------------------------------------------------------

    /** A name that matched nothing (nothing similar either), which the person may add: "add all as new" takes it. */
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
