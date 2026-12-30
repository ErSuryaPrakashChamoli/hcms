<?php

namespace App\Filament\Support\Pages\Concerns;

use App\Domain\Attendance\Models\WorkSchedule;
use App\Domain\Attendance\Services\AttendanceMonthRuns;
use App\Domain\Attendance\Services\ScheduleAssignments;
use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Employment\Actions\ChangeBankAccountAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Enterprise\Services\CurrencyRates;
use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\ApprovalDecisions;
use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Payroll\Models\SalaryHold;
use App\Domain\Payroll\Services\PayrollRunChecklist;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\SalaryHolds;
use App\Filament\Pages\RunPayroll;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\Compensation\ArrearsQuestion;
use App\Filament\Support\Compensation\AssignSalaryMany;
use App\Filament\Support\Compensation\SalaryChangeWizard;
use App\Filament\Support\ProfileChangeActions;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Owner, 2026-12-27: the drawers that fix (or skip) a pre-payroll check on the Run payroll page. Each one goes through the
 * service the module's own screen uses, so its permissions, refusals, approvals and audit are the same; the checks count
 * again when it closes.
 *
 * @mixin RunPayroll
 */
trait FixesPayrollChecks
{
    /** @var array<int, Employee> */
    private array $people = [];

    public function fixSalaryAction(): Action
    {
        return Action::make('fixSalary')->label('Assign salary')
            ->authorize(fn () => auth()->user()->hasPermission('compensation.propose'))
            ->modalHeading(fn (array $arguments) => SalaryChangeWizard::PURPOSES[$this->salaryPurpose($arguments)].' · '.$this->person($arguments)->auditLabel())
            ->modalWidth(Width::FiveExtraLarge)->modalSubmitActionLabel('Propose')
            ->mountUsing(function (array $arguments, $schema) {
                abort_if((int) $this->person($arguments)->user_id === (int) auth()->id(), 403);
                SalaryChangeWizard::auditOpening($this->person($arguments), $this->salaryPurpose($arguments));
                $schema?->fill();
            })
            ->steps(fn (array $arguments) => SalaryChangeWizard::steps($this->person($arguments), $this->salaryPurpose($arguments), $this->monthStart()))
            ->action(function (array $arguments, array $data) {
                if (SalaryChangeWizard::submit($this->person($arguments), $data, $this->salaryPurpose($arguments)) !== null) {
                    $this->recount();
                }
            });
    }

    public function assignSalaryManyAction(): Action
    {
        return Action::make('assignSalaryMany')->label('Assign to all')->icon(Heroicon::OutlinedBanknotes)
            ->authorize(fn () => AssignSalaryMany::allowed())
            ->modalHeading(fn () => 'Assign salary · '.count($this->withoutSalary()).' employees')
            ->modalWidth(Width::FourExtraLarge)->modalSubmitActionLabel('Start')
            ->fillForm(fn () => ['change_type' => 'hire', 'effective_from' => $this->monthStart(), 'salary_structure_id' => SalaryAssignments::APPLIES, 'ctc_mode' => 'amount', 'currency' => app(CurrencyRates::class)->baseCurrency(), 'submit' => true])
            ->steps(fn () => AssignSalaryMany::steps(Employee::query()->with('person')->whereKey($this->withoutSalary())->orderBy('employee_code')->get()))
            ->action(function (array $data) {
                if (AssignSalaryMany::start($this->withoutSalary(), $data)) {
                    $this->recount();
                }
            });
    }

    public function addBankAction(): Action
    {
        return Action::make('addBank')->label('Add bank account')
            ->modalHeading(fn (array $arguments) => 'Bank account · '.$this->person($arguments)->auditLabel())
            ->modalWidth(Width::TwoExtraLarge)->modalSubmitActionLabel('Save')
            ->mountUsing(function (array $arguments, $schema) {
                abort_unless(auth()->user()->can('updateSensitive', $this->person($arguments)), 403);
                $schema?->fill(['account_holder_name' => $this->person($arguments)->person?->full_name, 'is_primary' => true]);
            })
            ->schema([
                TextInput::make('account_holder_name')->required()->maxLength(255),
                TextInput::make('bank_name')->required()->maxLength(255),
                TextInput::make('ifsc')->label('IFSC')->maxLength(16)->regex('/^[A-Z]{4}0[A-Z0-9]{6}$/')->placeholder('ABCD0123456'),
                TextInput::make('account_number')->required()->maxLength(34)->password()->revealable(),
                Toggle::make('is_primary')->label('Primary (salary) account')->default(true),
                AuditReasonField::make(),
            ])
            ->action(function (array $arguments, array $data) {
                $reason = AuditReasonField::extract($data);
                ProfileChangeActions::run(fn () => app(ChangeBankAccountAction::class)->add($this->person($arguments), $data, auth()->user(), $reason));
                Notification::make()->success()->title('Bank account added')->send();
                $this->recount();
            });
    }

    public function releaseHoldAction(): Action
    {
        return Action::make('releaseHold')->label('Release')->authorize(fn () => auth()->user()->hasPermission('payroll.manage'))
            ->modalHeading(fn (array $arguments) => 'Release salary · '.$this->hold($arguments)->employee?->auditLabel())->modalSubmitActionLabel('Release')
            ->schema([
                Textarea::make('note')->required()->maxLength(500),
                TextInput::make('reference')->label('Payment reference (if paid outside the bank file)')->maxLength(120),
            ])
            ->action(fn (array $arguments, array $data) => $this->attempt(fn () => app(SalaryHolds::class)->release($this->hold($arguments), $data['note'], ($data['reference'] ?? null) ?: null), 'Salary released'));
    }

    public function assignScheduleAction(): Action
    {
        return Action::make('assignSchedule')->label('Assign schedule')
            ->modalHeading(fn (array $arguments) => 'Work schedule · '.$this->person($arguments)->auditLabel())->modalSubmitActionLabel('Assign')
            ->mountUsing(function (array $arguments, $schema) {
                abort_unless(auth()->user()->hasPermission('attendance.manage'), 403);
                $schema?->fill(['effective_from' => $this->monthStart(), 'process' => true]);
            })
            ->schema([
                Select::make('work_schedule_id')->label('Schedule')->required()->options(fn () => WorkSchedule::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all()),
                DatePicker::make('effective_from')->native(false)->required(),
                Toggle::make('process')->label('Process their attendance again')->visible(fn () => auth()->user()->hasPermission('attendance.process')),
                AuditReasonField::make(),
            ])
            ->action(fn (array $arguments, array $data) => $this->attempt(function () use ($arguments, $data) {
                $process = (bool) ($data['process'] ?? false);
                $reason = AuditReasonField::extract($data);
                app(ScheduleAssignments::class)->assign($this->person($arguments), WorkSchedule::query()->findOrFail($data['work_schedule_id']), $data['effective_from'], $reason, auth()->user());
                if ($process) {
                    $this->process([(int) $arguments['employee']]);
                }
            }, 'Schedule assigned'));
    }

    public function processPersonAction(): Action
    {
        return Action::make('processPerson')->label('Process attendance')->authorize(fn () => auth()->user()->hasPermission('attendance.process'))
            ->requiresConfirmation()->modalHeading(fn (array $arguments) => 'Process attendance · '.$this->person($arguments)->auditLabel())
            ->action(fn (array $arguments) => $this->attempt(fn () => $this->process([(int) $arguments['employee']]), 'Attendance is being processed'));
    }

    public function approveWaitingAction(): Action
    {
        return $this->decideAction('approveWaiting', 'Approve', 'approve')->color('success')->schema(fn (array $arguments) => [
            ArrearsQuestion::field(fn () => ($item = $this->waiting($arguments)) === null ? null : app(ApprovalDecisions::class)->arrearsQuestion(auth()->user(), $item)),
            Textarea::make('note')->maxLength(500),
        ]);
    }

    public function rejectWaitingAction(): Action
    {
        return $this->decideAction('rejectWaiting', 'Reject', 'reject')->color('danger')->schema([Textarea::make('note')->label('Reason')->required()->maxLength(500)]);
    }

    /** Skip one check (`check`), or, without it, attendance and everything still open. */
    public function skipCheckAction(): Action
    {
        return Action::make('skipCheck')->label('Skip')->icon(Heroicon::OutlinedForward)->color('gray')
            ->authorize(fn () => auth()->user()->hasPermission('payroll.calculate'))
            ->visible(fn () => app(PayrollRunChecklist::class)->skippingAllowed())
            ->modalHeading(fn (array $arguments) => isset($arguments['check']) ? 'Skip: '.$this->checkLabel($arguments['check']) : 'Skip everything still open')
            ->modalDescription(fn (array $arguments) => $this->skipEffect($arguments['check'] ?? null))
            ->modalSubmitActionLabel('Skip')->modalWidth(Width::Large)
            ->schema(fn (array $arguments) => [Textarea::make('reason')->label('Why')->required($this->skipNeedsReason($arguments['check'] ?? null))->maxLength(255)])
            ->action(fn (array $arguments, array $data) => $this->attempt(function () use ($arguments, $data) {
                [$year, $month] = $this->period();
                app(PayrollRunChecklist::class)->skip((int) $this->companyId(), $year, $month, isset($arguments['check']) ? [(string) $arguments['check']] : null, auth()->user(), $data['reason'] ?? null);
            }, 'Skipped'));
    }

    /** Take a tick or a skip back. */
    public function undoCheck(string $key): void
    {
        abort_unless(auth()->user()?->hasPermission('payroll.calculate'), 403);
        [$year, $month] = $this->period();
        $this->attempt(fn () => app(PayrollRunChecklist::class)->undo((int) $this->companyId(), $year, $month, $key, auth()->user()), $this->checkLabel($key).' is open again');
    }

    // --- Internals ----------------------------------------------------------------------------------------------------

    private function decideAction(string $name, string $label, string $decision): Action
    {
        return Action::make($name)->label($label)->requiresConfirmation()->modalHeading(fn (array $arguments) => $label.($this->waiting($arguments)?->title !== null ? ' · '.$this->waiting($arguments)->title : ''))
            ->modalDescription(fn (array $arguments) => collect([$this->waiting($arguments)?->subject, $this->waiting($arguments)?->reason])->filter()->implode(' · ') ?: null)
            ->action(fn (array $arguments, array $data) => $this->attempt(fn () => app(ApprovalDecisions::class)->decide(auth()->user(), (string) ($arguments['item'] ?? ''), $decision, $data['note'] ?? null, arrears: ArrearsQuestion::answer($data)), $decision === 'approve' ? 'Approved' : 'Rejected'));
    }

    private function waiting(array $arguments): ?ApprovalItem
    {
        return app(ApprovalCenter::class)->find(auth()->user(), (string) ($arguments['item'] ?? ''));
    }

    /** Run a fix: say it is done, or why not; either way the checks count again. */
    private function attempt(callable $fix, string $done): void
    {
        try {
            $fix();
            Notification::make()->success()->title($done)->send();
        } catch (RuntimeException|InvalidArgumentException|AuthorizationException $e) {
            Notification::make()->danger()->title('Not done')->body($e->getMessage())->persistent()->send();
        }
        $this->recount();
    }

    /** The employee a drawer is about: only somebody of this company's pay month, inside the person's access scope. */
    private function person(array $arguments): Employee
    {
        [$year, $month] = $this->period();
        [$start, $end] = app(PayrollRunChecklist::class)->bounds((int) $this->companyId(), $year, $month);

        return $this->people[(int) ($arguments['employee'] ?? 0)] ??= app(PayrollRuns::class)->populationIn((int) $this->companyId(), $start, $end)
            ->with('person')->whereKey((int) ($arguments['employee'] ?? 0))->firstOrFail();
    }

    private function hold(array $arguments): SalaryHold
    {
        return SalaryHold::query()->with('employee.person')->findOrFail((int) ($arguments['hold'] ?? 0));
    }

    private function salaryPurpose(array $arguments): string
    {
        return app(CompensationOutput::class)->history($this->person($arguments))->isEmpty() ? 'assign' : 'revise';
    }

    /** @return list<int> everyone on the "Salary structure missing" list whose salary is not proposed yet */
    private function withoutSalary(): array
    {
        return array_values(array_map('intval', collect($this->items() ?? [])->firstWhere('key', 'structure_missing')['employee_ids'] ?? []));
    }

    /** @param  list<int>  $employeeIds */
    private function process(array $employeeIds): void
    {
        [$year, $month] = $this->period();
        $people = collect($employeeIds)->map(fn (int $id) => $this->person(['employee' => $id]));
        app(AttendanceMonthRuns::class)->start((int) $this->companyId(), $year, $month, $people, auth()->user(), []);
    }

    private function monthStart(): string
    {
        [$year, $month] = $this->period();

        return app(PayrollRunChecklist::class)->bounds((int) $this->companyId(), $year, $month)[0]->toDateString();
    }

    private function checkLabel(string $key): string
    {
        return $key === PayrollRunChecklist::ATTENDANCE ? 'Attendance' : (PayrollRunChecklist::ITEMS[$key][0] ?? 'Check');
    }

    private function skipEffect(?string $key): string
    {
        if ($key !== null) {
            return PayrollRunChecklist::SKIP_EFFECTS[$key] ?? 'People are paid on what is on record now.';
        }
        $open = collect($this->items() ?? [])->filter(PayrollRunChecklist::isOpen(...));

        return $open->pluck('label')->implode(', ').'.'.($open->contains('key', 'structure_missing') ? ' People without a salary structure are left out and not paid this month.' : '');
    }

    private function skipNeedsReason(?string $key): bool
    {
        if ($key === PayrollRunChecklist::ATTENDANCE) {
            return true;
        }
        $attendance = $key === null && $this->attendanceRequired() ? $this->attendance() : null;

        return ($attendance !== null && ! ($attendance['done'] ?? true) && ! ($attendance['skipped'] ?? false))
            || collect($this->items() ?? [])->filter(fn (array $i) => ($key === null || $i['key'] === $key) && PayrollRunChecklist::isOpen($i))->contains('status', PayrollRunChecklist::BLOCKED);
    }
}
