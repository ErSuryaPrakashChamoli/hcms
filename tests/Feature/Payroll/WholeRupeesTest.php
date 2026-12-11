<?php

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\StructureFormulas;
use App\Domain\Payroll\Support\WholeRupees;
use App\Domain\Platform\Services\SettingsRepository;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/PayrollTestHelpers.php';

/*
| Owner, 2026-12-11: every salary component is a whole rupee — 0 or more, never a fraction, never negative — on the
| breakup and on the payslip. The balancing component takes up the rounding, so the breakup still adds up to the CTC.
*/

beforeEach(function () {
    $this->travelTo('2026-12-10 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $this->company = payrollCompany(['pt_state' => 'UP', 'gratuity_in_ctc' => true]);
    $this->formulas = app(StructureFormulas::class);
    $line = fn (string $code, int $sort, ?string $override = null) => ['component' => SalaryComponent::query()->where('code', $code)->firstOrFail(), 'formula_override' => $override, 'sort_order' => $sort];
    // The owner's live structure: basic half of CTC but at least 25,000, HRA capped on gross pay, special allowance the rest.
    $this->lines = [$line('BASIC', 10, 'max(ctc_monthly * 0.5, 25000)'), $line('HRA', 20, 'min(0.5 * basic, gross_monthly - basic)'),
        $line('SPECIAL', 90, 'max(0, ctc_monthly - basic - hra - pf_employer)')];
    $this->preview = fn (float $ctc, bool $pf = false, ?array $lines = null) => $this->formulas->preview($lines ?? $this->lines, [], [
        'ctc_annual' => $ctc, 'days' => 30, 'on' => '2026-12-31', 'pf_applies' => $pf, 'esi_applies' => false, 'gratuity_in_ctc' => true]);
    $this->whole = fn (iterable $amounts) => collect($amounts)->every(fn ($amount) => $amount === null || ((float) $amount >= 0 && fmod((float) $amount, 1.0) === 0.0));
});

it('is on unless the organisation turns it off', function () {
    expect(WholeRupees::on())->toBeTrue()
        ->and(WholeRupees::component(8617.08))->toBe(8617.0)->and(WholeRupees::component(1201.5))->toBe(1202.0)
        ->and(WholeRupees::component(-250.4))->toBe(0.0)->and(WholeRupees::line(-3.0))->toBe(0.0);
});

it('gives every component of a breakup in whole rupees and still adds up to the CTC', function () {
    // Vishant: 34,819 a month = basic 25,000 + HRA 8,617 + gratuity 1,202 (no PF).
    $preview = ($this->preview)(417828);
    $t = $preview['totals'];
    expect(collect($preview['rows'])->pluck('monthly', 'code')->all())->toBe(['BASIC' => 25000.0, 'HRA' => 8617.0, 'SPECIAL' => 0.0])
        ->and($t['gratuity'])->toBe(1202.0)->and($t['gross'])->toBe(33617.0)->and($t['gross_monthly'])->toBe(33617.0)
        ->and($t['breakup'])->toBe(34819.0)->and($t['difference'])->toBe(0.0);

    // With PF, and a CTC whose month has paise (5,00,001 a year = 41,666.75 a month): the special allowance takes the
    // rounding, so the breakup is within a rupee of the CTC and no warning is raised.
    foreach ([[600000, true], [500001, true], [1234567, false]] as [$ctc, $pf]) {
        $preview = ($this->preview)($ctc, $pf);
        $t = $preview['totals'];
        expect(($this->whole)(collect($preview['rows'])->pluck('monthly')))->toBeTrue()
            ->and(($this->whole)(collect($preview['rows'])->pluck('annual')))->toBeTrue()
            ->and(($this->whole)([$t['gratuity'], $t['pf_employer'], $t['gross']]))->toBeTrue()
            ->and(abs($t['difference']))->toBeLessThan(1.0)
            ->and(implode(' ', $preview['warnings']))->not->toContain('than monthly CTC');
    }
});

it('pays a component that works out below 0 as 0', function () {
    $lines = [...$this->lines, ['component' => SalaryComponent::query()->where('code', 'CONV')->firstOrFail(), 'formula_override' => 'ctc_monthly - 100000.4', 'sort_order' => 30]];
    $rows = collect(($this->preview)(417828, false, $lines)['rows'])->pluck('monthly', 'code');

    expect($rows['CONV'])->toBe(0.0);
});

it('pays every payslip line in whole rupees, in a month with loss of pay too', function () {
    $period = PayrollPeriod::for($this->company, 2026, 9);
    $employee = salariedEmployee(617777, ['task.view'], '2025-01-01', ['CONV' => 1600.4]);
    foreach (['2026-09-02', '2026-09-09', '2026-09-17'] as $absent) {
        AttendanceRecord::create(['employee_id' => $employee->id, 'date' => $absent, 'status' => 'absent', 'processed_at' => now()]);
    }
    PayrollAdjustment::create(['employee_id' => $employee->id, 'payroll_period_id' => $period->id, 'type' => 'earning', 'name' => 'Spot award', 'amount' => 1234.56, 'status' => 'approved']);

    $c = app(PayrollCalculator::class)->calculate($employee, $period);
    $lines = collect($c->lines);

    expect($c->lopDays)->toBe(3.0)
        ->and($lines->pluck('amount', 'code')->all())->each->toBeFloat()
        ->and(($this->whole)($lines->pluck('amount')))->toBeTrue()
        ->and(($this->whole)($lines->pluck('basis.full_month')))->toBeTrue()
        ->and($lines->firstWhere('code', 'CONV')['basis']['full_month'])->toBe(1600.0)
        // 27 of 30 days paid: 1,440.
        ->and($c->amount('CONV'))->toBe(1440.0)->and($c->amount('ADJ1'))->toBe(1235.0)
        ->and(fmod($c->net(), 1.0))->toBe(0.0)->and(fmod($c->gross(), 1.0))->toBe(0.0);
});

it('keeps paise when the organisation turns whole rupees off', function () {
    app(SettingsRepository::class)->set(WholeRupees::SETTING, false);
    $t = ($this->preview)(417828)['totals'];

    expect(WholeRupees::on())->toBeFalse()
        ->and($t['gratuity'])->toBe(1201.92)->and($t['gross'])->toBe(33617.08)->and($t['breakup'])->toBe(34819.0);
});
