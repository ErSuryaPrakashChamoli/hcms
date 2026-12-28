<?php

namespace App\Domain\Employment\Actions;

use App\Domain\Configuration\Services\PolicyResolver;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\EmployeeCodeGenerator;
use App\Domain\Employment\Services\RecruitmentMasters;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Lifecycle\Services\LifecycleEngine;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Level;
use App\Domain\Organisation\Models\Location;
use App\Domain\People\Models\Person;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * RMS hand-over (§89): offer accepted -> pre-employee -> preboarding. Positions are given by
 * codes so the recruitment system never needs HumIQ ids. Idempotent on external_reference.
 *
 * RMS integration (Integration Hub events, RecruitmentHandOvers): the position may instead be given as resolved ids
 * (`position_ids`, `manager_id`), the offer may be only released (`offer.accepted_at` present and null keeps
 * offer_accepted_at empty; absent keeps the legacy meaning "accepted now"), and `employee.created` is announced
 * (EmploymentEvent, with the code, the expected joining date and the source) unless the caller announces it itself
 * after linking its references ($announce = false). Never payroll-eligible: the joiner stays in preboarding.
 */
final class CreatePreEmployeeAction
{
    public function __construct(
        private readonly EmployeeCodeGenerator $codes,
        private readonly AssignPositionAction $positions,
        private readonly ChangeManagerAction $managers,
        private readonly LifecycleEngine $lifecycle,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  person{first_name,last_name,...}, offer{external_reference, expected_joining_date, accepted_at}, position{company_code, ...}, manager_code?
     */
    public function handle(array $payload, ?string $reason = null, bool $announce = true): Employee
    {
        $reference = $payload['offer']['external_reference'] ?? null;

        if ($reference && $existing = Employee::query()->where('external_reference', $reference)->first()) {
            return $existing;
        }

        return DB::transaction(function () use ($payload, $reason, $reference, $announce) {
            $position = isset($payload['position_ids']) ? $this->checkedIds((array) $payload['position_ids']) : $this->resolvePosition($payload['position'] ?? []);
            $person = new Person(array_intersect_key($payload['person'] ?? [], array_flip(['first_name', 'middle_name', 'last_name', 'preferred_name', 'date_of_birth', 'gender', 'nationality', 'personal_email', 'personal_phone'])));
            $person->withAuditReason($reason)->save();

            $joining = Carbon::parse($payload['offer']['expected_joining_date'] ?? now()->addWeeks(2))->startOfDay();

            $employee = new Employee([
                'person_id' => $person->id,
                'employee_code' => $payload['employee_code'] ?? $this->codes->next($position['company_id'], isset($position['employment_type_id']) ? (int) $position['employment_type_id'] : null),
                'code_is_temporary' => isset($payload['employee_code']) && ($payload['code_is_temporary'] ?? false),
                'lifecycle_state' => LifecycleState::PreEmployee,
                'source' => $payload['source'] ?? 'rms',
                'external_reference' => $reference,
                'expected_joining_date' => $joining,
                'offer_accepted_at' => isset($payload['offer']['accepted_at']) ? Carbon::parse($payload['offer']['accepted_at'])
                    : (array_key_exists('accepted_at', (array) ($payload['offer'] ?? [])) ? null : now()),
                'probation_end_date' => $joining->copy()->addMonths((int) $this->settings->get('employee.probation.default_months', 6)),
                'work_email' => $payload['work_email'] ?? null,
            ]);
            $employee->withAuditReason($reason)->save();

            // Master relationships R2: the employment data requirements' warnings travel back with the employee.
            $seat = $this->positions->handle($employee, $position, 'hire', $joining, $reason);
            $employee->requirementWarnings = $seat->requirementWarnings;
            $employee->requirementProblems = $seat->requirementProblems;

            // Employee intake: the same probation as a hire through the form or an upload — the confirmation policy that applies
            // once the position is known, else the organisation's default.
            $months = app(PolicyResolver::class)->resolve('confirmation', $employee, $joining)?->setting('probation_months');
            if (is_numeric($months)) {
                $employee->withAuditReason($reason)->update(['probation_end_date' => $joining->copy()->addMonths((int) $months)]);
            }

            if (! empty($payload['manager_id'])) {
                $this->managers->handle($employee, Employee::query()->findOrFail((int) $payload['manager_id']), 'line', $joining, $reason);
            } elseif (! empty($payload['manager_code'])) {
                $manager = Employee::query()->where('employee_code', $payload['manager_code'])->first() ?? throw new InvalidArgumentException("Unknown manager code [{$payload['manager_code']}].");
                $this->managers->handle($employee, $manager, 'line', $joining, $reason);
            }

            $this->lifecycle->transition($employee, LifecycleState::Preboarding, now(), $reason);

            if ($announce) {
                EmploymentEvent::dispatch('employee.created', $employee, $employee, ['employee_code' => $employee->employee_code, 'expected_joining_date' => $joining->toDateString(), 'source' => $employee->source]);
            }

            return $employee->refresh();
        });
    }

    /**
     * Already-resolved dimension ids (RecruitmentMasters): only the known dimension columns, company required.
     *
     * @return array<string, int>
     */
    private function checkedIds(array $ids): array
    {
        $position = array_map('intval', array_filter(array_intersect_key($ids, array_flip(['company_id', ...array_column(RecruitmentMasters::DIMENSIONS, 1)])), fn ($v) => $v !== null && $v !== ''));
        if (empty($position['company_id'])) {
            throw new InvalidArgumentException('A company is required.');
        }

        return $position;
    }

    /** @return array<string, int> */
    private function resolvePosition(array $codes): array
    {
        $map = [
            'company_code' => ['company_id', Company::class],
            'location_code' => ['location_id', Location::class],
            'department_code' => ['department_id', Department::class],
            'designation_code' => ['designation_id', Designation::class],
            'level_code' => ['level_id', Level::class],
            'grade_code' => ['grade_id', Grade::class],
            'employment_type_code' => ['employment_type_id', EmploymentType::class],
        ];
        $position = [];

        foreach ($map as $codeKey => [$column, $model]) {
            if (! empty($codes[$codeKey])) {
                $position[$column] = $model::query()->where('code', $codes[$codeKey])->value('id')
                    ?? throw new InvalidArgumentException("Unknown {$codeKey} [{$codes[$codeKey]}].");
            }
        }

        if (empty($position['company_id'])) {
            throw new InvalidArgumentException('position.company_code is required.');
        }

        return $position;
    }
}
