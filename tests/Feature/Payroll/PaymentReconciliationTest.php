<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeBankAccount;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\UserAccessScope;
use App\Domain\Organisation\Models\Department;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollPaymentLine;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\Payslip;
use App\Domain\Payroll\Services\BankFile;
use App\Domain\Payroll\Services\PayrollMonthReopen;
use App\Domain\Payroll\Services\PayrollPayments;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\PayslipPublishing;
use App\Domain\Payroll\Services\SalaryHolds;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\MyPayslips;
use App\Filament\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Resources\PayrollRuns\RelationManagers\PaymentsRelationManager;
use App\Support\Storage\StagedUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

// Salary payment reconciliation (PayrollPayments; decisions D41–D47 in docs/hcm-programme/decision-log.md).
beforeEach(function () {
    $this->travelTo('2026-09-21 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->preparer = tenantUser($this->tenant, ['payroll.*', 'employee.*']);
    $this->approver = tenantUser($this->tenant, ['payroll.*', 'employee.*']);
    $this->actingAs($this->preparer);
    $this->company = payrollCompany();
    $this->runs = app(PayrollRuns::class);
    $this->payments = app(PayrollPayments::class);
    $this->a = salariedEmployee(600000, ['payroll.payslip']);
    $this->b = salariedEmployee(480000);
    $this->c = salariedEmployee(360000);
    foreach ([$this->a, $this->b, $this->c] as $i => $employee) {
        EmployeeBankAccount::create(['employee_id' => $employee->id, 'account_holder_name' => 'Holder '.$i, 'bank_name' => 'HDFC', 'account_number' => '50100000000'.($i + 1), 'ifsc' => 'HDFC0000001', 'is_primary' => true]);
    }
    // Prepared by the preparer, approved and closed by the approver.
    $this->close = function (): PayrollRun {
        $run = $this->runs->calculate($this->runs->open($this->company, 2026, 9, $this->preparer), $this->preparer);

        return $this->runs->finalize($this->runs->approve($this->runs->validate($run), $this->approver, 'ok'), $this->approver);
    };
});

function rcLine(PayrollRun $run, Employee $employee): PayrollPaymentLine
{
    return PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->where('employee_id', $employee->id)->sole();
}

function rcFile(string $content, string $extension = 'csv'): string
{
    $path = tempnam(sys_get_temp_dir(), 'rc-response-').'.'.$extension;
    file_put_contents($path, $content);

    return $path;
}

it('makes a payment line per employee as the run closes, and on first open for runs closed before', function () {
    $run = ($this->close)();
    $lines = PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->orderBy('id')->get();

    expect($lines)->toHaveCount(3)
        ->and($lines->pluck('status')->unique()->all())->toBe(['pending'])
        ->and($lines->pluck('attempt')->unique()->all())->toBe([1])
        ->and((float) rcLine($run, $this->a)->amount)->toBe((float) PayrollEntry::query()->where('payroll_run_id', $run->id)->where('employee_id', $this->a->id)->value('net_pay'))
        ->and(rcLine($run, $this->a)->account_reference)->toBe('••••0001')
        ->and(rcLine($run, $this->a)->account_hash)->toBe(PayrollPaymentLine::accountHash('501000000001'))
        ->and($this->payments->label($run))->toBe('0 of 3 paid')
        ->and(AuditEvent::query()->where('entity_type', PayrollRun::class)->where('entity_id', (string) $run->id)->where('action', 'CREATE')->whereNotNull('metadata->payment_lines')->sole()->metadata['payment_lines'])->toBe(3);

    // A run closed before payment lines existed gets them on first open; one already marked paid gets them paid.
    PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->delete();
    expect($this->payments->ensureLines($run))->toBe(3)->and($this->payments->ensureLines($run))->toBe(3);
    $run = $this->runs->markPaid($run->refresh(), '2026-09-20', $this->approver);
    PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->delete();
    expect($this->payments->summary($run->refresh()))->toMatchArray(['total' => 3, 'paid' => 3])
        ->and(rcLine($run, $this->b)->paid_on->toDateString())->toBe('2026-09-20');

    // The lines are history: amount and employee never change, and they are not deleted.
    $line = rcLine($run, $this->c);
    expect(fn () => $line->update(['amount' => 1]))->toThrow(RuntimeException::class, 'keeps its employee')
        ->and(fn () => $line->delete())->toThrow(RuntimeException::class, 'kept as history');
});

it('keeps markPaid as it was: every pending payment is paid and the run is paid; payments not paid keep it closed', function () {
    $run = ($this->close)();
    $paid = $this->runs->markPaid($run, '2026-09-30', $this->approver);

    expect($paid->status)->toBe('paid')->and($paid->paid_at->toDateString())->toBe('2026-09-30')
        ->and($this->payments->summary($paid))->toMatchArray(['total' => 3, 'paid' => 3])
        ->and(rcLine($paid, $this->a)->paid_on->toDateString())->toBe('2026-09-30')
        ->and(AuditEvent::query()->where('entity_type', PayrollRun::class)->where('action', 'UPDATE')->latest('id')->first()->metadata['payment_lines'])->toBe(3)
        ->and(fn () => $this->runs->markPaid($paid, '2026-09-30'))->toThrow(RuntimeException::class, 'Only a finalized run');
});

it('leaves the run closed while a payment failed, and pays it when the last one is paid', function () {
    $run = ($this->close)();
    $this->payments->record($run, [rcLine($run, $this->b)->id], 'failed', $this->preparer, reason: 'Account closed');

    $run = $this->runs->markPaid($run, '2026-09-20', $this->approver);
    expect($run->status)->toBe('finalized')
        ->and($this->payments->label($run))->toBe('2 of 3 paid · 1 failed')
        ->and(rcLine($run, $this->b)->status)->toBe('failed');

    // Paid another way (by cheque): the run is paid on the latest payment date.
    $this->payments->record($run, [rcLine($run, $this->b)->id], 'paid', $this->preparer, '2026-09-21', 'CHQ 000123');
    expect($run->refresh()->status)->toBe('paid')->and($run->paid_at->toDateString())->toBe('2026-09-21')
        ->and(rcLine($run, $this->b)->history[0])->toMatchArray(['attempt' => 1, 'status' => 'failed', 'reason' => 'Account closed']);
});

it('records outcomes one by one and in bulk, audited, refusing what a payment cannot take', function () {
    $run = ($this->close)();
    [$a, $b, $c] = [rcLine($run, $this->a), rcLine($run, $this->b), rcLine($run, $this->c)];

    expect(fn () => $this->payments->record($run, [$a->id], 'failed', $this->preparer))->toThrow(RuntimeException::class, 'Give the reason')
        ->and(fn () => $this->payments->record($run, [$a->id], 'paid', $this->preparer, '2026-09-25'))->toThrow(RuntimeException::class, 'future');

    $result = $this->payments->record($run, [$a->id, $b->id], 'paid', $this->preparer, '2026-09-20', 'UTR-BATCH-1');
    expect($result)->toBe(['done' => 2, 'skipped' => []])
        ->and($a->refresh()->only(['status', 'bank_reference']))->toBe(['status' => 'paid', 'bank_reference' => 'UTR-BATCH-1'])
        ->and($a->recorded_by)->toBe($this->preparer->id)
        ->and(AuditEvent::query()->where('action', 'BULK_OPERATION')->where('metadata->label', 'Salary payments: paid')->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('entity_type', PayrollPaymentLine::class)->where('entity_id', (string) $a->id)->where('action', 'UPDATE')->with('fieldChanges')->sole()
            ->fieldChanges->firstWhere('field', 'status')->after)->toBe('paid');

    // Already paid, or on hold, is skipped with the reason; a hold is released before paying.
    $again = $this->payments->record($run, [$a->id], 'paid', $this->preparer, '2026-09-20');
    expect($again['done'])->toBe(0)->and($again['skipped'][0])->toContain('already paid');
    $this->payments->record($run, [$c->id], 'on_hold', $this->preparer, reason: 'Bank details being checked');
    expect($this->payments->record($run, [$c->id], 'paid', $this->preparer, '2026-09-21')['skipped'][0])->toContain('on hold')
        ->and($this->payments->record($run, [$c->id], 'pending', $this->preparer)['done'])->toBe(1);
    $this->payments->record($run, [$c->id], 'paid', $this->preparer, '2026-09-21', 'UTR-3');
    expect($run->refresh()->status)->toBe('paid')->and($run->paid_at->toDateString())->toBe('2026-09-21');

    // A credit the bank returns later shows on its line; the paid run stays paid (decision D44).
    $this->payments->record($run, [$b->id], 'returned', $this->preparer, reason: 'Credit returned: account frozen');
    expect($run->refresh()->status)->toBe('paid')
        ->and($this->payments->label($run))->toBe('2 of 3 paid · 1 returned')
        ->and(AuditEvent::query()->where('entity_type', PayrollPaymentLine::class)->where('entity_id', (string) $b->id)->latest('id')->first()->reason)->toBe('Credit returned: account frozen');
});

it('checks a bank response file first, flags amount differences and unknown rows, and applies only on confirmation', function () {
    $run = ($this->close)();
    [$a, $b, $c] = [rcLine($run, $this->a), rcLine($run, $this->b), rcLine($run, $this->c)];
    $csv = "Employee Code,Beneficiary Account Number,Amount,Status,UTR,Value Date,Remarks\n"
        ."{$this->a->employee_code},,\"".number_format((float) $a->amount, 2, '.', ',')."\",Success,UTR0001,20/09/2026,\n"
        .",501000000002,{$b->amount},Rejected,,,Account closed\n"
        ."{$this->c->employee_code},,".((float) $c->amount + 1).",Success,UTR0003,20/09/2026,\n"
        ."ZZ999,,1000,Success,UTR0009,20/09/2026,\n"
        ."{$this->a->employee_code},,{$a->amount},Maybe,,,\n";
    $rows = $this->payments->readResponse(rcFile($csv), 'response.csv');
    $check = $this->payments->check($run, $rows);

    expect(collect($check['rows'])->pluck('outcome')->all())->toBe(['apply', 'apply', 'mismatch', 'unknown', 'invalid'])
        ->and($check['counts'])->toMatchArray(['apply' => 2, 'mismatch' => 1, 'unknown' => 1, 'invalid' => 1])
        ->and($check['rows'][1]['account'])->toBe('••••0002')
        ->and(collect($check['rows'])->pluck('account')->filter()->implode(''))->not->toContain('501000000002')
        ->and(PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->pluck('status')->unique()->all())->toBe(['pending']); // nothing changed yet

    $result = $this->payments->applyResponse($run, $rows, $this->preparer, 'response.csv');
    expect($result['applied'])->toBe(2)
        ->and($a->refresh()->only(['status', 'bank_reference']))->toBe(['status' => 'paid', 'bank_reference' => 'UTR0001'])
        ->and($a->paid_on->toDateString())->toBe('2026-09-20')
        ->and($b->refresh()->only(['status', 'failure_reason']))->toBe(['status' => 'failed', 'failure_reason' => 'Account closed'])
        // HumIQ's amount stands: the differing row is not applied.
        ->and($c->refresh()->status)->toBe('pending')->and((float) $c->amount)->toBe((float) PayrollEntry::query()->whereKey($c->payroll_entry_id)->value('net_pay'))
        ->and(AuditEvent::query()->where('action', 'IMPORT')->where('entity_type', PayrollRun::class)->sole()->metadata)->toMatchArray(['import' => 'bank_response', 'file' => 'response.csv', 'applied' => 2, 'mismatch' => 1, 'unknown' => 1]);

    // The same file again changes nothing.
    expect($this->payments->check($run, $rows)['counts'])->toMatchArray(['apply' => 0, 'no_change' => 2]);

    // An Excel file is read too; a file without the needed columns is refused.
    $xlsx = tempnam(sys_get_temp_dir(), 'rc-').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($xlsx);
    $writer->addRow(Row::fromValues(['Emp Code', 'Amount', 'Txn Status', 'UTR No']));
    $writer->addRow(Row::fromValues([$this->c->employee_code, (float) $c->amount, 'Credited', 'UTR0004']));
    $writer->close();
    expect($this->payments->check($run, $this->payments->readResponse($xlsx, 'bank.xlsx'))['counts'])->toMatchArray(['apply' => 1])
        ->and(fn () => $this->payments->readResponse(rcFile("Name,Amount\nX,10\n"), 'x.csv'))->toThrow(RuntimeException::class, 'Columns not found');
});

it('re-issues a bank file of only the failed or returned payments, with the attempt raised', function () {
    $run = ($this->close)();
    [$a, $b] = [rcLine($run, $this->a), rcLine($run, $this->b)];
    $this->payments->record($run, [$a->id], 'failed', $this->preparer, reason: 'Invalid IFSC');
    $this->payments->record($run, [$b->id], 'paid', $this->preparer, '2026-09-20', 'UTR0002');

    $file = $this->payments->reissue($run, $this->preparer);
    expect($file['count'])->toBe(1)
        ->and($file['name'])->toBe('salary-2026-09-reissue.csv')
        ->and($file['csv'])->toContain($this->a->employee_code)->toContain('501000000001')
        ->and($file['csv'])->not->toContain($this->b->employee_code)->not->toContain($this->c->employee_code)
        ->and($a->refresh()->only(['status', 'attempt', 'failure_reason']))->toBe(['status' => 'pending', 'attempt' => 2, 'failure_reason' => null])
        ->and($a->history[0])->toMatchArray(['attempt' => 1, 'status' => 'failed', 'reason' => 'Invalid IFSC'])
        ->and(AuditEvent::query()->where('action', 'EXPORT')->where('entity_type', PayrollRun::class)->latest('id')->first()->metadata)->toMatchArray(['export' => 'bank_file', 'rows' => 1, 'reissue' => true])
        ->and(fn () => $this->payments->reissue($run, $this->preparer))->toThrow(RuntimeException::class, 'No failed or returned');

    // A payment put on hold stays out of the run's bank file.
    $this->payments->record($run, [rcLine($run, $this->c)->id], 'on_hold', $this->preparer, reason: 'Hold');
    expect(collect(app(BankFile::class)->rows($run))->pluck('employee_code')->all())->toBe([$this->a->employee_code, $this->b->employee_code]);
});

it('keeps the closer away from the payments when the organisation separates the duties', function () {
    $run = ($this->close)();
    $line = rcLine($run, $this->a);

    // Off (the default): the person who closed payroll records as before.
    expect($this->payments->record($run, [$line->id], 'paid', $this->approver, '2026-09-20')['done'])->toBe(1);

    app(SettingsRepository::class)->set(PayrollPayments::SEPARATE_DUTIES, true, 'Payments by someone else');
    $b = rcLine($run, $this->b);
    expect(fn () => $this->payments->record($run, [$b->id], 'paid', $this->approver, '2026-09-20'))->toThrow(RuntimeException::class, 'closed this payroll')
        ->and(fn () => $this->payments->reissue($run, $this->approver))->toThrow(RuntimeException::class, 'closed this payroll')
        ->and(fn () => $this->payments->applyResponse($run, [], $this->approver))->toThrow(RuntimeException::class, 'closed this payroll')
        ->and(fn () => $this->runs->markPaid($run, '2026-09-20', $this->approver))->toThrow(RuntimeException::class, 'closed this payroll')
        ->and($this->payments->record($run, [$b->id], 'paid', $this->preparer, '2026-09-20')['done'])->toBe(1);

    // Without payroll.payments nobody records.
    $viewer = tenantUser($this->tenant, ['payroll.view', 'payroll.finalize']);
    expect(fn () => $this->payments->record($run, [$b->id], 'returned', $viewer, reason: 'x'))->toThrow(RuntimeException::class, 'Only payroll');
});

it('keeps payments inside the tenant and the recorder\'s access scope', function () {
    $run = ($this->close)();
    $department = Department::factory()->create();
    EmployeePosition::query()->where('employee_id', $this->b->id)->update(['department_id' => $department->id]);
    $scoped = tenantUser($this->tenant, ['payroll.view', 'payroll.payments']);
    UserAccessScope::query()->create(['user_id' => $scoped->id, 'dimension' => 'department', 'scope_id' => $department->id]);
    [$a, $b] = [rcLine($run, $this->a), rcLine($run, $this->b)];
    $this->actingAs($scoped);

    expect(PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->pluck('id')->all())->toBe([$b->id])
        ->and($this->payments->record($run, [$a->id, $b->id], 'paid', $scoped, '2026-09-20')['done'])->toBe(1)
        ->and($this->payments->check($run, $this->payments->readResponse(rcFile("Employee code,Amount,Status\n{$this->a->employee_code},{$a->amount},Success\n"), 'r.csv'))['counts'])->toMatchArray(['unknown' => 1]);
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $run, 'pageClass' => ViewPayrollRun::class])
        ->assertCanSeeTableRecords([$b])->assertCountTableRecords(1);
    $this->actingAs($this->preparer);
    expect($a->refresh()->status)->toBe('pending')->and($b->refresh()->status)->toBe('paid');

    // Another organisation sees none of them.
    $other = provisionTenant('Other');
    actAsTenant($other);
    expect(PayrollPaymentLine::query()->count())->toBe(0);
});

it('follows salary holds, and keeps a month whose salaries went to the bank from being reopened', function () {
    $run = ($this->close)();
    $hold = app(SalaryHolds::class)->hold($this->b, '2026-09', 'Documents pending', $this->preparer);
    expect(rcLine($run, $this->b)->status)->toBe('on_hold');
    app(SalaryHolds::class)->release($hold, 'Documents received', null, $this->preparer);
    expect(rcLine($run, $this->b)->status)->toBe('pending');

    // Nothing went to the bank yet: reopening withdraws the lines; closing again makes new ones.
    expect(app(PayrollMonthReopen::class)->blocker($run->refresh()))->toBeNull();
    $reopened = app(PayrollMonthReopen::class)->reopen($run, 'Missed an allowance', $this->preparer);
    expect(PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'PAYROLL_REOPENED')->sole()->metadata['payment_lines_withdrawn'])->toBe(3);
    $run = $this->runs->finalize($this->runs->approve($this->runs->validate($this->runs->calculate($reopened, $this->preparer)), $this->approver, 'ok'), $this->approver);
    expect(PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->count())->toBe(3);

    $this->payments->record($run, [rcLine($run, $this->a)->id], 'failed', $this->preparer, reason: 'Account closed');
    expect(app(PayrollMonthReopen::class)->blocker($run->refresh()))->toContain('recorded with the bank')
        ->and(fn () => app(SalaryHolds::class)->hold($this->c, '2026-09', 'x', $this->preparer))->not->toThrow(RuntimeException::class);
    $this->payments->record($run, [rcLine($run, $this->b)->id], 'paid', $this->preparer, '2026-09-20');
    expect(fn () => app(SalaryHolds::class)->hold($this->b, '2026-09', 'Late', $this->preparer))->toThrow(RuntimeException::class, 'already been paid');
});

it('shows the payments on the run page and the employee\'s own payment on My payslips', function () {
    $run = ($this->close)();
    app(PayslipPublishing::class)->publish($run, $this->approver);
    $a = rcLine($run, $this->a);

    $this->actingAs($this->preparer);
    Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $run, 'pageClass' => ViewPayrollRun::class])
        ->assertCanSeeTableRecords(PayrollPaymentLine::query()->where('payroll_run_id', $run->id)->get())->assertSee('0 of 3 paid')
        ->callTableAction('pay', $a, data: ['paid_on' => '2026-09-21', 'bank_reference' => 'UTR777'])->assertHasNoTableActionErrors();
    expect($a->refresh()->only(['status', 'bank_reference']))->toBe(['status' => 'paid', 'bank_reference' => 'UTR777']);
    Livewire::test(ViewPayrollRun::class, ['record' => $run->id])->assertSee('1 of 3 paid');

    $this->actingAs($this->a->user);
    Livewire::test(MyPayslips::class)->assertOk()->assertSee('Paid 21 Sep 2026');
    expect(Payslip::query()->withoutGlobalScopes()->where('employee_id', $this->a->id)->count())->toBe(1);
});

it('uploads a bank response on the Payments tab, shows the check, and records only on Record', function () {
    Storage::fake(StagedUpload::disk());
    $run = ($this->close)();
    [$a, $b] = [rcLine($run, $this->a), rcLine($run, $this->b)];
    $csv = "Employee Code,Amount,Status,UTR,Value Date\n"
        ."{$this->a->employee_code},{$a->amount},Success,UTR0101,20/09/2026\n"
        ."{$this->b->employee_code},".((float) $b->amount + 5).",Success,UTR0102,20/09/2026\n";

    $this->actingAs($this->preparer);
    $screen = Livewire::test(PaymentsRelationManager::class, ['ownerRecord' => $run, 'pageClass' => ViewPayrollRun::class])
        ->callTableAction('uploadResponse', data: ['file' => UploadedFile::fake()->createWithContent('response.csv', $csv)])
        ->assertActionMounted('applyResponse')
        // The check, in the modal: one row to record, one whose amount differs; nothing recorded yet.
        ->assertMountedActionModalSee(['response.csv', 'Will be recorded: 1', 'Amount differs: 1', 'UTR0101']);
    // Checked, not recorded: the staged file is gone and nothing changed yet.
    expect(Storage::disk(StagedUpload::disk())->allFiles(StagedUpload::DIRECTORY))->toBe([])
        ->and($a->refresh()->status)->toBe('pending');

    $screen->callMountedAction()->assertNotified('Recorded: 1');
    expect($a->refresh()->only(['status', 'bank_reference']))->toBe(['status' => 'paid', 'bank_reference' => 'UTR0101'])
        ->and($b->refresh()->status)->toBe('pending');
});
