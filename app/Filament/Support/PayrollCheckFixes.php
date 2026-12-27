<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Payroll\Services\PayrollRunChecklist;
use App\Domain\Workflow\Models\WorkflowTask;
use App\Filament\Resources\AttendanceArrears\AttendanceArrearResource;
use App\Filament\Resources\CompensationChanges\CompensationChangeResource;
use App\Filament\Resources\ComplianceRules\ComplianceRuleResource;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\ExitCases\ExitCaseResource;
use App\Filament\Resources\LeaveEncashments\LeaveEncashmentResource;
use App\Filament\Resources\LeaveRequests\LeaveRequestResource;
use App\Filament\Resources\Loans\LoanResource;
use App\Filament\Resources\PayrollAdjustments\PayrollAdjustmentResource;
use App\Filament\Resources\PayrollUploads\PayrollUploadResource;
use App\Filament\Resources\ReimbursementClaims\ReimbursementClaimResource;
use App\Filament\Resources\TaxDeclarations\TaxDeclarationResource;
use App\Filament\Resources\VariablePayRequests\VariablePayRequestResource;
use App\Filament\Support\Compensation\AssignSalaryMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Owner, 2026-12-27: every pre-payroll check is fixed from the check itself. For one row of the checklist, the buttons
 * that clear it: `action` opens a drawer on the Run payroll page (salary, bank account, release, approve, attendance);
 * `url` opens the one record in a new tab, and the checks count again when the person comes back. Only what the person
 * may do is offered; the action or the screen asks again.
 */
final class PayrollCheckFixes
{
    /** @var Collection<int, Employee>|null the employees of the rows shown */
    private ?Collection $employees = null;

    /** @var array<string, ApprovalItem>|null what waits for this person's decision, by record ("loan:12") */
    private ?array $decisions = null;

    /** @param  list<array<string, mixed>>  $items  the checklist's items, whose rows are asked about */
    public function __construct(private readonly array $items) {}

    /**
     * @param  array<string, mixed>  $row
     * @return list<array{label: string, action?: string, arguments?: array<string, mixed>, url?: string, primary?: bool}>
     */
    public function for(string $key, array $row): array
    {
        $employee = isset($row['employee_id']) ? $this->employee((int) $row['employee_id']) : null;
        if (($row['pending'] ?? false) && ($item = $this->decision($row)) !== null) {
            return array_values(array_filter([
                $item->can('approve') ? ['label' => $item->label('approve'), 'action' => 'approveWaiting', 'arguments' => ['item' => $item->id], 'primary' => true] : null,
                $item->can('reject') ? ['label' => $item->label('reject'), 'action' => 'rejectWaiting', 'arguments' => ['item' => $item->id]] : null,
                $this->open($key, $row, $employee),
            ]));
        }

        return array_values(array_filter([
            match ($key) {
                'structure_missing' => ($row['proposed'] ?? false) ? $this->list(CompensationChangeResource::class, 'See the request', $row) : $this->salary($employee, 'Assign salary'),
                'pay_checks' => $this->salary($employee, 'Change salary'),
                'bank' => $employee !== null && auth()->user()?->can('updateSensitive', $employee) ? ['label' => 'Add bank account', 'action' => 'addBank', 'arguments' => ['employee' => $employee->id], 'primary' => true] : null,
                'holds' => isset($row['id']) && auth()->user()?->hasPermission('payroll.manage') ? ['label' => 'Release', 'action' => 'releaseHold', 'arguments' => ['hold' => $row['id']], 'primary' => true] : null,
                'no_shift' => $employee !== null && auth()->user()?->hasPermission('attendance.process') ? ['label' => 'Process attendance', 'action' => 'processPerson', 'arguments' => ['employee' => $employee->id], 'primary' => true] : null,
                default => null,
            },
            $this->open($key, $row, $employee),
        ]));
    }

    /** One button for everyone on the list, where there is one. */
    public function forAll(array $item): ?array
    {
        return $item['key'] === 'structure_missing' && count($item['employee_ids']) > 1 && AssignSalaryMany::allowed() ? ['label' => 'Assign to all', 'action' => 'assignSalaryMany'] : null;
    }

    /** @return array{label: string, action: string, arguments: array<string, mixed>, primary: bool}|null */
    private function salary(?Employee $employee, string $label): ?array
    {
        $user = auth()->user();

        return $employee !== null && $user !== null && $user->hasPermission('compensation.propose') && (int) $employee->user_id !== (int) $user->id
            ? ['label' => $label, 'action' => 'fixSalary', 'arguments' => ['employee' => $employee->id], 'primary' => true] : null;
    }

    /** @return array{label: string, url?: string, action?: string}|null the screen holding this one record */
    private function open(string $key, array $row, ?Employee $employee): ?array
    {
        $type = $row['type'] ?? null;

        return match (true) {
            $type === 'leave_request' => $this->view(LeaveRequestResource::class, 'Open request', $row['id']),
            $type === 'loan' => $this->view(LoanResource::class, 'Open loan', $row['id']),
            $type === 'employee_import' => $this->view(PayrollUploadResource::class, 'Open upload', $row['id']),
            $type === 'reimbursement_claim' => $this->list(ReimbursementClaimResource::class, 'Open claim', $row),
            $type === 'leave_encashment' => $this->list(LeaveEncashmentResource::class, 'Open encashment', $row),
            $type === 'variable_pay_request' => $this->list(VariablePayRequestResource::class, 'Open request', $row),
            $type === 'payroll_adjustment' => $this->list(PayrollAdjustmentResource::class, 'Open adjustment', $row),
            $type === 'attendance_arrear' => $this->list(AttendanceArrearResource::class, 'Open correction', $row),
            in_array($type, ['employee_tax_declaration', 'tds_employee_investment'], true) => $this->list(TaxDeclarationResource::class, 'Open declaration', $row),
            $key === 'salary_revisions' => $this->list(CompensationChangeResource::class, 'Open revision', $row),
            $key === 'tax_regime' => self::link(TaxDeclarationResource::class, 'Tax declarations', 'index'),
            $key === 'statutory' && $employee === null => $this->list(ComplianceRuleResource::class, 'Open rules', []),
            $key === 'statutory' => $this->edit($employee, 'Complete details', 'statutory'),
            $key === 'no_shift' && $employee !== null && (auth()->user()?->hasPermission('attendance.manage') ?? false) => ['label' => 'Assign schedule', 'action' => 'assignSchedule', 'arguments' => ['employee' => $employee->id]],
            in_array($key, ['employment_data', 'placement_data'], true) => $this->profile($employee, 'Change position'),
            in_array($key, ['final_settlements', 'exits'], true) => $this->exit($employee) ?? $this->profile($employee),
            $key === 'structure_missing', $key === 'holds' => null,
            default => $this->profile($employee),
        };
    }

    /** @return array{label: string, url: string}|null */
    private function exit(?Employee $employee): ?array
    {
        $case = $employee === null ? null : ExitCase::query()->where('employee_id', $employee->id)->latest('id')->first();

        return $case !== null && (bool) rescue(fn () => ExitCaseResource::canView($case), false, false) ? ['label' => 'Open exit', 'url' => ExitCaseResource::getUrl('view', ['record' => $case])] : null;
    }

    private function profile(?Employee $employee, string $label = 'Open employee'): ?array
    {
        return $employee !== null && EmployeeResource::canView($employee) ? ['label' => $label, 'url' => EmployeeResource::getUrl('view', ['record' => $employee]).($label === 'Open employee' ? '' : '#profile')] : null;
    }

    private function edit(?Employee $employee, string $label, string $step): ?array
    {
        return $employee !== null && auth()->user()?->can('updateSensitive', $employee) && EmployeeResource::canEdit($employee)
            ? ['label' => $label, 'url' => EmployeeResource::getUrl('edit', ['record' => $employee, 'step' => $step])] : $this->profile($employee);
    }

    private function view(string $resource, string $label, int $id): ?array
    {
        return self::link($resource, $label, 'view', ['record' => $id]);
    }

    private function list(string $resource, string $label, array $row): ?array
    {
        return self::link($resource, $label, 'index', array_filter(['search' => $row['code'] ?? null]));
    }

    private static function link(string $resource, string $label, string $page, array $parameters = []): ?array
    {
        return (bool) rescue(fn () => $resource::canAccess(), false, false) ? ['label' => $label, 'url' => $resource::getUrl($page, $parameters)] : null;
    }

    private function employee(int $id): ?Employee
    {
        $this->employees ??= Employee::query()->with('person')->whereKey(collect($this->items)->filter(fn (array $i) => PayrollRunChecklist::isOpen($i) || $i['skipped'] || $i['ticked'])
            ->flatMap(fn (array $i) => array_column($i['rows'], 'employee_id'))->filter()->unique()->all())->get()->keyBy('id');

        return $this->employees->get($id);
    }

    private function decision(array $row): ?ApprovalItem
    {
        if (! isset($row['type'], $row['id'])) {
            return null;
        }
        if ($this->decisions === null) {
            $this->decisions = [];
            foreach (app(ApprovalCenter::class)->pending(auth()->user()) as $item) {
                $record = $item->record instanceof WorkflowTask ? $item->record->instance?->subject : $item->record;
                if ($record !== null && $item->isDecision()) {
                    $this->decisions[Str::snake(class_basename($record)).':'.$record->getKey()] ??= $item;
                }
            }
        }

        return $this->decisions[$row['type'].':'.$row['id']] ?? null;
    }
}
