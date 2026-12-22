<?php

use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compensation\Support\CompensationSegment;
use App\Domain\Compliance\Models\CompanyStatutoryProfile;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollCalculator;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\RegularTakeHome;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Support\Compensation\SalaryChangeWizard;
use App\Livewire\Compensation\CurrentSalary;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Payroll/PayrollTestHelpers.php';

/*
| Owner, 2026-11-28, after a review of the Acts and the Labour Codes as of 28 Nov 2026:
| - employee PF shows beside employer PF in the salary breakup (draft rule versions are estimated, marked as drafts);
| - professional tax and LWF state-wise, "not applicable" in a state without them, never a missing rule;
| - ESI coverage (₹21,000) and contributions on wages under the Labour Codes, not gross;
| - gratuity on the same wages, inside CTC or over and above it as the company chooses;
| - ESI cannot be switched on for wages above the ceiling.
*/

beforeEach(function () {
    $this->travelTo('2026-11-28 09:00:00');
    syncComplianceRules();
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->hr = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->hr);
    $this->company = payrollCompany();
    $this->calc = fn ($employee, int $year = 2026, int $month = 11) => app(PayrollCalculator::class)->calculate($employee, PayrollPeriod::for($this->company, $year, $month));
});

it('knows which states levy professional tax and LWF, including Odisha\'s repeal from April 2026', function () {
    $levies = app(StateLevies::class);

    expect($levies->pt('UP'))->toBeFalse()->and($levies->lwf('UP'))->toBeFalse()
        ->and($levies->pt('KA'))->toBeTrue()->and($levies->lwf('KA'))->toBeTrue()
        ->and($levies->pt('DL'))->toBeFalse()->and($levies->lwf('DL'))->toBeTrue()
        ->and($levies->pt('AS'))->toBeTrue()->and($levies->lwf('AS'))->toBeFalse()
        ->and($levies->pt('OD', '2026-03-31'))->toBeTrue()->and($levies->pt('OD', '2026-04-01'))->toBeFalse()
        ->and($levies->lwf('TS'))->toBeTrue()->and($levies->name('TS'))->toBe('Telangana')
        ->and($levies->pt('XX'))->toBeNull()
        ->and($levies->options()['UP'])->toBe('Uttar Pradesh — no PT, no LWF')
        ->and($levies->options()['KA'])->toBe('Karnataka — PT and LWF');

    // 20 states and UTs levy PT on salaries (Odisha's repealed), 16 have a payroll LWF.
    $codes = array_keys((array) config('humiq.compliance.states'));
    expect(collect($codes)->filter(fn ($c) => $levies->pt($c))->count())->toBe(20)
        ->and(collect($codes)->filter(fn ($c) => $levies->lwf($c))->count())->toBe(16);
});

it('works out wages under the Labour Codes as the greater of the core and half of all pay', function () {
    expect(CodeWages::of(16000, 38080))->toBe(19040.0)   // allowances above half of pay are added back
        ->and(CodeWages::of(20000, 30000))->toBe(20000.0) // basic already more than half
        ->and(CodeWages::of(0, 0))->toBe(0.0)
        ->and(CodeWages::addBack(16000, 38080))->toBe(3040.0)
        ->and(CodeWages::isCore('retaining'))->toBeTrue()->and(CodeWages::isCore('hra'))->toBeFalse()
        ->and(CodeWages::inForce('2025-11-20'))->toBeFalse()->and(CodeWages::inForce('2025-11-21'))->toBeTrue();
});

it('works out professional tax on each state\'s own basis, months and special amounts', function () {
    $pt = fn (array $p, float $wages, int $month, ?string $gender = null, ?string $regime = null) => StatutoryEngine::professionalTax($p, $wages, $month, $gender, $regime)['amount'];
    $mh = ['slabs' => [[7500, 0], [10000, 175], [null, 200]], 'february_amount' => 300, 'female_exempt_upto' => 25000];
    $mp = ['slabs' => [[18750, 0], [25000, 125], [33333.33, 166], [null, 208]], 'month_slabs' => [3 => [[18750, 0], [25000, 125], [33333.33, 174], [null, 212]]]];
    $bihar = ['basis' => 'annual', 'slabs' => [[300000, 0], [500000, 1000], [1000000, 2000], [null, 2500]], 'deduction_months' => [9]];
    $jharkhand = ['basis' => 'annual', 'slabs' => [[300000, 0], [500000, 1200], [800000, 1800], [1000000, 2100], [null, 2500]]];
    $puducherry = ['basis' => 'half_yearly', 'slabs' => [[99999, 0], [200000, 250], [300000, 500], [400000, 750], [500000, 1000], [null, 1250]], 'deduction_months' => [9, 3]];
    $punjab = ['slabs' => [[null, 200]], 'min_annual_salary' => ['new' => 475000, 'old' => 300000]];

    expect($pt($mh, 30000, 9))->toBe(200.0)->and($pt($mh, 30000, 2))->toBe(300.0)->and($pt($mh, 9000, 2))->toBe(175.0)
        ->and($pt($mh, 20000, 9, 'female'))->toBe(0.0)
        // Madhya Pradesh: ₹166 a month and ₹174 in the 12th month in the ₹3–4 lakh band (₹2,000 a year).
        ->and($pt($mp, 30000, 9))->toBe(166.0)->and($pt($mp, 30000, 3))->toBe(174.0)->and($pt($mp, 40000, 3))->toBe(212.0)
        // Bihar: the year's tax from the September salary only.
        ->and($pt($bihar, 38080, 9))->toBe(1000.0)->and($pt($bihar, 38080, 11))->toBe(0.0)
        // Jharkhand: the annual tax spread over the months.
        ->and($pt($jharkhand, 38080, 11))->toBe(100.0)
        // Puducherry: the half-year's tax in September and March.
        ->and($pt($puducherry, 40000, 9))->toBe(500.0)->and($pt($puducherry, 40000, 10))->toBe(0.0)
        // Punjab's State Development Tax only above the income-tax exemption limit (by regime).
        ->and($pt($punjab, 30000, 9, null, 'new'))->toBe(0.0)->and($pt($punjab, 30000, 9, null, 'old'))->toBe(200.0)->and($pt($punjab, 50000, 9))->toBe(200.0);
});

it('works out LWF as flat amounts in the contribution months or as a capped rate', function () {
    $lwf = fn (array $p, float $wages, int $month) => StatutoryEngine::labourWelfareFund($p, $wages, $month);

    expect($lwf(['months' => [6, 12], 'employee_amount' => 25, 'employer_amount' => 75], 30000, 6))->toMatchArray(['employee' => 25.0, 'employer' => 75.0])
        ->and($lwf(['months' => [6, 12], 'employee_amount' => 25, 'employer_amount' => 75], 30000, 9))->toBeNull()
        ->and($lwf(['months' => range(1, 12), 'employee_rate' => 0.002, 'employee_cap' => 35, 'employer_multiplier' => 2], 40000, 4))->toMatchArray(['employee' => 35.0, 'employer' => 70.0])
        ->and($lwf(['months' => range(1, 12), 'employee_rate' => 0.002, 'employee_cap' => 35, 'employer_multiplier' => 2], 10000, 4))->toMatchArray(['employee' => 20.0, 'employer' => 40.0])
        ->and($lwf(['months' => [12], 'slabs' => [[3000, 6, 18], [null, 12, 36]]], 2500, 12))->toMatchArray(['employee' => 6.0, 'employer' => 18.0])
        ->and($lwf(['months' => [12], 'employee_amount' => 20, 'employer_amount' => 40, 'wage_ceiling' => 10000], 30000, 12))->toBeNull();
});

it('takes PF and ESI on wages under the Labour Codes, not on basic or gross, from 21 Nov 2025', function () {
    // 40,000 a month: basic 16,000. PF wages under the Codes are half of gross, and gross is the CTC less all the company pays by
    // law (from April 2026, owner 2026-12-22): employer PF 2,219, its charges 184, ESI 602 and a twelfth of Karnataka's fund (9),
    // so gross 36,986 and wages 18,493.
    $employee = salariedEmployee(480000);
    $c = ($this->calc)($employee);

    expect($c->gross())->toBe(36986.0)->and($c->amount('SPECIAL'))->toBe(11386.0)
        ->and($c->amount('PF_EE'))->toBe(2219.0)->and($c->amount('PF_ER'))->toBe(2219.0)->and($c->amount('PF_ADMIN'))->toBe(184.0)
        ->and(collect($c->lines)->firstWhere('code', 'PF_EE')['basis'])->toMatchArray(['wage_definition' => 'code_wages', 'wages' => 18493.0, 'base' => 18493.0])
        // Gross is above ₹21,000, but wages under the Codes are within it: ESI covered, on those wages.
        ->and($c->amount('ESI_EE'))->toBe(ceil(18493 * 0.0075))
        ->and($c->amount('ESI_ER'))->toBe(ceil(18493 * 0.0325))
        ->and(collect($c->lines)->firstWhere('code', 'ESI_EE')['basis'])->toMatchArray(['wage_definition' => 'code_wages', 'eligibility_wages' => 18493.0, 'wages' => 18493.0]);

    // Before the Codes (October 2025): PF on the basic (capped at ₹15,000), ESI tested on gross — above ₹21,000, not covered.
    $before = ($this->calc)($employee, 2025, 10);
    expect($before->has('ESI_EE'))->toBeFalse()->and($before->amount('PF_EE'))->toBe(1800.0)
        ->and(collect($before->lines)->firstWhere('code', 'PF_EE')['basis']['wage_definition'])->toBe('pf_components');

    // Wages under the Codes above the ceiling: not covered, and the reason is recorded.
    $higher = salariedEmployee(600000); // basic 20,000, PF 2,816, charges 234, fund 9, gross 46,941 → wages 23,470.50
    $c = ($this->calc)($higher);
    expect($c->amount('PF_EE'))->toBe(2816.0)
        ->and($c->has('ESI_EE'))->toBeFalse()->and($c->inputs['esi_not_covered'])->toMatchArray(['eligibility_wages' => 23470.5, 'wage_ceiling' => 21000.0]);
});

it('treats a state without professional tax or LWF as not applicable and deducts them by the state\'s rules where it has them', function () {
    $employee = salariedEmployee(480000);

    // Uttar Pradesh: no PT, no LWF — and no missing-rule exception.
    payrollCompany(['pt_state' => 'UP']);
    $c = ($this->calc)($employee, 2026, 12);
    expect($c->has('PT'))->toBeFalse()->and($c->has('LWF_EE'))->toBeFalse()
        ->and(collect($c->exceptions)->pluck('type')->all())->not->toContain('statutory_rule_missing', 'statutory_state_missing')
        ->and($c->inputs['statutory_not_levied'])->toBe(['PT' => 'UP', 'LWF' => 'UP']);

    // Andhra Pradesh (new rule versions): PT ₹200 a month, LWF ₹30 / ₹70 in December.
    payrollCompany(['pt_state' => 'AP']);
    $c = ($this->calc)($employee, 2026, 12);
    expect($c->amount('PT'))->toBe(200.0)->and($c->amount('LWF_EE'))->toBe(30.0)->and($c->amount('LWF_ER'))->toBe(70.0);

    // Assam: ₹208 above ₹25,000; Bihar: the year's ₹1,000 from the September salary.
    payrollCompany(['pt_state' => 'AS']);
    expect(($this->calc)($employee)->amount('PT'))->toBe(208.0);
    payrollCompany(['pt_state' => 'BR']);
    expect(($this->calc)($employee, 2026, 9)->amount('PT'))->toBe(1000.0)->and(($this->calc)($employee)->has('PT'))->toBeFalse();

    // The state chosen on the employee decides LWF as well as PT; LWF can be switched off on the employee.
    payrollCompany(['pt_state' => 'UP']);
    EmployeeStatutoryDetail::query()->create(['employee_id' => $employee->id, 'pt_state_code' => 'MH']);
    $c = ($this->calc)($employee->refresh(), 2026, 12);
    expect($c->amount('PT'))->toBe(200.0)->and($c->amount('LWF_EE'))->toBe(25.0)->and($c->amount('LWF_ER'))->toBe(75.0);
    EmployeeStatutoryDetail::query()->where('employee_id', $employee->id)->update(['lwf_applicable' => false]);
    expect(($this->calc)($employee->refresh(), 2026, 12)->has('LWF_EE'))->toBeFalse();
});

it('estimates employee PF beside employer PF from the draft rule, marked as a draft, and says when a state has no PT or LWF', function () {
    $employee = salariedEmployee(480000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $estimate = app(SalaryProposalPreview::class)->for($employee, $segment)['estimate'];

    expect(collect($estimate['employee'])->firstWhere('code', 'PF_EE')['amount'])->toBe(2219.0)
        ->and(collect($estimate['employer'])->firstWhere('code', 'PF_ER')['amount'])->toBe(2219.0)
        ->and($estimate['schemes']['EPF'])->toMatchArray(['state' => 'estimated', 'verified' => false])
        ->and($estimate['schemes']['EPF']['text'])->toContain('a draft not yet verified')
        ->and($estimate['schemes']['PT']['state'])->toBe('estimated')
        ->and(collect($estimate['employee'])->firstWhere('code', 'PT')['amount'])->toBe(200.0)
        ->and($estimate['schemes']['LWF']['state'])->toBe('periodic')
        ->and($estimate['provisional'])->toBeTrue()->and($estimate['complete'])->toBeTrue();

    payrollCompany(['pt_state' => 'UP']);
    $estimate = app(SalaryProposalPreview::class)->for($employee->refresh(), $segment)['estimate'];
    expect($estimate['schemes']['PT'])->toMatchArray(['state' => 'not_levied', 'text' => 'Uttar Pradesh has no professional tax: not applicable.'])
        ->and($estimate['schemes']['LWF'])->toMatchArray(['state' => 'not_levied', 'text' => 'Uttar Pradesh has no labour welfare fund: not applicable.'])
        ->and($estimate['complete'])->toBeTrue();

    // ESI above the ceiling says so.
    $higher = salariedEmployee(600000);
    $estimate = app(SalaryProposalPreview::class)->for($higher, app(SalaryRevisions::class)->inForce($higher, today()))['estimate'];
    expect($estimate['schemes']['ESI']['state'])->toBe('not_covered')->and($estimate['schemes']['ESI']['text'])->toContain('above the 21,000 ESI ceiling');

    // The breakup the Current salary card shows: both PF lines, and take-home after them.
    $pay = app(SalaryRevisions::class)->breakup($segment, app(SalaryProposalPreview::class)->for($employee->refresh(), $segment));
    expect($pay['deductions'])->toHaveKey('PF_EE')->and($pay['employer'])->toHaveKey('PF_ER')->and($pay['provisional'])->toBeTrue();
});

/** The salary in force read as of another date. */
function segmentFrom(CompensationSegment $segment, string $date): CompensationSegment
{
    return new CompensationSegment($segment->compensation, Carbon::parse($date), $segment->to, $segment->components, $segment->parameters, $segment->ctcMode);
}

it('gives the same regular take-home in every month, and lists what is deducted only in some months beside it', function () {
    // 2026-12-02: Revise salary (worked out for December, when Karnataka's LWF falls) showed 50 less take-home than
    // Rewards › Breakup for the same salary. Payroll still deducts LWF in its month.
    $employee = salariedEmployee(480000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $estimates = collect(['2026-11-01', '2026-12-01', '2027-02-01', '2027-03-01'])->mapWithKeys(fn (string $date) => [$date => app(SalaryProposalPreview::class)->figures($employee, segmentFrom($segment, $date))['estimate']]);

    // 40,000 a month. From April 2026 (owner, 2026-12-22) the CTC holds the company's PF (2,219), its charges (184), its ESI (602)
    // and a twelfth of Karnataka's 100 a year (9): 36,986 pay less PF 2,219, ESI 139 and PT 200, the same in every month.
    expect($estimates->pluck('take_home')->unique()->values()->all())->toBe([34428.0]);
    foreach ($estimates->only(['2026-11-01', '2026-12-01']) as $estimate) {
        $lwf = collect($estimate['some_months'])->where('scheme', 'LWF');
        expect(collect([...$estimate['employee'], ...$estimate['employer']])->pluck('code')->all())->not->toContain('LWF_EE')->not->toContain('LWF_ER')
            ->and($estimate['schemes']['LWF']['state'])->toBe('periodic')
            ->and($estimate['schemes']['LWF']['text'])->toContain('Deducted only in Dec: ')->toContain('not in the monthly figures')
            ->and($lwf->pluck('code')->all())->toBe(['LWF_EE', 'LWF_ER'])
            ->and($lwf->every(fn (array $r) => $r['months'] === [12] && $r['amount'] > 0))->toBeTrue()
            ->and($estimate['complete'])->toBeTrue();
    }

    // The comparison has its own section for it, with the months, apart from the monthly deductions.
    $section = collect(app(SalaryRevisions::class)->compare($employee, null, segmentFrom($segment, '2026-11-01'))['sections'])->firstWhere('key', 'some_months');
    expect($section['title'])->toBe('Different in some months (not in the take-home above)')
        ->and(collect($section['rows'])->pluck('label')->all())->toContain('Labour welfare fund in Dec', 'Labour welfare fund (paid by the employer) in Dec');

    // Payroll deducts it in December and in no other month, whatever the estimate shows.
    $december = ($this->calc)($employee->refresh(), 2026, 12);
    expect($december->amount('LWF_EE'))->toBe((float) collect($estimates['2026-11-01']['some_months'])->firstWhere('code', 'LWF_EE')['amount'])
        ->and(($this->calc)($employee->refresh(), 2026, 11)->amount('LWF_EE'))->toBe(0.0);
});

it('counts a deduction that differs in one month at its ordinary amount, and names that month', function () {
    // Maharashtra: professional tax is 200 a month and 300 in February; LWF falls in June and December.
    payrollCompany(['pt_state' => 'MH', 'lwf_state' => 'MH']);
    $employee = salariedEmployee(480000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $of = fn (string $date) => app(SalaryProposalPreview::class)->figures($employee->refresh(), segmentFrom($segment, $date))['estimate'];
    $november = $of('2026-11-01');
    $february = $of('2027-02-01');

    expect(collect($february['employee'])->firstWhere('code', 'PT')['amount'])->toBe(200.0)
        // From April 2026 the company's ESI (601), PF charges (184) and a twelfth of Maharashtra's 150 a year (13) are in the CTC:
        // 36,983 pay less PF 2,219, ESI 139 and PT 200, in November and in February alike.
        ->and($november['take_home'])->toBe(34425.0)->and($february['take_home'])->toBe(34425.0);
    foreach ([$november, $february] as $estimate) {
        expect(collect($estimate['some_months'])->firstWhere('scheme', 'PT'))->toMatchArray(['months' => [2], 'amount' => 300.0, 'instead_of' => 200.0])
            ->and($estimate['schemes']['PT']['text'])->toContain('Professional tax: 300.00 in Feb (200.00 in the other months)')
            ->and(collect($estimate['some_months'])->firstWhere('code', 'LWF_EE')['months'])->toBe([6, 12]);
    }

    // Payroll: 300 in February, 200 in March.
    expect(($this->calc)($employee->refresh(), 2027, 2)->amount('PT'))->toBe(300.0)
        ->and(($this->calc)($employee->refresh(), 2027, 3)->amount('PT'))->toBe(200.0);
});

it('works a raise on net pay out on that same regular take-home, whichever month it starts in', function () {
    payrollCompany(['pt_state' => 'MH', 'lwf_state' => 'MH']);
    $employee = salariedEmployee(480000);
    $revisions = app(SalaryRevisions::class);
    $ctc = [];
    foreach (['2026-12-01', '2027-01-01', '2027-02-01'] as $date) {
        $resolved = $revisions->resolve($employee->refresh(), ['change_type' => 'revision', 'effective_from' => $date, 'salary_structure_id' => 'keep', 'basis' => 'net', 'ctc_mode' => 'percent', 'increase_percent' => 10, 'reason' => 'Increment']);
        $ctc[$date] = $resolved['input']['ctc_annual'];
        $before = $revisions->inForce($employee, Carbon::parse($date));
        $after = app(SalaryAssignments::class)->segment($employee, app(SalaryAssignments::class)->proposal($employee, $resolved['input']));
        $headline = $revisions->compare($employee, segmentFrom($before, $date), $after)['headline'];

        // The figure the raise was given on is the figure shown, before and after.
        expect(abs($headline['net_before'] - $resolved['solved']['current']))->toBeLessThan(0.01)
            ->and(abs($headline['net_monthly'] - $resolved['solved']['achieved']))->toBeLessThan(0.01)
            ->and(abs($headline['net_monthly'] - $headline['net_before'] * 1.1))->toBeLessThanOrEqual(0.51)
            ->and($resolved['solved']['label'])->toBe('Estimated regular monthly take-home');
    }
    // December (LWF) and February (higher professional tax) give the same CTC as January.
    expect(array_unique($ctc))->toHaveCount(1);
});

it('labels the estimate everywhere as the estimated regular monthly take-home', function () {
    $names = ['app/Domain/Compensation', 'app/Filament/Support/Compensation', 'app/Filament/Support/ImportActions.php', 'resources/views/filament/compensation', 'resources/views/filament/payroll/salary-proposal-preview.blade.php', 'resources/views/filament/payroll/formula-guide.blade.php', 'resources/js/site.js'];
    $offenders = [];
    foreach ($names as $name) {
        $files = is_dir(base_path($name)) ? File::allFiles(base_path($name)) : [new SplFileInfo(base_path($name))];
        foreach ($files as $file) {
            if (preg_match('/Net pay \(take-home|Net take home|Net take-home|Net pay a month|a typical month|Monthly take-home before/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getFilename();
            }
        }
    }
    expect($offenders)->toBe([])
        ->and(SalaryRevisions::BASES['net'])->toBe(RegularTakeHome::LABEL)->toBe('Estimated regular monthly take-home')
        ->and(SalaryImports::HIKE_BASES['net'])->toBe(RegularTakeHome::LABEL);

    $employee = salariedEmployee(480000);
    Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee, 'pageClass' => ViewEmployee::class])->assertSee('Estimated regular monthly take-home')
        ->assertSee('Different in some months (not in the take-home above)');
});

it('shows the gratuity provision over and above CTC by default, and takes it out of the balancing component when the company keeps it inside CTC', function () {
    $employee = salariedEmployee(480000);
    $segment = app(SalaryRevisions::class)->inForce($employee, today());
    $rate = 15 / 26 / 12;

    // Over and above CTC (the default): the breakup is unchanged; the provision is 4.81% of wages under the Codes.
    $figures = app(SalaryProposalPreview::class)->figures($employee, $segment);
    $special = (float) collect($figures['preview']['rows'])->firstWhere('code', 'SPECIAL')['monthly'];
    expect($special)->toBe(11386.0)
        ->and($figures['preview']['totals'])->toMatchArray(['gratuity_in_ctc' => false, 'gratuity_wages' => 18493.0, 'gratuity' => round(18493 * $rate), 'pf_employer' => 2219.0, 'pf_wages' => 18493.0])
        ->and($figures['estimate']['gratuity'])->toMatchArray(['in_ctc' => false, 'amount' => round(18493 * $rate)]);

    // Part of CTC: the special allowance gives up the provision, the breakup still comes to the CTC, payroll pays the same.
    CompanyStatutoryProfile::query()->where('company_id', $this->company->id)->update(['gratuity_in_ctc' => true]);
    $figures = app(SalaryProposalPreview::class)->figures($employee->refresh(), $segment);
    $totals = $figures['preview']['totals'];
    $inCtc = (float) collect($figures['preview']['rows'])->firstWhere('code', 'SPECIAL')['monthly'];
    // CTC = gross + all the company pays by law + gratuity: the special allowance gives up the provision (and the PF, charges
    // and ESI it no longer bears).
    expect($totals['gratuity_in_ctc'])->toBeTrue()
        // (870 of provision, about 66 back as PF, its charges and ESI follow the lower pay.)
        ->and($inCtc)->toBeLessThan(11386.0 - $totals['gratuity'] + 80)->toBeGreaterThan(11386.0 - $totals['gratuity'])
        ->and(abs($totals['gratuity'] - round($totals['gross'] / 2 * $rate)))->toBeLessThan(0.02)
        ->and(abs($totals['gross'] + $totals['pf_employer'] + $totals['pf_charges'] + $totals['esi_employer'] + $totals['lwf_employer'] + $totals['gratuity'] - 40000))->toBeLessThan(1.0)
        ->and(abs($totals['difference']))->toBeLessThan(1.0);
    $pay = app(SalaryRevisions::class)->breakup($segment, $figures);
    expect($pay['employer'])->toHaveKey('GRATUITY')->and($pay['employer']['GRATUITY']['amount'])->toBe($totals['gratuity']);

    $c = ($this->calc)($employee->refresh());
    expect(abs($c->amount('SPECIAL') - $inCtc))->toBeLessThan(0.05);
});

it('will not switch ESI on for a salary whose wages under the Codes are above the ceiling', function () {
    $within = salariedEmployee(480000);
    $above = salariedEmployee(600000);
    $preview = app(SalaryProposalPreview::class);

    expect($preview->esiEligibility($within, app(SalaryRevisions::class)->inForce($within, today())))->toMatchArray(['wages' => 18493.0, 'ceiling' => 21000.0, 'eligible' => true, 'code' => true])
        ->and($preview->esiEligibility($above, app(SalaryRevisions::class)->inForce($above, today())))->toMatchArray(['wages' => 23470.5, 'eligible' => false]);

    $changes = CompensationChange::query()->count();
    $result = SalaryChangeWizard::submit($above, ['change_type' => 'revision', 'effective_from' => '2026-12-01', 'salary_structure_id' => 'keep', 'basis' => 'ctc', 'ctc_mode' => 'percent',
        'increase_percent' => 5, 'currency' => 'INR', 'reason' => 'Annual increment', 'submit' => true,
        'change_statutory' => true, 'pf_applicable' => true, 'esic_applicable' => true, 'pt_applicable' => true, 'lwf_applicable' => true, 'pt_state_code' => 'KA', 'statutory_reason' => 'Forms'], 'revise');

    expect($result)->toBeNull()->and(CompensationChange::query()->count())->toBe($changes)
        ->and(EmployeeStatutoryDetail::query()->where('employee_id', $above->id)->value('esic_applicable'))->not->toBeTrue();
    $notices = collect(waitingNotices());
    expect($notices->pluck('title')->all())->toContain('Salary not proposed')
        ->and($notices->pluck('body')->implode(' '))->toContain('ESI cannot be switched on for this salary');
});

it('lets the salary change wizard pick the state from a list, shows PT and LWF as not applicable where the state has none, and locks ESI above the ceiling', function () {
    Filament::getPanel('admin')->boot();
    $employee = salariedEmployee(600000); // wages under the Codes 23,470.50: above the ESI ceiling

    Livewire::test(CurrentSalary::class, ['ownerRecord' => $employee, 'pageClass' => ViewEmployee::class])
        ->mountAction('reviseSalary')
        ->assertMountedActionModalSee('LWF applicable')
        ->fillForm(['change_statutory' => true, 'pt_state_code' => 'KA'])
        ->assertMountedActionModalSee('Karnataka levies professional tax and has a labour welfare fund.')
        ->assertMountedActionModalSee('Cannot be switched on: the salary in force gives wages under the Labour Codes of ₹23,470.50 a month, above the ₹21,000 ESI ceiling')
        ->fillForm(['pt_state_code' => 'UP'])
        ->assertMountedActionModalSee('Uttar Pradesh has no professional tax on salaries.')
        ->assertMountedActionModalSee('Uttar Pradesh has no labour welfare fund contribution.');
});
