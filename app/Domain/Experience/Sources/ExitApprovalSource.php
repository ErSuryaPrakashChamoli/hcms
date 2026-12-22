<?php

namespace App\Domain\Experience\Sources;

use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\ExitNoticeDecision;
use App\Domain\Exit\Models\ExitWithdrawalRequest;
use App\Domain\Exit\Models\RecruitmentSeparationRequest;
use App\Domain\Exit\Services\ExitWithdrawals;
use App\Domain\Exit\Services\NoticeDecisions;
use App\Domain\Exit\Services\RecruitmentSeparations;
use App\Domain\Exit\Services\SeparationDesk;
use App\Domain\Exit\Support\ClearanceOwners;
use App\Domain\Experience\Contracts\ApprovalSource;
use App\Domain\Experience\Contracts\DescribesApprovalKinds;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Workflow\Support\RequestWorkflows;
use App\Filament\Resources\ExitCases\ExitCaseResource;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * HROne parity WO-11 (§23.6.2, §23.11 #17; D-WO8): separation decisions in the Approval Center, for HR (`exit.manage`, the
 * employee in their scope, never the requester or the employee themself), and only where the organisation switched the
 * step on:
 *
 * - `exit_withdrawal`: requests to withdraw a resignation (exit.withdrawal.requires_approval), not while a workflow decides
 *   them (P5); approving withdraws the resignation (ExitWithdrawals).
 * - `resignation_acceptance`: open resignations not yet accepted (exit.resignation.requires_acceptance), not while a
 *   resignation workflow runs; accepting / not accepting goes through SeparationDesk::decide (not accepted = withdrawn).
 * - `notice_decision`: notice buy-outs and waivers waiting for approval (exit.notice_decision.requires_approval; audit
 *   finding C7), through NoticeDecisions — never for the person who recorded one.
 * - `recruitment_separation` (RMS contract 1.4): a recruitment system says a person it handed over has left; approving opens
 *   the exit with no notice and ends the sign-in at once, turning it down sends the reason back (RecruitmentSeparations).
 * - `exit_clearance` is a request type for out-of-office delegation only (clearance stages are tasks, not approvals): listed
 *   so organisations can let a delegate act on the delegator's clearance stages (ClearanceOwners). It has no items.
 */
final class ExitApprovalSource implements ApprovalSource, DescribesApprovalKinds
{
    public function types(): array
    {
        return ['exit_withdrawal', 'resignation_acceptance', 'notice_decision', 'recruitment_separation', ClearanceOwners::KIND];
    }

    public function kindLabels(): array
    {
        return ['exit_withdrawal' => 'Resignation withdrawal', 'resignation_acceptance' => 'Resignation acceptance', 'notice_decision' => 'Notice buy-out or waiver',
            'recruitment_separation' => 'Separation from recruitment',
            ClearanceOwners::KIND => 'Exit clearance stage (out-of-office delegation)'];
    }

    public function pending(User $user, ?int $about = null): array
    {
        if (! $user->hasPermission('exit.manage')) {
            return [];
        }

        return [...$this->recruitmentSeparations($user, $about), ...$this->withdrawals($user, $about), ...$this->acceptances($user, $about), ...$this->noticeDecisions($user, $about)];
    }

    public function decide(ApprovalItem $item, User $user, string $decision, ?string $note): string
    {
        if ($item->record instanceof ExitWithdrawalRequest) {
            $withdrawals = app(ExitWithdrawals::class);

            return match ($decision) {
                'approve' => tap('Withdrawal approved: the resignation is withdrawn', fn () => $withdrawals->approve($item->record, $user, $note)),
                'reject' => tap('Withdrawal rejected: the exit goes on', fn () => $withdrawals->reject($item->record, $user, $note)),
                default => throw new AuthorizationException('Unsupported decision.'),
            };
        }
        if ($item->record instanceof RecruitmentSeparationRequest) {
            $separations = app(RecruitmentSeparations::class);

            return match ($decision) {
                'approve' => tap('Separation approved: the exit is open', fn () => $separations->approve($item->record, $user, $note)),
                'reject' => tap('Separation not approved: recruitment is told why', fn () => $separations->reject($item->record, $user, $note)),
                default => throw new AuthorizationException('Unsupported decision.'),
            };
        }
        if ($item->record instanceof ExitNoticeDecision) {
            $decisions = app(NoticeDecisions::class);

            return match ($decision) {
                'approve' => tap($item->record->kindLabel().' approved', fn () => $decisions->approve($item->record, $user, $note)),
                'reject' => tap($item->record->kindLabel().' rejected', fn () => $decisions->reject($item->record, $user, $note)),
                default => throw new AuthorizationException('Unsupported decision.'),
            };
        }
        if ($item->record instanceof ExitCase) {
            return match ($decision) {
                'approve' => tap('Resignation accepted', fn () => app(SeparationDesk::class)->decide($item->record, $user, 'accept', $note)),
                'reject' => tap('Resignation not accepted: it is withdrawn', fn () => app(SeparationDesk::class)->decide($item->record, $user, 'reject', $note)),
                default => throw new AuthorizationException('Unsupported decision.'),
            };
        }

        throw new AuthorizationException('Unsupported item.');
    }

    /**
     * RMS contract 1.4: people a recruitment system says have left, for HR who may decide them (RecruitmentSeparations::mayDecide).
     *
     * @return list<ApprovalItem>
     */
    private function recruitmentSeparations(User $user, ?int $about): array
    {
        $requests = RecruitmentSeparationRequest::query()->withoutGlobalScope(AccessScope::class)->with(['employee.person', 'system'])->where('status', 'pending')
            ->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('id')->limit(200)->get();
        if ($requests->isEmpty()) {
            return [];
        }
        $separations = app(RecruitmentSeparations::class);
        app(AccessScopes::class)->primeEmployeeIds($user, $requests->pluck('employee_id'));

        return $requests->filter(fn (RecruitmentSeparationRequest $r) => $separations->mayDecide($user, $r))
            ->map(fn (RecruitmentSeparationRequest $r) => new ApprovalItem(
                id: 'recruitment_separation:'.$r->id, type: 'recruitment_separation', typeLabel: 'Separation',
                title: 'Left, says '.($r->system?->name ?? 'recruitment').' · '.$r->rms_reference.' · last day '.$r->last_working_day->format('d M Y'),
                subject: $r->employee?->display_name, subjectEmployeeId: $r->employee_id,
                reason: trim(($r->rms_reason_label ?? 'No reason given').($r->remarks !== null ? ': '.$r->remarks : '')),
                impact: 'Approved, the exit opens as '.config("humiq.exit.types.{$r->exit_type}").' with no notice period, the sign-in ends at once, and the clearance and the full and final settlement follow; turned down, your reason is sent back to recruitment.',
                effectiveOn: $r->last_working_day, dueAt: $r->created_at?->copy()->addDays(1), requestedAt: $r->raised_at ?? $r->created_at,
                requestedBy: $r->raised_by_name !== null ? $r->raised_by_name.' ('.($r->system?->name ?? 'recruitment').')' : $r->system?->name,
                risk: $r->alert === 'high' ? 'high' : 'normal', riskReason: $r->alert !== null && $r->alert !== 'normal' ? $r->alertLabel().($r->days_served !== null ? ": left {$r->days_served} days after joining" : '') : null,
                decisions: ['approve', 'reject'], url: null, record: $r,
                decisionLabels: ['approve' => 'Approve separation', 'reject' => 'Do not approve'],
            ))->values()->all();
    }

    /** @return list<ApprovalItem> */
    private function withdrawals(User $user, ?int $about): array
    {
        $withdrawals = app(ExitWithdrawals::class);
        if (! $withdrawals->requiresApproval() && ExitWithdrawalRequest::query()->withoutGlobalScope(AccessScope::class)->where('status', 'pending')->doesntExist()) {
            return [];
        }
        $requests = ExitWithdrawalRequest::query()->withoutGlobalScope(AccessScope::class)->with(['employee.person', 'requester', 'exitCase'])->where('status', 'pending')
            ->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('id')->limit(200)->get();
        $inWorkflow = RequestWorkflows::inFlight(new ExitWithdrawalRequest, $requests->pluck('id'));

        return $requests->reject(fn (ExitWithdrawalRequest $r) => in_array((int) $r->id, $inWorkflow, true))
            ->filter(fn (ExitWithdrawalRequest $r) => $withdrawals->mayDecide($user, $r))
            ->map(fn (ExitWithdrawalRequest $r) => new ApprovalItem(
                id: 'exit_withdrawal:'.$r->id, type: 'exit_withdrawal', typeLabel: 'Separation',
                title: 'Withdraw resignation · '.($r->exitCase?->number ?? $r->reference()), subject: $r->employee?->display_name, subjectEmployeeId: $r->employee_id,
                reason: $r->reason, impact: 'Approved, the employee is active again and the open clearance stages become not applicable; rejected, the exit goes on (last working day '.$r->exitCase?->last_working_day?->format('d M Y').').',
                effectiveOn: null, dueAt: $r->created_at?->copy()->addDays(3), requestedAt: $r->created_at, requestedBy: $r->requester?->name,
                risk: 'normal', riskReason: null, decisions: ['approve', 'reject'], url: $this->url($r->exitCase), record: $r,
                decisionLabels: ['approve' => 'Approve withdrawal', 'reject' => 'Reject'],
            ))->values()->all();
    }

    /** @return list<ApprovalItem> */
    private function acceptances(User $user, ?int $about): array
    {
        $desk = app(SeparationDesk::class);
        if (! $desk->requiresAcceptance()) {
            return [];
        }
        $cases = ExitCase::query()->withoutGlobalScope(AccessScope::class)->with(['employee.person', 'initiator'])->where('type', 'resignation')->whereIn('status', ExitCase::OPEN)
            ->whereNull('resignation_accepted_at')->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('id')->limit(200)->get();
        $inWorkflow = RequestWorkflows::inFlight(new ExitCase, $cases->pluck('id'));
        app(AccessScopes::class)->primeEmployeeIds($user, $cases->pluck('employee_id'));

        return $cases->reject(fn (ExitCase $c) => in_array((int) $c->id, $inWorkflow, true))
            ->filter(fn (ExitCase $c) => $desk->mayDecide($user, $c))
            ->map(fn (ExitCase $c) => new ApprovalItem(
                id: 'resignation_acceptance:'.$c->id, type: 'resignation_acceptance', typeLabel: 'Separation',
                title: 'Resignation · '.$c->number.' · last day '.$c->last_working_day->format('d M Y'), subject: $c->employee?->display_name, subjectEmployeeId: $c->employee_id,
                reason: $c->reason, impact: 'Accepted, the exit runs to its last working day; not accepted, the resignation is withdrawn and the employee is active again.',
                effectiveOn: $c->last_working_day, dueAt: $c->created_at?->copy()->addDays(3), requestedAt: $c->created_at, requestedBy: $c->initiator?->name,
                risk: 'normal', riskReason: null, decisions: ['approve', 'reject'], url: $this->url($c), record: $c,
                decisionLabels: ['approve' => 'Accept', 'reject' => 'Do not accept'],
            ))->values()->all();
    }

    /**
     * Audit finding C7: notice buy-outs and waivers waiting for approval (exit.notice_decision.requires_approval), on open
     * exits, never for the person who recorded them or the leaver (NoticeDecisions::mayDecide).
     *
     * @return list<ApprovalItem>
     */
    private function noticeDecisions(User $user, ?int $about): array
    {
        $decisions = app(NoticeDecisions::class);
        $waiting = ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->with(['employee.person', 'recorder', 'exitCase'])->where('status', 'pending')
            ->when($about !== null, fn ($q) => $q->where('employee_id', $about))->orderBy('id')->limit(200)->get();
        if ($waiting->isEmpty()) {
            return [];
        }
        app(AccessScopes::class)->primeEmployeeIds($user, $waiting->pluck('employee_id'));

        return $waiting->filter(fn (ExitNoticeDecision $d) => $d->exitCase?->isOpen() && $decisions->mayDecide($user, $d))
            ->map(fn (ExitNoticeDecision $d) => new ApprovalItem(
                id: 'notice_decision:'.$d->id, type: 'notice_decision', typeLabel: 'Separation',
                title: $d->kindLabel().' · '.$d->exitCase->number.' · '.$d->shortfall_days.' day(s)', subject: $d->employee?->display_name, subjectEmployeeId: $d->employee_id,
                reason: $d->reason, impact: $d->kind === 'buyout' ? 'Approved, the shortfall is deducted in the full & final settlement.' : 'Approved, the shortfall is not recovered.',
                effectiveOn: $d->exitCase->last_working_day, dueAt: $d->created_at?->copy()->addDays(3), requestedAt: $d->created_at, requestedBy: $d->recorder?->name,
                risk: 'normal', riskReason: null, decisions: ['approve', 'reject'], url: $this->url($d->exitCase), record: $d,
                decisionLabels: ['approve' => 'Approve', 'reject' => 'Reject'],
            ))->values()->all();
    }

    private function url(?ExitCase $case): ?string
    {
        try {
            return $case !== null ? ExitCaseResource::getUrl('view', ['record' => $case]) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
