<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Services\CompensationAccess;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Compensation\Support\CycleProgress;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\AsksAboutArrears;
use App\Domain\Experience\Contracts\DecidesInParts;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Contracts\TellsItsTrail;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Filament\Resources\CompensationCycles\CompensationCycleResource;
use App\Support\Money\IndianNumber;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Owner, 2026-12-07 ("the second person gets no option to approve the uploaded salary"): a pay review cycle — a salary
 * upload or a merit cycle — in My work and the Approval Center as ONE item for the person whose step is next, instead
 * of one item per line (ApprovalCenter leaves cycle lines out).
 *
 * "Approve" takes the cycle as far as this person may take it: with four people (compensation.approval_people) that is
 * one step — mark reviewed, approve or execute; with two, the person who is not the preparer reviews, approves and
 * executes in one go. Each step still goes through CompensationCycles with its own checks, transaction and audit record.
 *
 * Owner, 2026-12-08 ("approve all except one"): while the cycle is under review, the approver may tick some of its
 * employees: approving rejects the ones left unticked first (CompensationCycles::leaveOut), rejecting rejects only the
 * ticked ones and leaves the rest waiting.
 */
final class CompensationCycleApprovalSource implements ApprovalSource, AsksAboutArrears, DecidesInParts, DescribesApprovalKinds, TellsItsTrail
{
    public const TYPE = 'compensation_cycle';

    private const LABELS = ['review' => 'reviewed', 'approve' => 'approved', 'execute' => 'executed'];

    /** The person's answer about arrears, for this decision only (withArrears). */
    private ?bool $arrears = null;

    public function arrearsQuestion(ApprovalItem $item, User $user): ?array
    {
        return $item->record instanceof CompensationCycle && in_array('execute', self::steps($item->record, $user), true)
            ? app(CompensationCycles::class)->arrearsReach($item->record) : null;
    }

    public function withArrears(?bool $arrears): static
    {
        $source = clone $this;
        $source->arrears = $arrears;

        return $source;
    }

    public function types(): array
    {
        return [self::TYPE];
    }

    public function kindLabels(): array
    {
        return [self::TYPE => 'Pay review cycle'];
    }

    public function pending(User $user, ?int $about = null): array
    {
        // A cycle is about many people, so it is not listed on one person's workspace.
        if ($about !== null || ! collect(['compensation.review', 'compensation.approve', 'compensation.execute'])->contains(fn (string $key) => $user->hasPermission($key))) {
            return [];
        }

        return CompensationCycle::query()->with(['company', 'preparer'])
            ->whereIn('status', ['submitted', 'under_review', 'approved'])
            ->where(fn ($q) => $q->whereNull('prepared_by')->orWhere('prepared_by', '!=', $user->id))
            ->orderBy('submitted_at')->limit(100)->get()
            ->map(fn (CompensationCycle $cycle) => $this->item($cycle, $user))->filter()->values()->all();
    }

    /** Owner, 2026-12-10: whom the cycle waits with, since when, and every step so far (CycleProgress). */
    public function trail(ApprovalItem $item, User $viewer): ?array
    {
        return $item->record instanceof CompensationCycle ? CycleProgress::trail($item->record) : null;
    }

    public function decide(ApprovalItem $item, User $user, string $decision, ?string $note): string
    {
        $cycle = $item->record;
        if (! $cycle instanceof CompensationCycle) {
            throw new AuthorizationException('Unsupported item.');
        }
        $cycles = app(CompensationCycles::class);
        if ($decision === 'reject') {
            $cycles->reject($cycle, $user, (string) $note);

            return 'Pay review cycle rejected';
        }
        if ($decision !== 'approve') {
            throw new AuthorizationException('Unsupported decision.');
        }

        // Asked before any step is taken, so an unanswered question leaves the cycle as it was.
        if ($this->arrears === null && ($reach = $this->arrearsQuestion($item, $user)) !== null) {
            throw new InvalidArgumentException(CompensationChanges::arrearsUnanswered($reach));
        }

        $done = [];
        foreach (self::steps($cycle, $user) as $step) {
            try {
                match ($step) {
                    'review' => $cycles->review($cycle, $user),
                    'approve' => $cycles->approve($cycle, $user),
                    'execute' => $cycles->execute($cycle, $user, $this->arrears),
                };
                $cycle->refresh();
                $done[] = self::LABELS[$step];
            } catch (Throwable $e) {
                // A step already taken stays taken; say how far the cycle got and why it stopped.
                if ($done === []) {
                    throw $e;
                }

                if ($e instanceof QueryException) {
                    report($e); // a database refusal names the server and the SQL: logged, never shown

                    return self::said($done).'. Not '.self::LABELS[$step].': the error has been logged for your administrator.';
                }

                return self::said($done).'. Not '.self::LABELS[$step].': '.$e->getMessage();
            }
        }

        return self::said($done).($cycle->status === 'executed' ? ': the salaries are in force from their dates' : '');
    }

    public function parts(ApprovalItem $item, User $user): array
    {
        $cycle = $item->record;
        if (! $cycle instanceof CompensationCycle || ! $item->can('reject')) {
            return [];
        }
        $lines = $this->openLines($cycle);
        if ($lines->count() < 2) {
            return [];
        }
        $access = app(CompensationAccess::class);

        return $lines->map(function (CompensationChange $line) use ($access, $user) {
            $before = $line->previous_ctc_annual ?? $line->base_ctc_annual;
            $detail = $access->mayViewChange($user, $line)
                ? ($before !== null ? self::money((float) $before, $line->currency).' → ' : '').self::money((float) $line->ctc_annual, $line->currency)
                    .($line->increase_percent !== null ? ' ('.($line->increase_percent > 0 ? '+' : '').rtrim(rtrim(IndianNumber::format((float) $line->increase_percent, 2), '0'), '.').'%)' : '')
                : null;

            return ['id' => (int) $line->id, 'label' => trim(($line->employee?->display_name ?? 'Employee').' · '.$line->employee?->employee_code, ' ·'), 'detail' => $detail];
        })->values()->all();
    }

    public function decideParts(ApprovalItem $item, User $user, string $decision, array $picked, ?string $note): string
    {
        $cycle = $item->record;
        if (! $cycle instanceof CompensationCycle || ! in_array($decision, ['approve', 'reject'], true)) {
            throw new AuthorizationException('Unsupported decision.');
        }
        $open = $this->openLines($cycle)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $picked = array_values(array_intersect($open, array_map('intval', $picked)));
        if ($picked === []) {
            throw new InvalidArgumentException('Choose at least one employee.');
        }
        $others = array_values(array_diff($open, $picked));
        if ($others === []) {
            return $this->decide($item, $user, $decision, $note);
        }
        $cycles = app(CompensationCycles::class);
        if ($decision === 'reject') {
            $cycles->leaveOut($cycle, $user, $picked, (string) $note);

            return count($picked).' rejected · '.count($others).' still waiting';
        }

        // Approve the ticked ones: the others are rejected first, in the same transaction, so a refusal changes nothing.
        return DB::transaction(function () use ($cycle, $cycles, $user, $others, $item, $note) {
            $cycles->leaveOut($cycle, $user, $others, filled($note) ? (string) $note : 'Not approved with the rest of '.$cycle->code.'.');
            $cycle->refresh();

            return $this->decide($item, $user, 'approve', $note).' · '.count($others).' rejected';
        });
    }

    /** @return Collection<int, CompensationChange> the cycle's lines still waiting for review or approval */
    private function openLines(CompensationCycle $cycle): Collection
    {
        if (! in_array($cycle->status, ['submitted', 'under_review'], true)) {
            return collect();
        }

        return CompensationChange::query()->withoutGlobalScope(AccessScope::class)->with('employee.person')
            ->where('compensation_cycle_id', $cycle->id)->whereIn('status', ['submitted', 'under_review'])->orderBy('id')->get();
    }

    private static function money(float $amount, ?string $currency): string
    {
        return ($currency ? $currency.' ' : '').IndianNumber::format($amount, 0, $currency);
    }

    /** @param  list<string>  $done  "Reviewed", "Reviewed and approved", "Reviewed, approved and executed" */
    private static function said(array $done): string
    {
        $last = array_pop($done);

        return ucfirst($done === [] ? $last : implode(', ', $done).' and '.$last);
    }

    /**
     * The steps the person may take now, in order: never the preparer's own cycle; with four people one step, since
     * whoever takes a step may not take the next.
     *
     * @return list<'review'|'approve'|'execute'>
     */
    public static function steps(CompensationCycle $cycle, User $user): array
    {
        $preparer = $cycle->prepared_by;
        if ((int) $preparer === (int) $user->id) {
            return [];
        }
        $reviewer = $cycle->reviewed_by;
        $approver = $cycle->approved_by;
        $steps = [];
        if ($cycle->status === 'submitted') {
            if (! $user->hasPermission('compensation.review')) {
                return [];
            }
            $steps[] = 'review';
            $reviewer = $user->id;
        }
        if (in_array($cycle->status, ['submitted', 'under_review'], true)) {
            if (! $user->hasPermission('compensation.approve') || ! CompensationDuties::mayAct($user->id, $preparer, [$reviewer])) {
                return $steps;
            }
            $steps[] = 'approve';
            $approver = $user->id;
        }
        if ($user->hasPermission('compensation.execute') && CompensationDuties::mayAct($user->id, $preparer, [$reviewer, $approver])) {
            $steps[] = 'execute';
        }

        return $steps;
    }

    private function item(CompensationCycle $cycle, User $user): ?ApprovalItem
    {
        $steps = self::steps($cycle, $user);
        if ($steps === []) {
            return null;
        }
        $late = $cycle->effective_from !== null && $cycle->effective_from->lt(now()->startOfDay());
        $decisions = ['approve'];
        if (in_array($cycle->status, ['submitted', 'under_review'], true)) {
            $decisions[] = 'reject';
        }

        return new ApprovalItem(
            id: self::TYPE.':'.$cycle->id, type: self::TYPE, typeLabel: 'Compensation',
            title: $cycle->name.' · '.$cycle->code,
            subject: null, subjectEmployeeId: null, reason: null,
            impact: $cycle->employee_count.' '.($cycle->employee_count === 1 ? 'employee' : 'employees').($cycle->effective_from !== null ? ' · from '.$cycle->effective_from->format('j M Y') : ''),
            effectiveOn: $cycle->effective_from, dueAt: null, requestedAt: $cycle->submitted_at ?? $cycle->created_at, requestedBy: $cycle->preparer?->name,
            risk: $late ? 'high' : 'normal', riskReason: $late ? 'Effective date already passed' : null,
            decisions: $decisions, url: $this->url($cycle), record: $cycle,
            // Owner, 2026-12-10: the stage and since when, in the words of the upload and the cycle (CycleProgress).
            facts: array_values(array_filter([$cycle->company?->name, CycleProgress::stage($cycle).(($since = CycleProgress::since($cycle)) !== null ? ' since '.$since->format('j M Y, H:i') : '')])),
            decisionLabels: ['approve' => self::label($steps)],
        );
    }

    /** @param  list<string>  $steps */
    private static function label(array $steps): string
    {
        return match (true) {
            $steps === ['review'] => 'Mark reviewed',
            $steps === ['execute'] => 'Execute',
            in_array('execute', $steps, true) => 'Approve and execute',
            default => 'Approve',
        };
    }

    private function url(CompensationCycle $cycle): ?string
    {
        try {
            return CompensationCycleResource::getUrl('view', ['record' => $cycle]);
        } catch (Throwable) {
            return null;
        }
    }
}
