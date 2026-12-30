<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\CompensationCycle;
use App\Domain\Compensation\Models\EmployeeSalaryAssignment;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\CompensationBudgets;
use App\Domain\Compensation\Services\CompensationChanges;
use App\Domain\Compensation\Services\CompensationCycles;
use App\Domain\Employment\Models\EmployeeBankAccount;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\SalaryArrears;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Feature/Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Feature/Performance/PerformanceTestHelpers.php';
require_once __DIR__.'/../Feature/Payroll/PayrollTestHelpers.php';
require_once __DIR__.'/ConcurrencyHelpers.php';

/*
 | Phase 11 §34: real concurrency on MySQL for compensation. Same harness and opt-in as the Phase 8–10
 | suites (HUMIQ_MYSQL_CONCURRENCY_DB, name containing "concurrency"); SQLite runs skip these and
 | claim nothing about MySQL locking.
 */

beforeEach(function () {
    $database = (string) env('HUMIQ_MYSQL_CONCURRENCY_DB', '');
    if ($database === '' || ! str_contains($database, 'concurrency') || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Set HUMIQ_MYSQL_CONCURRENCY_DB to a disposable MySQL database (name containing "concurrency") and enable pcntl.');
    }
    config(['database.connections.concurrency' => array_merge(config('database.connections.mysql'), ['database' => $database]), 'database.default' => 'concurrency', 'queue.default' => 'sync']);
    DB::purge('concurrency');
    if (! ($GLOBALS['humiq_concurrency_migrated'] ?? false)) {
        Artisan::call('migrate:fresh', ['--database' => 'concurrency', '--force' => true]);
        $GLOBALS['humiq_concurrency_migrated'] = true;
    }
    $this->travelTo('2026-09-21 09:00:00');
    if (! ($GLOBALS['humiq_concurrency_rules'] ?? false)) {
        syncComplianceRules();
        $GLOBALS['humiq_concurrency_rules'] = true;
    }
    $this->tenant = provisionTenant('Race '.uniqid());
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);
    $this->company = payrollCompany();
    $this->changes = app(CompensationChanges::class);
    $this->actors = compensationActors();
    $this->structure = SalaryStructure::query()->where('code', 'STANDARD')->firstOrFail();
    $this->employee = salariedEmployee(600000, ['task.view'], '2026-04-01');
    // A change taken to "approved" by the standard actors (proposer, reviewer, approver).
    $this->approved = function (string $from, float $ctc, string $type = 'annual_increment'): CompensationChange {
        $c = $this->changes->propose($this->employee, ['change_type' => $type, 'effective_from' => $from, 'salary_structure_id' => $this->structure->id, 'ctc_annual' => $ctc, 'reason' => 'Race'], $this->actors['proposer']);
        $this->changes->submit($c, $this->actors['proposer']);
        $this->changes->review($c, $this->actors['reviewer']);

        return $this->changes->approve($c, $this->actors['approver']);
    };
    $this->fresh = fn (int $id) => CompensationChange::query()->withoutGlobalScope(AccessScope::class)->findOrFail($id);
    $this->activeRows = fn () => EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $this->employee->id)->where('status', 'active')->orderBy('effective_from')->get();
});

/** Compensation writes slowed down so a missing lock would let both writers through. */
function compensationSlowEvents(): array
{
    return ['eloquent.updating: '.CompensationChange::class, 'eloquent.creating: '.EmployeeSalaryAssignment::class, 'eloquent.updating: '.EmployeeSalaryAssignment::class, 'eloquent.updating: '.PayrollRun::class, 'eloquent.updating: '.CompensationCycle::class];
}

/** Active rows never overlap and leave no gap between consecutive rows. */
function assertContiguous($rows): void
{
    foreach ($rows->values() as $i => $row) {
        $next = $rows->values()[$i + 1] ?? null;
        if ($next) {
            expect($row->effective_to?->toDateString())->toBe($next->effective_from->copy()->subDay()->toDateString());
        } else {
            expect($row->effective_to)->toBeNull();
        }
    }
}

it('1. lets exactly one of two approvers approve the same compensation change', function () {
    $c = $this->changes->propose($this->employee, ['change_type' => 'annual_increment', 'effective_from' => '2026-10-01', 'salary_structure_id' => $this->structure->id, 'ctc_annual' => 660000, 'reason' => 'Race'], $this->actors['proposer']);
    $this->changes->submit($c, $this->actors['proposer']);
    $this->changes->review($c, $this->actors['reviewer']);
    [$a1, $a2] = [tenantUser($this->tenant, ['compensation.approve']), tenantUser($this->tenant, ['compensation.approve'])];

    $results = race([fn () => $this->changes->approve(($this->fresh)($c->id), $a1), fn () => $this->changes->approve(($this->fresh)($c->id), $a2)], slow: compensationSlowEvents());

    $winner = ($this->fresh)($c->id);
    expect(collect($results)->filter(fn ($r) => $r === 'ok'))->toHaveCount(1)
        ->and(collect($results)->first(fn ($r) => $r !== 'ok'))->toContain('that step is not available')
        ->and($winner->status)->toBe('approved')->and($winner->lock_version)->toBe(3)
        ->and(AuditEvent::query()->where('entity_type', CompensationChange::class)->where('entity_id', (string) $c->id)->where('action', 'APPROVED')->count())->toBe(1);
});

it('2. never lets two executions create overlapping compensation for one employee', function () {
    $july = ($this->approved)('2026-07-01', 650000);
    $august = ($this->approved)('2026-08-01', 700000, 'market_adjustment');
    [$e1, $e2] = [tenantUser($this->tenant, ['compensation.execute']), tenantUser($this->tenant, ['compensation.execute'])];

    $results = race([fn () => $this->changes->schedule(($this->fresh)($july->id), $e1), fn () => $this->changes->schedule(($this->fresh)($august->id), $e2)], slow: compensationSlowEvents());

    $rows = ($this->activeRows)();
    expect(collect($results)->filter(fn ($r) => $r === 'ok')->count())->toBeGreaterThanOrEqual(1);
    foreach ($results as $r) {
        expect($r === 'ok' || str_contains($r, 'has changed since this change was approved'))->toBeTrue();
    }
    assertContiguous($rows);
    expect($rows->count())->toBe(1 + collect($results)->filter(fn ($r) => $r === 'ok')->count());
});

it('3. lets only one of two approvals spend the last of a compensation budget', function () {
    $planner = tenantUser($this->tenant, ['compensation.budget']);
    $budgets = app(CompensationBudgets::class);
    $budget = $budgets->approve($budgets->create(['code' => 'B-'.uniqid(), 'name' => 'Race budget', 'company_id' => $this->company->id, 'period_start' => '2026-04-01', 'period_end' => '2027-03-31', 'currency' => 'INR', 'amount' => 100000], $planner), tenantUser($this->tenant, ['compensation.budget', 'compensation.approve']));
    $other = salariedEmployee(500000, ['task.view'], '2026-04-01');
    $pending = [];
    foreach ([[$this->employee, 660000], [$other, 560000]] as [$employee, $ctc]) {   // +60,000 each: only one fits
        $c = $this->changes->propose($employee, ['change_type' => 'annual_increment', 'effective_from' => '2026-10-01', 'salary_structure_id' => $this->structure->id, 'ctc_annual' => $ctc, 'reason' => 'Race', 'compensation_budget_id' => $budget->id], $this->actors['proposer']);
        $this->changes->submit($c, $this->actors['proposer']);
        $pending[] = $this->changes->review($c, $this->actors['reviewer']);
    }
    [$a1, $a2] = [tenantUser($this->tenant, ['compensation.approve']), tenantUser($this->tenant, ['compensation.approve'])];

    $results = race([fn () => $this->changes->approve(($this->fresh)($pending[0]->id), $a1), fn () => $this->changes->approve(($this->fresh)($pending[1]->id), $a2)], slow: compensationSlowEvents());

    expect(collect($results)->filter(fn ($r) => $r === 'ok'))->toHaveCount(1)
        ->and(collect($results)->first(fn ($r) => $r !== 'ok'))->toContain('would exceed budget')
        ->and($budgets->measures($budget->refresh())['approved'])->toBe(60000.0);
});

it('4. executes a bulk cycle exactly once when two executors run it at the same time', function () {
    collect(range(1, 2))->each(fn () => salariedEmployee(500000, ['task.view'], '2026-04-01'));
    $cycles = app(CompensationCycles::class);
    $preparer = tenantUser($this->tenant, ['compensation.cycles', 'compensation.propose']);
    $cycle = $cycles->create(['code' => 'C-'.uniqid(), 'name' => 'Race cycle', 'cycle_type' => 'annual_increment', 'company_id' => $this->company->id, 'effective_from' => '2026-10-01', 'default_increase_percent' => 4], $preparer);
    $cycles->populate($cycle, $preparer);
    $cycles->submit($cycle->refresh(), $preparer);
    $cycles->review($cycle->refresh(), tenantUser($this->tenant, ['compensation.review']));
    $cycles->approve($cycle->refresh(), tenantUser($this->tenant, ['compensation.approve']));
    [$e1, $e2] = [tenantUser($this->tenant, ['compensation.execute']), tenantUser($this->tenant, ['compensation.execute'])];
    $fresh = fn () => CompensationCycle::query()->withoutGlobalScope(AccessScope::class)->findOrFail($cycle->id);

    $results = race([fn () => $cycles->execute($fresh(), $e1), fn () => $cycles->execute($fresh(), $e2)], slow: compensationSlowEvents());

    $cycle = $fresh();
    expect($results)->toBe(['ok', 'ok'])   // the second run is an idempotent no-op
        ->and($cycle->status)->toBe('executed')
        ->and(AuditEvent::query()->where('action', 'BULK_OPERATION')->where('operation_id', $cycle->operation_id)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'SCHEDULED')->where('entity_type', CompensationChange::class)->where('operation_id', $cycle->operation_id)->count())->toBe(3)
        ->and(EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->whereIn('compensation_change_id', CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('compensation_cycle_id', $cycle->id)->select('id'))->count())->toBe(3);
});

it('5. resolves a cancellation racing the effective-date processor to exactly one outcome', function () {
    $c = ($this->approved)('2026-09-22', 660000);
    $c = $this->changes->schedule($c, $this->actors['executor']);
    $this->travelTo('2026-09-22 00:30:00');   // the change is due; the processor and an approver act at once
    $canceller = tenantUser($this->tenant, ['compensation.approve']);

    $results = race([fn () => $this->changes->cancel(($this->fresh)($c->id), $canceller, 'Withdrawn'), fn () => $this->changes->effectDue('2026-09-22')], slow: compensationSlowEvents());

    $final = ($this->fresh)($c->id);
    $row = EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->findOrFail($c->employee_salary_assignment_id);
    $decisions = AuditEvent::query()->where('entity_type', CompensationChange::class)->where('entity_id', (string) $c->id)->whereIn('action', ['EFFECTED', 'CANCELLED'])->count();
    expect($final->status)->toBeIn(['effective', 'cancelled'])
        ->and($row->status)->toBe($final->status === 'effective' ? 'active' : 'cancelled')
        ->and($decisions)->toBe(1);
    if ($final->status === 'effective') {
        expect(collect($results)->first(fn ($r) => $r !== 'ok'))->toContain('that step is not available');
    }
    assertContiguous(($this->activeRows)());
});

/** September approved for payroll, a pay change dated inside it approved, and both set off at once. */
function raceFinalizeAgainstBackDatedChange(): array
{
    $test = test();
    EmployeeBankAccount::create(['employee_id' => $test->employee->id, 'account_holder_name' => 'X', 'bank_name' => 'HDFC', 'account_number' => '1234567890', 'ifsc' => 'HDFC0000001', 'is_primary' => true]);
    $payrollApprover = tenantUser($test->tenant, ['payroll.*', 'employee.*']);
    $runs = app(PayrollRuns::class);
    $run = $runs->approve($runs->validate($runs->calculate($runs->open($test->company, 2026, 9))), $payrollApprover);
    $calculated = (float) $run->total('gross');
    $change = ($test->approved)('2026-09-16', 660000, 'market_adjustment');

    $results = race([
        fn () => $test->changes->schedule(($test->fresh)($change->id), $test->actors['executor'], true),
        fn () => app(PayrollRuns::class)->finalize(PayrollRun::query()->findOrFail($run->id), $payrollApprover),
    ], slow: compensationSlowEvents());

    return [
        'results' => $results,
        'run' => PayrollRun::query()->findOrFail($run->id),
        'calculated' => $calculated,
        'written' => EmployeeSalaryAssignment::query()->withoutGlobalScope(AccessScope::class)->where('compensation_change_id', $change->id)->exists(),
        'arrears' => PayrollAdjustment::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $test->employee->id)->where('source_type', SalaryArrears::SOURCE)->count(),
    ];
}

it('6. never finalizes payroll on compensation that a concurrent execution changes inside the period (arrears switched off)', function () {
    app(SettingsRepository::class)->set('payroll.arrears.back_dated', false, 'Race: a closed month takes no back-dated change');
    $o = raceFinalizeAgainstBackDatedChange();

    expect(collect($o['results'])->filter(fn ($r) => $r === 'ok'))->toHaveCount(1)
        // The invariant: a finalized period never contains compensation written after its calculation.
        ->and($o['run']->status === 'finalized' && $o['written'])->toBeFalse()
        ->and($o['arrears'])->toBe(0);
    $failure = collect($o['results'])->first(fn ($r) => $r !== 'ok');
    expect($failure)->toMatch('/Compensation changed for 1 employee\(s\)|closed payroll period/');
});

it('6b. leaves the closed month as it was calculated when a back-dated change lands with it, and pays the difference as arrears', function () {
    // Arrears of back-dated changes are on (the default since 28 Nov 2026): the change is accepted either way. If it
    // commits first, payroll refuses to finalize on the old salary; if payroll commits first, the closed month keeps its
    // amounts and the difference waits as arrears.
    $o = raceFinalizeAgainstBackDatedChange();

    expect($o['results'][0])->toBe('ok')->and($o['written'])->toBeTrue(); // the result first: a failure shows its message
    if ($o['results'][1] === 'ok') {
        expect($o['run']->status)->toBe('finalized')
            ->and((float) $o['run']->total('gross'))->toBe($o['calculated'])
            ->and($o['arrears'])->toBeGreaterThan(0);
    } else {
        expect($o['results'][1])->toContain('Compensation changed for 1 employee(s)')
            ->and($o['run']->status)->toBe('approved')->and($o['arrears'])->toBe(0);
    }
});

it('keeps every race tenant\'s audit chain intact', function () {
    ($this->approved)('2026-10-01', 660000);
    expect(Artisan::call('humiq:audit:verify'))->toBe(0);
});
