<?php

namespace App\Domain\Employment\Listeners;

use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Employment\Services\RecruitmentOfferedPay;
use App\Domain\Employment\Services\RecruitmentSchedules;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Enterprise\Services\Webhooks;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Events\EmployeeLifecycleChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * RMS integration: keeps an open recruitment hand-over in step with what HR does to the joiner in HumIQ.
 *
 * - Marked as not joining (by HR or from the recruitment system) → not_joined, with the reason code.
 * - Marked as joined (Joined, Probation, Confirmed, Active from a pre-joining state) → joined. The webhook employee.joined
 *   is the lifecycle event itself (WebhookEventBridge). The shift handed over becomes their work schedule then
 *   (RecruitmentSchedules), and the salary approved in recruitment their first salary (RecruitmentOfferedPay).
 * - A returning employee re-employed (Exited / Alumni → Active) → joined, and employee.joined goes to the recruitment
 *   system that handed them over (for everyone else it is a rehire, employee.active / employee.rehired).
 */
final class SyncRecruitmentHandOver
{
    private const JOINED = [LifecycleState::Joined, LifecycleState::Probation, LifecycleState::Confirmed, LifecycleState::Active];

    public function handle(EmployeeLifecycleChanged $event): void
    {
        $handOver = RecruitmentHandOver::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $event->employee->getKey())->where('status', 'upcoming')->latest('id')->first();
        if ($handOver === null) {
            return;
        }
        $versions = (array) ($handOver->field_versions ?? []);
        $versions['status'] = now()->utc()->format('Y-m-d\TH:i:s.u\Z');

        if ($event->to === LifecycleState::NotJoined) {
            $reason = app(UpcomingJoiners::class)->notJoining($event->employee)['code'] ?? null;
            $handOver->forceFill(['status' => 'not_joined', 'not_joined_reason' => $reason !== null ? mb_substr($reason, 0, 64) : null, 'field_versions' => $versions])->save();

            return;
        }
        if (! in_array($event->to, self::JOINED, true)) {
            return;
        }
        $rejoined = $handOver->returning && in_array($event->from, [LifecycleState::Exited, LifecycleState::Alumni], true);
        if (! $rejoined && ! ($event->from?->isPreJoining() || $event->from === LifecycleState::Onboarding)) {
            return;
        }
        $handOver->forceFill(['status' => 'joined', 'field_versions' => $versions])->save();
        try {
            DB::transaction(fn () => app(RecruitmentSchedules::class)->onJoining($handOver, $event->employee, Carbon::parse($event->effectiveDate)));
        } catch (Throwable $e) {
            report($e); // a schedule HR can assign never stops someone from joining
        }
        // After the joining is saved, so nothing about the salary can undo it; the daily command tries again.
        DB::afterCommit(function () use ($event) {
            try {
                AccessScope::withoutScoping(fn () => app(RecruitmentOfferedPay::class)->assign($event->employee->fresh()));
            } catch (Throwable $e) {
                report($e);
            }
        });

        if ($rejoined) {
            $employee = $event->employee;
            app(Webhooks::class)->publish('employee.joined', ['employee_id' => $employee->getKey(), 'employee_code' => $employee->employee_code, 'from' => $event->from?->value,
                'to' => LifecycleState::Joined->value, 'effective_date' => $event->effectiveDate->toDateString(), 'joining_date' => $event->effectiveDate->toDateString()]
                + RecruitmentHandOvers::webhookContext($employee), $employee, onlyForIntegration: (int) $handOver->integration_system_id);
        }
    }
}
