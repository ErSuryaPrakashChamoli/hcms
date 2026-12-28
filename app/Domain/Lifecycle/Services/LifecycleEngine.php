<?php

namespace App\Domain\Lifecycle\Services;

use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoinerCodes;
use App\Domain\Employment\Services\JoiningReadiness;
use App\Domain\Entitlements\Enums\Capability;
use App\Domain\Entitlements\Services\BillableUnits;
use App\Domain\Entitlements\Services\Entitlements;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Events\EmployeeLifecycleChanged;
use App\Domain\Lifecycle\Exceptions\InvalidLifecycleTransitionException;
use App\Domain\Lifecycle\Models\EmployeeLifecycleTransition;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Blueprint §19–§20: validated state transitions that fan out to log, audit, timeline, event. */
final class LifecycleEngine
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly Timeline $timeline,
    ) {}

    private static int $mutating = 0;

    /** True while the engine (or an explicitly unguarded block) is changing lifecycle_state. */
    public static function isMutating(): bool
    {
        return self::$mutating > 0;
    }

    /** Run a callback that may set lifecycle_state directly (data migrations, tests, provisioning). Audited like any update. */
    public static function unguarded(\Closure $callback): mixed
    {
        self::$mutating++;

        try {
            return $callback();
        } finally {
            self::$mutating--;
        }
    }

    public function transition(
        Employee $employee,
        LifecycleState $to,
        CarbonInterface|string|null $effectiveDate = null,
        ?string $reason = null,
        array $metadata = [],
    ): Employee {
        $from = $employee->lifecycle_state;
        $date = Carbon::parse($effectiveDate ?? now())->startOfDay();

        if (! $from->canTransitionTo($to)) {
            throw InvalidLifecycleTransitionException::between($from, $to);
        }
        // HROne parity WO-4 (D-WO1): "not joined" closes an upcoming joiner's onboarding, position and reporting lines too, so it
        // is reached only through UpcomingJoiners::markNotJoining (which passes the reason); never as a bare state change.
        if ($to === LifecycleState::NotJoined && blank($metadata['not_joining_reason'] ?? null)) {
            throw new InvalidLifecycleTransitionException('Use "Mark as not joining" on the upcoming joiner: it needs a reason and closes their onboarding.');
        }
        // Employee intake: an upcoming joiner (pre-employee, pre-boarding, onboarding) becomes an employee only when the
        // organisation's joining requirements are met (JoiningReadiness: documents present / verified, details, preboarding
        // tasks, approval; HROne setup parity CA-4 is the first of them). A direct hire — recorded after they joined, by the
        // action that creates them (HireEmployeeAction, `hire = direct`) — had no pre-hire phase and is not checked.
        if (JoiningReadiness::guards($from, $to) && ($metadata['hire'] ?? null) !== 'direct') {
            app(JoiningReadiness::class)->assertCanJoin($employee);
        }
        // SaaS.3: shadow observation of the active-employee limit whenever someone becomes employed. The count runs
        // only for a tenant with a finite limit configured, and nothing here can refuse the transition.
        if (! $from->isEmployed() && $to->isEmployed()) {
            app(Entitlements::class)->observeLimit(Capability::ActiveEmployeesMax, 'employee.activate', fn () => app(BillableUnits::class)->activeEmployees() + 1);
        }

        return DB::transaction(function () use ($employee, $from, $to, $date, $reason, $metadata) {
            $attributes = ['lifecycle_state' => $to];

            $attributes += match ($to) {
                LifecycleState::Joined, LifecycleState::Probation => $employee->joining_date ? [] : ['joining_date' => $date],
                LifecycleState::Confirmed => ['confirmation_date' => $date],
                LifecycleState::Exited => ['exit_date' => $date],
                default => [],
            };
            // A joiner from a recruitment system gets their employee code now (JoinerCodes), before the move is announced.
            if (JoiningReadiness::guards($from, $to) && ($code = app(JoinerCodes::class)->take($employee)) !== null) {
                $temporary = $employee->employee_code;
                $attributes += ['employee_code' => $code, 'code_is_temporary' => false];
            }

            self::unguarded(fn () => $employee->withAuditReason($reason)->update($attributes));

            $transition = EmployeeLifecycleTransition::create([
                'employee_id' => $employee->getKey(),
                'from_state' => $from,
                'to_state' => $to,
                'effective_date' => $date,
                'reason' => $reason,
                'actor_id' => auth()->id(),
                'metadata' => $metadata === [] ? null : $metadata,
            ]);

            $this->audit->record(
                action: $to->auditAction(),
                module: 'lifecycle',
                entity: $employee,
                changes: [['field' => 'lifecycle_state', 'before' => $from, 'after' => $to]],
                reason: $reason,
                effectiveDate: $date,
                metadata: ['from' => $from->value, 'to' => $to->value] + $metadata,
            );

            $this->timeline->record(
                $employee,
                'lifecycle',
                $this->titleFor($to),
                $date,
                $reason,
                $transition,
                ['from' => $from->value, 'to' => $to->value],
            );

            if (isset($temporary)) {
                $this->timeline->record($employee, 'employee_code', 'Employee code given', $date, "{$temporary} → {$employee->employee_code}", $employee,
                    ['operation' => 'updated', 'before' => $temporary, 'after' => $employee->employee_code]);
            }

            EmployeeLifecycleChanged::dispatch($employee, $from, $to, $date, $reason);

            return $employee;
        });
    }

    private function titleFor(LifecycleState $state): string
    {
        return match ($state) {
            LifecycleState::Joined => 'Joined company',
            LifecycleState::Probation => 'Started probation',
            LifecycleState::Confirmed => 'Confirmed',
            LifecycleState::Active => 'Active',
            LifecycleState::OnLeave => 'Went on leave',
            LifecycleState::Suspended => 'Suspended',
            LifecycleState::NoticePeriod => 'Resignation / notice period started',
            LifecycleState::Exited => 'Exited company',
            LifecycleState::Alumni => 'Became alumni',
            LifecycleState::NotJoined => 'Did not join',
            default => $state->getLabel(),
        };
    }
}
