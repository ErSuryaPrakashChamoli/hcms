<?php

use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Models\EpfReturnEntry;
use App\Domain\Compliance\Models\TdsEmployeeInvestment;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\GratuityEntitlements;
use App\Domain\Compliance\Services\Returns\EpfReturns;
use App\Domain\Compliance\Services\TaxComputer;
use App\Domain\ComplianceReports\Services\ComplianceReports;
use App\Domain\ComplianceReports\Support\ReportPeriod;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\EmploymentType;
use App\Domain\Organisation\Services\EstablishmentAssignments;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Support\CodeWages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';
require_once __DIR__.'/ComplianceTestHelpers.php';

/*
| 2026-11-29: the owner approved the statutory audit's requirements R1–R7 and asked for the P1 items fixed. One test per
| item: the verification gate (AUD-01), ESI for persons with disability, the ₹176 exemption, continuation and relief
| (AUD-02), the EDLI ceiling and the PF administration minimum per establishment (AUD-03, AUD-04), gratuity at exit on
| Code wages and the fixed-term year (AUD-05, AUD-06), and income tax (AUD-07). LWF / PT versions in force (AUD-22, 23)
| are covered where the pack is tested (StatutoryEvidenceMaintenanceTest) and below.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-12-10 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    ['company' => $this->company, 'establishment' => $this->establishment] = complianceCompany();
    $this->calc = fn ($employee, int $year, int $month) => app(PayrollCalculator::class)->calculate($employee->refresh(), PayrollPeriod::for($this->company, $year, $month));
    $this->payroll = fn (int $year, int $month) => finalizedPayroll($this->company, $year, $month, tenantUser($this->tenant, ['payroll.*', 'employee.*']), tenantUser($this->tenant, ['payroll.*', 'employee.*']));
    $this->detail = fn ($employee, array $values) => EmployeeStatutoryDetail::query()->where('employee_id', $employee->id)->update($values);
});

it('records and checks the wage definition and the gratuity rate inside CTC like any rule payroll uses (AUD-01)', function () {
    $employee = statutoryEmployee(600000, $this->establishment, '100200300601');
    $c = ($this->calc)($employee, 2026, 12);
    $consulted = collect($c->inputs['rules_consulted']);

    expect($consulted->firstWhere('rule_code', CodeWages::RULE))->toMatchArray(['rule_version' => 1, 'verification_status' => 'draft'])
        ->and(collect($c->exceptions)->where('type', 'unverified_statutory_rule')->pluck('message')->implode(' '))->toContain('Wages under the Labour Codes v1')
        ->and($consulted->firstWhere('rule_code', 'GRATUITY'))->toBeNull(); // over and above CTC: not part of pay

    CompanyStatutoryProfile::query()->where('company_id', $this->company->id)->update(['gratuity_in_ctc' => true]);
    $inCtc = ($this->calc)($employee, 2026, 12);
    expect(collect($inCtc->inputs['rules_consulted'])->firstWhere('rule_code', 'GRATUITY')['rule_version'])->toBe(app(ComplianceRules::class)->resolve('GRATUITY', '2026-12-31')->version);

    // Under enforcement (always in production) the unverified wage definition blocks finalisation.
    config(['humiq.payroll.enforce_verified_rules' => true]);
    app(ComplianceRules::class)->forget();
    expect(collect(($this->calc)($employee, 2026, 12)->exceptions)->first(fn ($e) => str_contains($e['message'], 'Wages under the Labour Codes'))['blocking'] ?? false)->toBeTrue();
});

it('covers a person with disability up to ₹25,000, and relieves the employer for the relief years (AUD-02)', function () {
    // ₹6 lakh: wages under the Codes ₹23,474 — above ₹21,000, within ₹25,000. Covered, the company's ESI comes out of the
    // CTC too (owner, 2026-12-20): wages ₹23,121.
    $employee = statutoryEmployee(600000, $this->establishment, '100200300602');
    expect(($this->calc)($employee, 2026, 12)->has('ESI_EE'))->toBeFalse();

    ($this->detail)($employee, ['disability_category' => 'rpwd', 'disability_from' => '2026-01-01']);
    $c = ($this->calc)($employee, 2026, 12);
    expect($c->amount('ESI_EE'))->toBe(174.0)->and($c->amount('ESI_ER'))->toBe(752.0)
        ->and(collect($c->lines)->firstWhere('code', 'ESI_EE')['basis'])->toMatchArray(['wage_ceiling' => 25000.0, 'person_with_disability' => true])
        ->and(($this->calc)($employee, 2025, 12)->has('ESI_EE'))->toBeFalse(); // before the date recorded

    ($this->detail)($employee, ['esi_relief_from' => '2026-04-01']);
    $relieved = ($this->calc)($employee, 2026, 12);
    expect($relieved->amount('ESI_ER'))->toBe(0.0)->and($relieved->amount('ESI_EE'))->toBe(177.0)
        ->and(collect($relieved->lines)->firstWhere('code', 'ESI_ER')['basis']['employer_relief'])->toMatchArray(['borne_by_central_government' => 763.0, 'from' => '2026-04-01', 'years' => 3])
        ->and(($this->calc)($employee, 2029, 4)->amount('ESI_ER'))->toBeGreaterThan(0.0); // three years on
});

it('takes no employee share at an average daily wage up to ₹176, but keeps the employer\'s and the wages (AUD-02)', function () {
    $low = statutoryEmployee(100000, $this->establishment, '100200300603');
    $c = ($this->calc)($low, 2026, 12);
    $basis = collect($c->lines)->firstWhere('code', 'ESI_EE')['basis'];

    expect($c->has('ESI_EE'))->toBeTrue()->and($c->amount('ESI_EE'))->toBe(0.0)->and($c->amount('ESI_ER'))->toBeGreaterThan(0.0)
        ->and($basis['employee_exempt'])->toBeTrue()
        ->and($basis['average_daily_wage'])->toBe(round($basis['eligibility_wages'] / 26, 2))
        ->and($basis['average_daily_wage'])->toBeLessThanOrEqual(176.0);

    $above = ($this->calc)(statutoryEmployee(240000, $this->establishment, '100200300604'), 2026, 12);
    expect($above->amount('ESI_EE'))->toBeGreaterThan(0.0)->and(collect($above->lines)->firstWhere('code', 'ESI_EE')['basis']['employee_exempt'])->toBeFalse();
});

it('keeps ESI to the end of the contribution period after the wages cross the ceiling (AUD-02)', function () {
    $this->travelTo('2027-06-10 09:00:00');
    $employee = statutoryEmployee(480000, $this->establishment, '100200300605'); // wages ₹18,868: covered
    ($this->payroll)(2027, 4);
    compensate($employee, 600000, '2027-05-01', ['CONV' => 1600], 'revision', 'Increment'); // ₹23,585: above ₹21,000

    $may = ($this->calc)($employee, 2027, 5);
    expect($may->has('ESI_EE'))->toBeTrue()->and($may->amount('ESI_EE'))->toBe(177.0)
        ->and(collect($may->lines)->firstWhere('code', 'ESI_EE')['basis']['continued_from'])->toBe('2027-04');
    // A new contribution period (October–March) tests the ceiling afresh.
    expect(($this->calc)($employee, 2027, 10)->has('ESI_EE'))->toBeFalse();
});

it('puts EDLI on wages up to ₹25,000 from 17 Sep 2026 and the PF administration minimum on the establishment (AUD-03, AUD-04)', function () {
    $high = statutoryEmployee(1200000, $this->establishment, '100200300606');
    $low = statutoryEmployee(100000, $this->establishment, '100200300607');
    $c = ($this->calc)($low, 2026, 10);
    $wages = (float) collect($c->lines)->firstWhere('code', 'PF_EE')['basis']['base'];
    // No ₹75 floor per employee any more: 0.5% EDLI + 0.5% administration of the PF wages.
    expect(app(ComplianceRules::class)->resolve('EPF', '2026-10-31')->version)->toBe(4) // the 2026-12-16 closure's v4 corrects v3 (D64)
        ->and($c->amount('PF_ADMIN'))->toBe(round($wages * 0.005) * 2.0)->and($c->amount('PF_ADMIN'))->toBeLessThan(75.0);

    ($this->payroll)(2026, 10);
    $return = app(EpfReturns::class)->generate($this->establishment, 2026, 10, $this->hr);
    expect((float) EpfReturnEntry::query()->where('statutory_return_id', $return->id)->where('employee_id', $high->id)->value('calc_edli_wages'))->toBe(25000.0);

    // The challan: A/c 2 is at least ₹500 for the establishment.
    $reports = app(ComplianceReports::class);
    $sheets = xlsxSheets($reports->single($this->company, ReportPeriod::fromKey('M:2026-10'), "pf_challan|establishment|{$this->establishment->id}", $this->hr)['content']);
    $challan = collect($sheets)->first(fn ($sheet) => collect($sheet)->contains(fn ($row) => ($row[0] ?? null) === 'A/c 2'));
    $ac2 = collect($challan)->first(fn ($row) => ($row[0] ?? null) === 'A/c 2');
    expect((float) end($ac2))->toBe(500.0);
});

it('pays gratuity at exit on wages under the Code, and after one year on a fixed-term contract (AUD-05, AUD-06)', function () {
    $this->establishment->update(['establishment_type' => 'factory']); // covered whatever its size
    $joined = function (string $joining, ?string $type = null) {
        $employee = forceLifecycle(activeEmployee(), LifecycleState::Active, ['joining_date' => $joining]);
        app(EstablishmentAssignments::class)->assign($employee, $this->establishment, max($joining, '2020-01-01'), 'Test assignment');
        if ($type !== null) {
            DB::table('employee_positions')->where('employee_id', $employee->id)->update(['employment_type_id' => EmploymentType::query()->firstOrCreate(['code' => 'FIXED_TERM'], ['name' => 'Fixed-term', 'status' => 'active'])->id]);
        }

        return $employee->refresh();
    };
    $gratuity = app(GratuityEntitlements::class);

    // Basic + DA ₹20,000 of ₹60,000: the Code's wages are ₹30,000 (half of all pay). 7 y 5 m → 7 years counted.
    $g = $gratuity->onExit($joined('2019-01-01'), '2026-06-30', 'resignation', 20000, 60000);
    expect($g->wages)->toBe(30000.0)->and($g->amount)->toBe(round(30000 * 15 / 26 * 7, 2))->and($g->reviews ?? [])->not->toContain(fn ($r) => str_contains((string) $r, 'owner decision C6'));
    // Before the Code: basic + DA.
    expect($gratuity->onExit($joined('2018-01-01'), '2025-10-31', 'resignation', 20000, 60000)->wages)->toBe(20000.0);

    // Fixed-term, 1 y 1 m by 31 Jan 2026 (GRATUITY v4: one year).
    $fixed = $gratuity->onExit($joined('2025-01-01', 'FIXED_TERM'), '2026-01-31', 'contract_expiry', 20000, 40000);
    expect($fixed->rule->version)->toBe(4)->and($fixed->minimumYears)->toBe(1)->and($fixed->amount)->toBe(round(20000 * 15 / 26, 2));
});

it('works out income tax with surcharge relief, age slabs and the 80D and employer-NPS limits (AUD-07)', function () {
    $rule = app(ComplianceRules::class)->resolve('TDS', '2026-04-01');
    $tax = app(TaxComputer::class);
    expect($rule->version)->toBe(5); // v4's figures, carried by the 2026-12-16 closure's v5

    // ₹50.1 lakh, new regime: tax + surcharge may not exceed the tax at ₹50 lakh plus the ₹10,000 above it.
    expect($tax->annualTax($rule, 'new', 5010000))->toMatchArray(['tax' => 1083000.0, 'surcharge' => 7000.0, 'annual_tax' => 1133600.0]);
    // Old regime, ₹7 lakh (above the rebate): the age bands. Under 60: 5% of ₹2.5–5 lakh + 20% of ₹5–7 lakh = ₹52,500;
    // 60–79: nil to ₹3 lakh → ₹50,000; 80+: nil to ₹5 lakh → ₹40,000; each with 4% cess.
    expect($tax->annualTax($rule, 'old', 700000, 40)['annual_tax'])->toBe(54600.0)
        ->and($tax->annualTax($rule, 'old', 700000, 65)['annual_tax'])->toBe(52000.0)
        ->and($tax->annualTax($rule, 'old', 700000, 82)['annual_tax'])->toBe(41600.0)
        ->and($tax->annualTax($rule, 'old', 700000)['annual_tax'])->toBe(54600.0); // age not known: the general slabs

    $employee = salariedEmployee(1200000);
    $limits = $rule->param('old.limits');
    $context = ['employee_id' => $employee->id, 'financial_year' => '2026-27', 'verified' => false, 'age' => 40, 'basic_da' => 480000.0];
    foreach (['self_family' => 30000, 'parents' => 30000] as $item => $amount) {
        TdsEmployeeInvestment::query()->create(['employee_id' => $employee->id, 'financial_year' => '2026-27', 'section' => '80D', 'item_key' => "80D.{$item}", 'declared_amount' => $amount, 'proof_status' => 'pending']);
    }
    expect($tax->sectionDeduction('80D', 60000, $limits, $context))->toBe(50000.0); // ₹25,000 + ₹25,000
    TdsEmployeeInvestment::query()->create(['employee_id' => $employee->id, 'financial_year' => '2026-27', 'section' => '80D', 'item_key' => '80D.senior_parents_medical', 'declared_amount' => 10000, 'proof_status' => 'pending']);
    expect($tax->sectionDeduction('80D', 70000, $limits, $context))->toBe(65000.0) // parents are senior: ₹40,000 within ₹50,000
        ->and($tax->sectionDeduction('80CCD2', 100000, $limits, $context))->toBe(48000.0) // 10% of basic + DA (old regime)
        ->and($tax->sectionDeduction('80CCD2', 100000, $rule->param('new.limits'), $context))->toBe(67200.0); // 14% (new regime)
});

it('uses the confirmed PT and LWF versions in force: Haryana and Karnataka LWF, Tamil Nadu PT (AUD-22, AUD-23)', function () {
    $rules = app(ComplianceRules::class);
    expect($rules->resolve('LWF', '2026-12-31', 'KA')->param('employee_amount'))->toBe(50)
        ->and($rules->resolve('LWF', '2026-12-31', 'HR')->param('employee_cap'))->toBe(35)
        ->and($rules->resolve('PT', '2026-12-31', 'TN')->param('basis'))->toBe('half_yearly')
        ->and($rules->resolve('PT', '2026-12-31', 'WB')->version)->toBe(2)
        ->and($rules->resolve('PT', '2026-12-31', 'MP')->param('month_slabs'))->not->toBeNull()
        ->and($rules->resolve('PT', '2026-12-31', 'KL')->version)->toBe(2)
        ->and($rules->resolve('LWF', '2026-12-31', 'KA')->verifications()->where('action', 'put_in_force')->exists() || $rules->resolve('LWF', '2026-12-31', 'KA')->status === ComplianceRule::ACTIVE)->toBeTrue();
});
