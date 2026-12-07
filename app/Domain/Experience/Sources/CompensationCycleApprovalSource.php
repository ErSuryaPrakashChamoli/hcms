<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Compensation\Support\CompensationDuties;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Filament\Resources\CompensationCycles\CompensationCycleResource;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Owner, 2026-12-07 ("the second person gets no option to approve the uploaded salary"): a pay review cycle — a salary
 * upload or a merit cycle — in My work and the Approval Center as ONE item for the person whose step is next, instead
 * of one item per line (ApprovalCenter leaves cycle lines out).
 *
 * "Approve" takes the cycle as far as this person may take it: with four people (compensation.approval_people) that is
 * one step — mark reviewed, approve or execute; with two, the person who is not the preparer reviews, approves and
 * executes in one go. Each step still goes through CompensationCycles with its own checks, transaction and audit record.
 */
final class CompensationCycleApprovalSource implements ApprovalSource, DescribesApprovalKinds
{
    public const TYPE = 'compensation_cycle';

    private const LABELS = ['review' => 'reviewed', 'approve' => 'approved', 'execute' => 'executed'];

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

        $done = [];
        foreach (self::steps($cycle, $user) as $step) {
            try {
                match ($step) {
                    'review' => $cycles->review($cycle, $user),
                    'approve' => $cycles->approve($cycle, $user),
                    'execute' => $cycles->execute($cycle, $user),
                };
                $cycle->refresh();
                $done[] = self::LABELS[$step];
            } catch (Throwable $e) {
                // A step already taken stays taken; say how far the cycle got and why it stopped.
                if ($done === []) {
                    throw $e;
                }

                return self::said($done).'. Not '.self::LABELS[$step].': '.$e->getMessage();
            }
        }

        return self::said($done).($cycle->status === 'executed' ? ': the salaries are in force from their dates' : '');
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
            facts: array_values(array_filter([$cycle->company?->name, CompensationCycle::STATUSES[$cycle->status] ?? $cycle->status])),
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
