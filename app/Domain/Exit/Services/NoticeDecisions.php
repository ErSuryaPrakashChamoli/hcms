<?php

namespace App\Domain\Exit\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Configuration\Services\PolicyResolver;
use App\Domain\Employment\Models\Employee;
use App\Domain\Exit\Events\ExitEvent;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\ExitNoticeDecision;
use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Exit\Support\NoticeShortfall;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Lifecycle\Services\Timeline;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Audit finding C7 (the exit policy's `notice_buyout_allowed` was never read): HR decides a resignation's notice shortfall.
 *
 * - Buy-out: the employee pays the shortfall. Offered only where the leaver's exit policy allows it (`notice_buyout_allowed`;
 *   no exit policy = not allowed). The full and final settlement carries a NOTICE_BUYOUT deduction on the policy's own
 *   recovery rule (NoticeRecoverySettlementSource), else the built-in gross ÷ 30 — also where the shortfall would not be
 *   recovered otherwise — a whole rupee where payroll.whole_amounts is on.
 * - Waiver: the organisation waives the shortfall; the settlement carries no shortfall recovery line.
 *
 * HR in scope (`exit.manage`), never on their own exit; an open resignation with a shortfall whose settlement is not yet
 * approved. With `exit.notice_decision.requires_approval` (off by default) the decision waits in the Approval Center
 * (ExitApprovalSource, as withdrawals and acceptances do) for another person with exit.manage — never the one who recorded
 * it, nor the leaver; until then the earlier decision (or the policy's rule) stays in force. Every step is audited, on
 * the leaver's timeline, and the settlement refuses approval while a decision waits or it was calculated on another one.
 */
final class NoticeDecisions
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Timeline $timeline,
    ) {}

    public function requiresApproval(): bool
    {
        return (bool) $this->settings->get('exit.notice_decision.requires_approval', false);
    }

    /** The exit policy of the leaver on the last working day allows a buy-out (no exit policy: not allowed). */
    public function buyoutAllowed(ExitCase $case): bool
    {
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->find($case->employee_id);
        $policy = $employee !== null ? app(PolicyResolver::class)->resolve('exit', $employee, $case->last_working_day ?? now()) : null;

        return filter_var($policy?->setting('notice_buyout_allowed'), FILTER_VALIDATE_BOOLEAN);
    }

    public function inForce(ExitCase $case): ?ExitNoticeDecision
    {
        return ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $case->getKey())->where('status', 'in_force')->latest('id')->first();
    }

    public function waiting(ExitCase $case): ?ExitNoticeDecision
    {
        return ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $case->getKey())->where('status', 'pending')->latest('id')->first();
    }

    /** HR in scope who holds exit.manage, never on their own exit. */
    public function mayRecord(User $user, ExitCase $case): bool
    {
        return $user->isActive() && $user->hasPermission('exit.manage') && app(AccessScopes::class)->allows($user, $case) && ! $this->isLeaver($user, (int) $case->employee_id);
    }

    /** As mayRecord, and never the person who recorded the decision. */
    public function mayDecide(User $user, ExitNoticeDecision $decision): bool
    {
        $case = ExitCase::query()->withoutGlobalScope(AccessScope::class)->find($decision->exit_case_id);

        return $case !== null && (int) $decision->recorded_by !== (int) $user->id && $this->mayRecord($user, $case);
    }

    /** @return array<string, string> the decisions open to HR on this exit now (none without a shortfall) */
    public function options(ExitCase $case): array
    {
        if (! $this->decidable($case)) {
            return [];
        }

        return ($this->buyoutAllowed($case) ? ['buyout' => 'Buy-out: the employee pays the shortfall'] : []) + ['waiver' => 'Waiver: the shortfall is not recovered'];
    }

    /** Record a buy-out or a waiver: in force at once, or waiting for approval when the organisation asks for it. */
    public function record(ExitCase $case, User $actor, string $kind, ?string $reason): ExitNoticeDecision
    {
        if (! isset(ExitNoticeDecision::KINDS[$kind])) {
            throw new RuntimeException('Choose a buy-out or a waiver.');
        }
        if (! $this->mayRecord($actor, $case)) {
            throw new RuntimeException('You cannot decide the notice of this exit.');
        }
        $this->assertDecidable($case);
        if ($kind === 'buyout' && ! $this->buyoutAllowed($case)) {
            throw new RuntimeException('The exit policy does not allow a notice buy-out.');
        }
        $reason = self::text($reason, 500) ?? throw new RuntimeException('Give the reason.');
        $approval = $this->requiresApproval();
        $days = NoticeShortfall::days($case);

        try {
            return DB::transaction(function () use ($case, $actor, $kind, $reason, $approval, $days) {
                $locked = ExitCase::query()->withoutGlobalScope(AccessScope::class)->whereKey($case->getKey())->lockForUpdate()->firstOrFail();
                if (ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $locked->id)->where('status', 'pending')->lockForUpdate()->exists()) {
                    throw new RuntimeException('A notice decision is already waiting for approval.');
                }
                if (! $approval) {
                    $this->endInForce($locked, $actor, 'Replaced by a new decision');
                }
                $decision = new ExitNoticeDecision([
                    'exit_case_id' => $locked->id, 'employee_id' => $locked->employee_id, 'kind' => $kind, 'shortfall_days' => $days, 'reason' => $reason,
                    'status' => $approval ? 'pending' : 'in_force', 'open_key' => $approval ? "case:{$locked->id}:pending" : "case:{$locked->id}", 'recorded_by' => $actor->id,
                ] + ($approval ? [] : ['decided_by' => $actor->id, 'decided_at' => now()]));
                $decision->withAuditReason($reason)->save();
                $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->findOrFail($locked->employee_id);
                if ($approval) {
                    ExitEvent::dispatch('exit.notice_decision_requested', $employee, $decision, ['number' => $locked->number, 'kind' => $decision->kindLabel(), 'reference' => $decision->reference()],
                        array_values(array_filter([(int) $locked->initiated_by !== (int) $actor->id ? $locked->initiated_by : null])));
                } else {
                    $this->nowInForce($locked, $employee, $decision);
                }

                return $decision->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('A notice decision is already waiting for approval.');
        }
    }

    public function approve(ExitNoticeDecision $decision, User $actor, ?string $note = null): ExitNoticeDecision
    {
        return $this->decide($decision, $actor, true, $note);
    }

    public function reject(ExitNoticeDecision $decision, User $actor, ?string $note): ExitNoticeDecision
    {
        if (self::text($note, 1000) === null) {
            throw new RuntimeException('Give the reason for rejecting.');
        }

        return $this->decide($decision, $actor, false, $note);
    }

    /**
     * Call off a waiting decision (its recorder, or HR) or end the one in force (HR): the shortfall goes back to the exit
     * policy's rule. Kept, never deleted.
     */
    public function cancel(ExitNoticeDecision $decision, User $actor, ?string $reason): ExitNoticeDecision
    {
        $case = ExitCase::query()->withoutGlobalScope(AccessScope::class)->findOrFail($decision->exit_case_id);
        $own = $decision->isPending() && (int) $decision->recorded_by === (int) $actor->id && $actor->isActive();
        if (! $own && ! $this->mayRecord($actor, $case)) {
            throw new RuntimeException('You cannot change the notice decision of this exit.');
        }
        $reason = self::text($reason, 500) ?? throw new RuntimeException('Give the reason.');

        return DB::transaction(function () use ($decision, $case, $actor, $reason) {
            $locked = ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->whereKey($decision->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['pending', 'in_force'], true)) {
                throw new RuntimeException('This decision is already closed.');
            }
            if ($locked->isInForce()) {
                $this->assertSettlementOpen($case);
            }
            $wasInForce = $locked->isInForce();
            $locked->withAuditAction(AuditAction::Cancelled)->withAuditReason($reason)
                ->update(['status' => 'cancelled', 'open_key' => null, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            if ($wasInForce && ($employee = Employee::query()->withoutGlobalScope(AccessScope::class)->find($case->employee_id)) !== null) {
                $this->timeline->record($employee, 'exit', $locked->kindLabel().' cancelled', now(), null, $locked);
            }

            return $locked->refresh();
        });
    }

    /** The resignation was withdrawn: a decision still waiting closes with it. */
    public function closeForWithdrawal(ExitCase $case, ?User $actor = null): void
    {
        ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $case->getKey())->where('status', 'pending')->get()
            ->each(fn (ExitNoticeDecision $d) => $d->withAuditAction(AuditAction::Cancelled)->withAuditReason('The resignation was withdrawn')
                ->update(['status' => 'cancelled', 'open_key' => null, 'cancelled_by' => $actor?->id ?? auth()->id(), 'cancelled_at' => now(), 'cancel_reason' => 'The resignation was withdrawn.']));
    }

    /** Whether a buy-out or waiver can be recorded on the exit now (an open resignation with a shortfall, settlement not approved). */
    public function decidable(ExitCase $case): bool
    {
        try {
            $this->assertDecidable($case);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    private function decide(ExitNoticeDecision $decision, User $actor, bool $approve, ?string $note): ExitNoticeDecision
    {
        if (! $this->mayDecide($actor, $decision)) {
            throw new RuntimeException('You cannot decide this request.');
        }
        $note = self::text($note, 1000);

        return DB::transaction(function () use ($decision, $actor, $approve, $note) {
            $locked = ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->whereKey($decision->getKey())->lockForUpdate()->firstOrFail();
            if (! $locked->isPending()) {
                throw new RuntimeException('This decision is no longer waiting.');
            }
            $case = ExitCase::query()->withoutGlobalScope(AccessScope::class)->whereKey($locked->exit_case_id)->lockForUpdate()->firstOrFail();
            $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->with('person')->findOrFail($case->employee_id);
            if (! $approve) {
                $locked->withAuditAction(AuditAction::Rejected)->withAuditReason($note)
                    ->update(['status' => 'rejected', 'open_key' => null, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
                ExitEvent::dispatch('exit.notice_decision_rejected', $employee, $locked, ['number' => $case->number, 'kind' => $locked->kindLabel(), 'reference' => $locked->reference()],
                    array_values(array_filter([$locked->recorded_by])));

                return $locked->refresh();
            }
            $this->assertDecidable($case);
            if ($locked->kind === 'buyout' && ! $this->buyoutAllowed($case)) {
                throw new RuntimeException('The exit policy does not allow a notice buy-out.');
            }
            $this->endInForce($case, $actor, 'Replaced by '.$locked->reference());
            $locked->withAuditAction(AuditAction::Approved)->withAuditReason($note ?? 'Approved')
                ->update(['status' => 'in_force', 'open_key' => "case:{$case->id}", 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
            $this->nowInForce($case, $employee, $locked);

            return $locked->refresh();
        });
    }

    /** An earlier decision in force is replaced (closed and kept). */
    private function endInForce(ExitCase $case, User $actor, string $why): void
    {
        ExitNoticeDecision::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $case->id)->where('status', 'in_force')->lockForUpdate()->get()
            ->each(fn (ExitNoticeDecision $d) => $d->withAuditAction(AuditAction::Cancelled)->withAuditReason($why)
                ->update(['status' => 'cancelled', 'open_key' => null, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancel_reason' => $why]));
    }

    private function nowInForce(ExitCase $case, Employee $employee, ExitNoticeDecision $decision): void
    {
        $title = $decision->kind === 'buyout' ? 'Notice buy-out recorded' : 'Notice shortfall waived';
        $this->timeline->record($employee, 'exit', $title, now(), $decision->shortfall_days.' day(s)', $decision, ['exit_case_id' => $case->id]);
        ExitEvent::dispatch('exit.notice_decision_recorded', $employee, $decision, ['number' => $case->number, 'kind' => $decision->kindLabel(), 'days' => $decision->shortfall_days],
            array_values(array_filter([$employee->user_id])));
    }

    private function assertDecidable(ExitCase $case): void
    {
        if (! $case->isOpen()) {
            throw new RuntimeException('The exit is not open.');
        }
        if ($case->type !== 'resignation') {
            throw new RuntimeException('A notice buy-out or waiver applies to resignations only.');
        }
        if (NoticeShortfall::days($case) <= 0) {
            throw new RuntimeException('There is no notice shortfall to buy out or waive.');
        }
        $this->assertSettlementOpen($case);
    }

    private function assertSettlementOpen(ExitCase $case): void
    {
        if (FinalSettlement::query()->withoutGlobalScope(AccessScope::class)->where('exit_case_id', $case->getKey())->whereIn('status', ['approved', 'paid'])->exists()) {
            throw new RuntimeException('The full & final settlement is already approved.');
        }
    }

    private function isLeaver(User $user, int $employeeId): bool
    {
        return (int) Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($employeeId)->value('user_id') === (int) $user->id;
    }

    private static function text(?string $value, int $max): ?string
    {
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
