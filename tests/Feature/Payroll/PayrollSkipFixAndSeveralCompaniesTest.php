<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Employment\Models\EmployeeBankAccount;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Loans\Models\Loan;
use App\Domain\Organisation\Models\Company;
use App\Domain\Payroll\Models\PayrollPrerunCheck;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\Payslip;
use App\Domain\Payroll\Services\PayrollRunBatch;
use App\Domain\Payroll\Services\PayrollRunChecklist;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Platform\Services\SettingsRepository;
use App\Filament\Pages\RunPayroll;
use App\Filament\Support\PayrollCheckFixes;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/*
| Owner, 2026-12-27: whoever runs payroll fixes a pre-payroll check from the check itself or skips it (blocked ones and
| attendance too) and the run really goes ahead; and several companies run at one go, one's refusal never stopping the rest.
*/

beforeEach(function () {
    $this->travelTo('2026-10-03 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $permissions = ['payroll.*', 'employee.*', 'attendance.*', 'compensation.*', 'leave.*', 'bulk.*'];
    $this->preparer = tenantUser($this->tenant, $permissions);
    $this->approver = tenantUser($this->tenant, $permissions);
    $this->actingAs($this->preparer);
    $this->company = payrollCompany();
    $this->paid = salariedEmployee(600000);
    $this->unpaid = function () {
        $employee = employeeWithUser();
        forceLifecycle($employee, LifecycleState::Active, ['joining_date' => '2025-01-01']);

        return $employee->refresh();
    };
    $this->checklist = app(PayrollRunChecklist::class);
    $this->item = fn (string $key) => collect($this->checklist->items($this->company->id, 2026, 9))->firstWhere('key', $key);
    $this->page = fn (array $with = []) => Livewire::test(RunPayroll::class, $with + ['company' => (string) $this->company->id, 'month' => '2026-09'])->call('load');
});

it('skips attendance and every open check with a reason, and pays the month without the people it cannot pay', function () {
    $left = ($this->unpaid)();
    expect($this->checklist->blockers($this->company->id, 2026, 9))->not->toBeEmpty()
        ->and(fn () => $this->checklist->skip($this->company->id, 2026, 9, null, $this->preparer))->toThrow(RuntimeException::class, 'Say why');

    $this->checklist->skip($this->company->id, 2026, 9, null, $this->preparer, 'Salary being negotiated');

    $structure = ($this->item)('structure_missing');
    expect($this->checklist->blockers($this->company->id, 2026, 9))->toBe([])
        ->and($structure['status'])->toBe(PayrollRunChecklist::BLOCKED)->and($structure['skipped'])->toBeTrue()->and($structure['note'])->toBe('Salary being negotiated')
        ->and($this->checklist->attendance($this->company->id, 2026, 9)['skipped'])->toBeTrue()
        ->and(PayrollRunChecklist::summary([$structure])['blocked'])->toBe(0)
        ->and(AuditEvent::query()->where('entity_type', PayrollPrerunCheck::class)->where('metadata->skipped', true)->count())->toBeGreaterThan(1);

    $runs = app(PayrollRuns::class);
    $run = $runs->validate($runs->calculate($runs->open($this->company, 2026, 9, $this->preparer), $this->preparer));
    expect($run->status)->toBe('validated')
        ->and($run->entries()->pluck('employee_id')->all())->toBe([$this->paid->id])
        ->and(array_column($run->left_out, 'code'))->toBe([$left->employee_code])
        ->and((int) $run->total('employees'))->toBe(1)->and($run->reconciliation['balanced'])->toBeTrue();

    // The approver sees it, and the month closes with one payslip.
    $this->actingAs($this->approver);
    ($this->page)()->set('step', 'approve')->assertSee('Salary being negotiated')->assertSee('1 left out, not paid this month')->callAction('approve')->assertNotified('Run approved');
    $runs->finalize($run->refresh(), $this->approver);
    expect(Payslip::query()->count())->toBe(1);
});

it('lapses a skip when somebody new appears, not when somebody is fixed, and takes it back', function () {
    $a = ($this->unpaid)();
    ($this->unpaid)();
    $this->checklist->skip($this->company->id, 2026, 9, ['structure_missing'], $this->preparer, 'Later');
    compensate($a, 500000, '2025-01-01', ['CONV' => 1600], 'hire', 'test');
    expect(($this->item)('structure_missing')['skipped'])->toBeTrue()->and(($this->item)('structure_missing')['count'])->toBe(1);

    ($this->unpaid)();
    expect(($this->item)('structure_missing')['skipped'])->toBeFalse()->and(($this->item)('structure_missing')['lapsed'])->toBeTrue();

    $this->checklist->skip($this->company->id, 2026, 9, ['structure_missing'], $this->preparer, 'Later');
    $this->checklist->undo($this->company->id, 2026, 9, 'structure_missing', $this->preparer);
    expect(PayrollRunChecklist::isOpen(($this->item)('structure_missing')))->toBeTrue();
});

it('keeps a tick on the rest when one person on the list is fixed', function () {
    salariedEmployee(500000);
    $this->checklist->tick($this->company->id, 2026, 9, 'bank', $this->preparer);
    EmployeeBankAccount::query()->create(['employee_id' => $this->paid->id, 'account_holder_name' => 'A', 'bank_name' => 'B', 'account_number' => '123456789', 'is_primary' => true]);

    expect(($this->item)('bank')['count'])->toBe(1)->and(($this->item)('bank')['ticked'])->toBeTrue();
});

it('refuses a skip without the right to run payroll, or where the organisation switched skipping off', function () {
    $viewer = tenantUser($this->tenant, ['payroll.view', 'payroll.approve']);
    expect(fn () => $this->checklist->skip($this->company->id, 2026, 9, null, $viewer, 'x'))->toThrow(RuntimeException::class, 'Only people who run payroll');

    app(SettingsRepository::class)->set('payroll.run.allow_skip', false);
    expect(fn () => $this->checklist->skip($this->company->id, 2026, 9, null, $this->preparer, 'x'))->toThrow(RuntimeException::class, 'does not allow');
    ($this->unpaid)();
    ($this->page)()->set('step', 'checks')->assertSee('Salary structure missing')->assertDontSeeHtml('data-skip');
});

it('leaves out people a calculation could not pay, and pays them once they are fixed', function () {
    $stuck = ($this->unpaid)();
    $runs = app(PayrollRuns::class);
    $run = $runs->calculate($runs->open($this->company, 2026, 9, $this->preparer), $this->preparer);
    expect(fn () => $runs->validate($run))->toThrow(RuntimeException::class, 'blocking exceptions');

    ($this->page)()->set('step', 'approve')->assertSee('Payroll cannot pay these people')->callAction('leaveOut', data: ['reason' => 'Papers missing'])->assertNotified();
    expect($run->refresh()->left_out[0])->toMatchArray(['employee_id' => $stuck->id, 'chosen' => true, 'reason' => 'Papers missing'])->and($run->entries()->count())->toBe(1);

    compensate($stuck, 500000, '2025-01-01', ['CONV' => 1600], 'hire', 'test');
    expect($runs->calculate($run, $this->preparer)->left_out)->toBeNull()->and($run->entries()->count())->toBe(2);
});

it('does not leave people out for a statutory rule nobody verified, nor leave a month with nobody to pay', function () {
    $stuck = ($this->unpaid)();
    $runs = app(PayrollRuns::class);
    $run = $runs->calculate($runs->open($this->company, 2026, 9, $this->preparer), $this->preparer);
    $rule = ['type' => 'unverified_statutory_rule', 'message' => 'Provident fund v4 is review, not verified.', 'blocking' => true];

    $run->entries()->get()->each(fn ($e) => $e->update(['status' => 'exception', 'exceptions' => [$rule]]));
    expect(PayrollRuns::canBeLeftOut($run))->toBeEmpty()
        ->and(fn () => $runs->leaveOut($run, 'Go on', $this->preparer))->toThrow(RuntimeException::class, 'does not help: Provident fund v4')
        ->and(fn () => $runs->validate($run))->toThrow(RuntimeException::class, 'blocking exceptions. Provident fund v4 is review');

    $run->entries()->get()->each(fn ($e) => $e->update(['exceptions' => [['type' => 'negative_net', 'message' => 'Net pay is below zero.', 'blocking' => true]]]));
    expect(fn () => $runs->leaveOut($run, 'Go on', $this->preparer))->toThrow(RuntimeException::class, 'Nobody would be left to pay')
        ->and($run->refresh()->left_out)->toBeNull()->and($run->entries()->count())->toBe(2)->and($stuck->exists)->toBeTrue();
});

it('fixes a missing salary and a missing bank account from the check', function () {
    $employee = ($this->unpaid)();
    $page = ($this->page)()->set('step', 'checks')->assertSeeHtml('data-fix="fixSalary"')->assertSeeHtml('data-fix="addBank"');

    $page->mountAction('fixSalary', ['employee' => $employee->id])->assertActionMounted('fixSalary')
        ->assertActionDataSet(['effective_from' => '2026-09-01']);
    $structure = SalaryStructure::query()->where('status', 'active')->value('id');
    $page->setActionData(['salary_structure_id' => $structure, 'ctc_mode' => 'amount', 'basis' => 'ctc', 'ctc_annual' => 480000, 'reason' => 'First salary'])->callMountedAction()->assertHasNoActionErrors();
    expect(CompensationChange::query()->where('employee_id', $employee->id)->sole()->effective_from->toDateString())->toBe('2026-09-01')
        ->and(($this->item)('structure_missing')['rows'][0]['detail'])->toContain('Salary proposed');

    $page->callAction([['name' => 'addBank', 'arguments' => ['employee' => $employee->id]]], ['account_holder_name' => 'Asha', 'bank_name' => 'HDFC', 'ifsc' => 'HDFC0001234', 'account_number' => '50100012345678', 'is_primary' => true])->assertNotified('Bank account added');
    expect($employee->bankAccounts()->where('is_primary', true)->count())->toBe(1);
});

it('assigns a salary to everyone on the list at once', function () {
    $people = collect([($this->unpaid)(), ($this->unpaid)()]);
    $structure = SalaryStructure::query()->where('status', 'active')->value('id');
    ($this->page)()->set('step', 'checks')->assertSeeHtml('data-fix="assignSalaryMany"')
        ->callAction('assignSalaryMany', ['salary_structure_id' => $structure, 'ctc_annual' => 480000, 'reason' => 'First salaries'])->assertHasNoActionErrors();

    expect(CompensationChange::query()->whereIn('employee_id', $people->pluck('id'))->where('change_type', 'hire')->whereDate('effective_from', '2026-09-01')->count())->toBe(2);
});

it('decides a waiting request from the check', function () {
    $loan = Loan::create(['employee_id' => $this->paid->id, 'number' => 'LN-1', 'loan_type' => 'personal', 'principal' => 20000, 'installments' => 10, 'emi' => 2000, 'first_due_month' => '2026-10', 'reason' => 'x', 'status' => 'pending']);
    ($this->page)()->set('step', 'checks')->assertSeeHtml('data-fix="approveWaiting"')
        ->callAction([['name' => 'rejectWaiting', 'arguments' => ['item' => 'loan:'.$loan->id]]], ['note' => 'Not now'])->assertNotified('Rejected');
    expect($loan->refresh()->status)->toBe('rejected');
});

it('offers something that opens for every row of every check', function () {
    ($this->unpaid)();
    $items = $this->checklist->items($this->company->id, 2026, 9);
    $fixes = new PayrollCheckFixes($items);
    foreach ($items as $item) {
        foreach ($item['rows'] as $row) {
            foreach ($fixes->for($item['key'], $row) as $fix) {
                if (isset($fix['url'])) {
                    $this->get($fix['url'])->assertSuccessful();
                }
            }
        }
    }
    expect(collect($items)->where('count', '>', 0)->reject(fn ($i) => $i['key'] === 'statutory')->every(fn ($i) => $fixes->for($i['key'], $i['rows'][0]) !== []))->toBeTrue();
});

it('runs, approves, closes and publishes several companies at one go, and one that stops does not stop the rest', function () {
    $second = Company::factory()->create(['name' => 'Second Co']);
    CompanyStatutoryProfile::query()->updateOrCreate(['company_id' => $second->id], ['pt_state' => 'KA'] + CompanyStatutoryProfile::defaults());
    $empty = Company::factory()->create(['name' => 'Zero Co']);
    $other = salariedEmployee(480000);
    EmployeePosition::query()->where('employee_id', $other->id)->update(['company_id' => $second->id]);
    $drain = function ($page) {
        for ($i = 0; $i < 20 && $page->get('queue') !== []; $i++) {
            $page->call('pump');
        }

        return $page;
    };

    $page = $drain(($this->page)(['scope' => 'many']));
    expect($page->get('board'))->toHaveCount(Company::query()->count())->and($page->get("board.{$empty->id}.people"))->toBe(0);
    $page->call('pickAll');
    expect($page->get('picked'))->toEqualCanonicalizing([(string) $this->company->id, (string) $second->id]);

    // The second company is made ready; the first still has checks open, and nothing is skipped.
    $this->checklist->skip($second->id, 2026, 9, null, $this->preparer, 'Fine');
    $page = $drain($page->call('loadBoard'))->set('picked', [(string) $this->company->id, (string) $second->id])->callAction('runMany');
    $drain($page)->assertNotified('Run payroll: 1 done, 1 stopped');
    expect(PayrollRun::query()->pluck('status', 'company_id')->all())->toBe([$second->id => 'validated'])
        ->and($page->get("board.{$this->company->id}.result.ok"))->toBeFalse();

    $drain($page->callAction('runMany', ['skip' => true, 'reason' => 'Go ahead']))->assertNotified('Run payroll: 1 done');
    expect(PayrollRun::query()->where('status', 'validated')->count())->toBe(2);

    // Nobody approves their own runs, however many.
    $drain($page->callAction('approveMany'))->assertNotified('Approve: 0 done, 2 stopped');

    $this->actingAs($this->approver);
    $page = $drain(($this->page)(['scope' => 'many']))->call('pickAll');
    $drain($page->callAction('approveMany'))->assertNotified('Approve: 2 done');
    $drain($page->callAction('closeMany'))->assertNotified('Close payroll: 2 done');
    $drain($page->callAction('publishMany'))->assertNotified('Publish payslips: 2 done');
    expect(PayrollRun::query()->whereNotNull('payslips_published_at')->count())->toBe(2)->and(Payslip::query()->published()->count())->toBe(2);

    $page->call('openCompany', $second->id);
    expect($page->get('scope'))->toBe('one')->and($page->get('company'))->toBe((string) $second->id);
});

it('checks each stage\'s own permission for every company', function () {
    $runner = tenantUser($this->tenant, ['payroll.view', 'payroll.calculate', 'employee.*']);
    app(PayrollRuns::class)->open($this->company, 2026, 9, $this->preparer);
    expect(fn () => app(PayrollRunBatch::class)->advance('approve', $this->company->id, 2026, 9, $runner))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => app(PayrollRunBatch::class)->advance('approve', $this->company->id, 2026, 9, $this->approver))->toThrow(RuntimeException::class, 'The month is draft');
});
