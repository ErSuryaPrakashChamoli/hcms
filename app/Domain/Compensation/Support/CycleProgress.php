<?php

namespace App\Domain\Compensation\Support;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Enums\ActiveStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Owner, 2026-12-10 ("the uploader cannot see to whom it is pending … need clear transparency: what is pending, at whom,
 * since when, and the timeline"): where a pay review cycle — a salary upload or a merit cycle — stands, told the same way
 * on the upload, on the cycle, in the approver's inbox trail and in the uploader's "Waiting on others".
 *
 * - stage: what it waits for now ("Waiting for review" …), or how it ended.
 * - waiting: the people who may take the next step, by name: the holders of that step's permission who can reach the
 *   cycle (organisation scope) and whom the separation of duties allows (CompensationDuties: never the preparer; with
 *   four people, nor whoever took an earlier step). A draft waits for its preparer alone.
 * - since: when it reached this stage.
 * - timeline: every step from the cycle's audit record, with who and when (and the reason of a rejection).
 */
final class CycleProgress
{
    /** The step a cycle in this status waits for. */
    public const NEXT = ['draft' => 'submit', 'submitted' => 'review', 'under_review' => 'approve', 'approved' => 'execute'];

    /** Names listed before "and N more". */
    private const NAMES = 6;

    /**
     * not_with: the people holding the step's permission whom the rules keep out, each with why ("Shivangi Rajawat (uploaded
     * it)"), so an empty or unexpected "With" explains itself.
     *
     * @return array{status: string, stage: string, open: bool, step: ?string, waiting: list<string>, waiting_count: int, not_with: list<string>, since: ?CarbonInterface, tone: string}
     */
    public static function of(CompensationCycle $cycle): array
    {
        $status = (string) $cycle->status;
        $step = self::NEXT[$status] ?? null;
        [$people, $kept] = $step === null ? [collect(), []] : self::sorted($cycle);
        $names = $people->pluck('name')->filter()->values();

        return [
            'status' => $status,
            'stage' => self::stage($cycle),
            'open' => $step !== null,
            'step' => $step,
            'waiting' => $names->count() > self::NAMES ? [...$names->take(self::NAMES)->all(), 'and '.($names->count() - self::NAMES).' more'] : $names->all(),
            'waiting_count' => $names->count(),
            'not_with' => array_slice($kept, 0, self::NAMES),
            'since' => self::since($cycle),
            'tone' => match ($status) {
                'executed' => 'success', 'rejected' => 'danger', 'cancelled' => 'neutral', 'draft' => 'warning', default => 'info',
            },
        ];
    }

    /** One line: "Waiting for review · Shivangi Rajawat · since 10 Dec 2026, 09:59". */
    public static function line(CompensationCycle $cycle): string
    {
        $p = self::of($cycle);
        $who = $p['open'] ? ($p['waiting'] !== [] ? implode(', ', $p['waiting']) : 'nobody yet: no one else may take this step') : null;

        return implode(' · ', array_filter([$p['stage'], $who, $p['since'] !== null ? ($p['open'] ? 'since ' : '').$p['since']->format('d M Y, H:i') : null]));
    }

    /**
     * The line a pay change of a cycle shows beside its status ("In UPLOAD-25 · Waiting for review · Shivangi Rajawat …"):
     * worked out once per cycle in a request, however many of its lines a table lists.
     */
    public static function lineOfChange(?CompensationCycle $cycle): ?string
    {
        if ($cycle === null) {
            return null;
        }
        // once() keys on the scalars the closure uses (an object would key on its instance), so the cycle is found again by id.
        $id = (int) $cycle->getKey();
        $key = $id.'|'.$cycle->status.'|'.$cycle->updated_at?->getTimestamp();

        return once(static function () use ($id, $key): ?string {
            $found = $key !== '' ? CompensationCycle::query()->find($id) : null;

            return $found === null ? null : 'In '.$found->code.' · '.self::line($found);
        });
    }

    public static function stage(CompensationCycle $cycle): string
    {
        $two = CompensationDuties::people() === 2;

        return match ((string) $cycle->status) {
            'draft' => $cycle->isUpload() ? 'Not sent for review' : 'Being prepared',
            'submitted' => $two ? 'Waiting for approval' : 'Waiting for review',
            'under_review' => 'Waiting for approval',
            'approved' => 'Waiting to be executed',
            'executed' => 'Executed: in force from '.$cycle->effective_from?->format('d M Y'),
            'rejected' => 'Rejected',
            'cancelled' => 'Cancelled',
            default => ucfirst(str_replace('_', ' ', (string) $cycle->status)),
        };
    }

    /**
     * The people who may take the cycle's next step now.
     *
     * @return Collection<int, User>
     */
    public static function actors(CompensationCycle $cycle): Collection
    {
        return self::sorted($cycle)[0];
    }

    /**
     * The people who may take the next step, and those holding its permission whom a rule keeps out, with the rule.
     *
     * @return array{0: Collection<int, User>, 1: list<string>}
     */
    private static function sorted(CompensationCycle $cycle): array
    {
        $preparer = $cycle->prepared_by;
        if ($cycle->status === 'draft') {
            $user = $preparer !== null ? User::query()->find($preparer) : null;

            return [$user !== null && $user->isActive() ? collect([$user]) : collect(), []];
        }
        [$permission, $earlier] = match ((string) $cycle->status) {
            'submitted' => ['compensation.review', []],
            'under_review' => ['compensation.approve', [$cycle->reviewed_by]],
            'approved' => ['compensation.execute', [$cycle->reviewed_by, $cycle->approved_by]],
            default => [null, []],
        };
        if ($permission === null) {
            return [collect(), []];
        }
        $scopes = app(AccessScopes::class);
        // Narrowed in the database first (active people holding the key, or the broader key it was split from, through an
        // active role), so a tenant of many self-service users is not read one by one; hasPermission() stays the rule.
        $keys = array_values(array_filter([$permission, ((array) config('humiq.permission_splits', []))[$permission] ?? null], 'is_string'));

        $holders = User::query()->forCurrentTenant()->where('status', UserStatus::Active->value)
            ->whereHas('roles', fn (Builder $role) => $role->where('roles.status', ActiveStatus::Active->value)->whereHas('permissions', fn (Builder $p) => $p->whereIn('key', $keys)))
            ->orderBy('name')->limit(200)->get()
            ->filter(fn (User $u) => $u->isActive() && $u->hasPermission($permission));
        $may = collect();
        $kept = [];
        foreach ($holders as $user) {
            $why = match (true) {
                (int) $user->id === (int) $preparer => $cycle->isUpload() ? 'uploaded it' : 'prepared it',
                ! CompensationDuties::mayAct($user->id, $preparer, $earlier) => (int) $user->id === (int) $cycle->reviewed_by ? 'reviewed it' : 'approved it',
                ! $scopes->allows($user, $cycle) => 'outside their data access',
                default => null,
            };
            if ($why === null) {
                $may->push($user);
            } else {
                $kept[] = $user->name.' ('.$why.')';
            }
        }

        return [$may->values(), $kept];
    }

    public static function since(CompensationCycle $cycle): ?CarbonInterface
    {
        return match ((string) $cycle->status) {
            'draft' => $cycle->populated_at ?? $cycle->created_at,
            'submitted' => $cycle->submitted_at,
            'under_review' => $cycle->reviewed_at,
            'approved' => $cycle->approved_at,
            'executed' => $cycle->executed_at,
            default => $cycle->closed_at ?? $cycle->updated_at,
        };
    }

    /**
     * The cycle's steps, oldest first, in the shape of a request trail (RequestTimeline): at, kind, title, by, note, tone.
     *
     * @return list<array{at: ?CarbonInterface, kind: string, title: string, by: ?string, note: ?string, tone: string, order: int}>
     */
    public static function timeline(CompensationCycle $cycle): array
    {
        $events = AuditEvent::query()->where('entity_type', CompensationCycle::class)->where('entity_id', (string) $cycle->getKey())
            ->orderBy('occurred_at')->orderBy('id')->limit(200)->get();
        $entries = [];
        $add = function (?CarbonInterface $at, string $kind, string $title, ?string $by, ?string $note, string $tone) use (&$entries) {
            $entries[] = ['at' => $at, 'kind' => $kind, 'title' => $title, 'by' => $by, 'note' => $note !== null && trim($note) !== '' ? mb_strimwidth(trim($note), 0, 500, '…') : null, 'tone' => $tone, 'order' => count($entries)];
        };
        $started = false;
        foreach ($events as $event) {
            $action = $event->action instanceof AuditAction ? $event->action : null;
            $meta = (array) ($event->metadata ?? []);
            $by = $event->actor_name ?: ($event->actor_id === null ? 'Automatically' : null);
            $at = $event->occurred_at;
            $kind = $action === AuditAction::StatusChange ? ($meta['event'] ?? null) : null;
            if ($kind === 'not_sent') {
                $add($at, 'rejected', 'Could not be sent for review', $by, $event->reason, 'danger');

                continue;
            }
            if (in_array($kind, ['uploaded', 'populated', 'cloned'], true)) {
                $started = true;
                $add($at, 'submitted', match ($kind) {
                    'uploaded' => 'Uploaded: '.self::count((int) ($meta['lines'] ?? $cycle->employee_count)),
                    'populated' => 'Calculated: '.self::count((int) ($meta['lines'] ?? 0)),
                    default => 'Cloned from '.($meta['cloned_from'] ?? 'another cycle'),
                }, $by, null, 'info');

                continue;
            }
            match ($action) {
                AuditAction::Submitted => $add($at, 'submitted', 'Sent for review', $by, null, 'info'),
                AuditAction::Reviewed => $add($at, 'reviewed', 'Reviewed', $by, null, 'info'),
                AuditAction::Approved => $add($at, 'approved', 'Approved', $by, null, 'success'),
                AuditAction::Rejected => isset($meta['rejected_lines'])
                    ? $add($at, 'rejected', 'Left out: '.self::count(count((array) $meta['rejected_lines'])), $by, $event->reason, 'warning')
                    : $add($at, 'rejected', 'Rejected', $by, $event->reason ?? $cycle->decision_note, 'danger'),
                AuditAction::Cancelled => $add($at, 'withdrawn', 'Cancelled', $by, $event->reason ?? $cycle->decision_note, 'neutral'),
                AuditAction::Scheduled => $add($at, 'approved', 'Executed: in force from '.$cycle->effective_from?->format('d M Y'), $by, null, 'success'),
                default => null,
            };
        }
        if (! $started) {
            // A cycle older than its audit events (or one whose first record is elsewhere): the preparer and the date it was made.
            array_unshift($entries, ['at' => $cycle->created_at, 'kind' => 'submitted', 'title' => $cycle->isUpload() ? 'Uploaded' : 'Prepared',
                'by' => $cycle->preparer?->name, 'note' => null, 'tone' => 'info', 'order' => -1]);
        }

        return $entries;
    }

    /**
     * The trail RequestTimeline renders ("Waiting with" and the steps): the same facts as of() and timeline().
     *
     * @return array{entries: list<array<string, mixed>>, pending: bool, waiting: list<string>, since: ?CarbonInterface, cannot: list<string>, due: ?CarbonInterface, via: ?string}
     */
    public static function trail(CompensationCycle $cycle): array
    {
        $p = self::of($cycle);

        return ['entries' => self::timeline($cycle), 'pending' => $p['open'], 'waiting' => $p['waiting'], 'since' => $p['open'] ? $p['since'] : null,
            'cannot' => $p['open'] ? $p['not_with'] : [], 'due' => null, 'via' => null];
    }

    /**
     * The pay review cycles an upload prepared: a salary upload's one, a compensation sheet's one per company, and those of
     * the sheets of a workbook.
     *
     * @return Collection<int, CompensationCycle>
     */
    public static function ofImport(EmployeeImport $import): Collection
    {
        $ids = self::cycleIds($import);
        if ($ids === [] && ! $import->isSheet()) {
            $ids = EmployeeImport::query()->where('parent_id', $import->getKey())->get()->flatMap(fn (EmployeeImport $sheet) => self::cycleIds($sheet))->all();
        }

        return $ids === [] ? collect() : CompensationCycle::query()->with(['preparer', 'company'])->whereIn('id', array_values(array_unique($ids)))->orderBy('id')->get();
    }

    /**
     * What an imported upload's pay changes wait for, in one line ("Pay changes: Waiting for review · Shivangi Rajawat · since
     * …"; with several cycles, each code and stage), or null for an upload that made none. Asks for the sheets of a
     * workbook only, so a list of plain uploads costs no query.
     */
    public static function importLine(EmployeeImport $import): ?string
    {
        if ($import->status !== 'imported' || (self::cycleIds($import) === [] && ! $import->isWorkbook())) {
            return null;
        }
        $cycles = self::ofImport($import);

        return match ($cycles->count()) {
            0 => null,
            1 => 'Pay changes: '.self::line($cycles->first()),
            default => 'Pay changes: '.$cycles->map(fn (CompensationCycle $c) => $c->code.' '.mb_strtolower(self::stage($c)))->implode('; '),
        };
    }

    /** @return list<int> */
    private static function cycleIds(EmployeeImport $import): array
    {
        $options = (array) ($import->options ?? []);

        return array_values(array_map('intval', array_filter([$options['compensation_cycle_id'] ?? null, ...(array) ($options['compensation_cycle_ids'] ?? [])])));
    }

    private static function count(int $n): string
    {
        return $n.' '.($n === 1 ? 'employee' : 'employees');
    }
}
