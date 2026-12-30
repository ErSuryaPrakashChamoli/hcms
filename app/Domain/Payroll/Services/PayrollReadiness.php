<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Attendance\Services\AttendanceOutput;
use App\Domain\Attendance\Services\ShiftResolver;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Support\CompensationComponentLine;
use App\Domain\Compensation\Support\CompensationSegment;
use App\Domain\Compensation\Support\PayrollCompensation;
use App\Domain\Compliance\Models\ComplianceRule;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Compliance\Services\RequiredRules;
use App\Domain\Compliance\Services\StatutoryContexts;
use App\Domain\Compliance\Support\StatutoryContext;
use App\Domain\Configuration\Models\Policy;
use App\Domain\Configuration\Services\EmployeeRuleContext;
use App\Domain\Configuration\Services\PolicyResolver;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Employment\Requirements\EmploymentRequirements;
use App\Domain\Employment\Requirements\PositionRequirements;
use App\Domain\Employment\Requirements\RequirementProblem;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Services\EstablishmentAssignments;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollEntryLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Csv\SpreadsheetCell;
use App\Support\Money\IndianNumber;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * HROne parity PO-3 (matrix 25 §25.6.2, the salary dashboard's warning card): read-only checks a payroll team runs before
 * calculating a month, per company and its current pay month (cycle-aware), over exactly the people a run of that month
 * would calculate (PayrollRuns::populationIn) — or, with "active employees only" (the default), only those still
 * employed. Each check gives a count and the list behind it; the list can be exported as CSV (audited).
 *
 * Rules this service keeps:
 * - It never writes payroll (runs, entries, lines, periods) and never blocks a run: it informs. Calculation, validation and
 *   finalize keep their own checks (unverified statutory rules still block finalize while enforcement is on).
 * - Thresholds are statutory values and come ONLY from VERIFIED, intact compliance rule versions with no open regulatory
 *   notice: the wage-share minimum from `WAGES.min_wage_share`, the minimum wage from `MIN_WAGE.monthly_minimum` for the
 *   employee's state, the ESI ceiling from `ESI.wage_ceiling`. Without such a version the check says so and does not run
 *   — there is no fallback number.
 * - Compensation is read through CompensationOutput (and the structure's own formulas, as the salary annexure does);
 *   attendance through AttendanceOutput. Identifiers (PAN, Aadhaar, UAN, ESI IP number) are tested for presence in SQL and
 *   never decrypted or shown. Amounts appear only when the caller asks for them (readers allowed compensation).
 * - Everything is read inside the reader's access scope (employees, statutory details, entries, attendance are scoped).
 */
final class PayrollReadiness
{
    /** key => [label, what it checks] in the order the panel shows them. */
    public const CHECKS = [
        'statutory_setup' => ['Statutory rules for the month', 'Statutory rules your establishments need this month that are not VERIFIED (finalize refuses them while enforcement is on).'],
        'salary_unprocessed' => ['Salary not processed last month', 'In last month\'s payroll population but without an entry in its finalized run.'],
        'attendance_unprocessed' => ['Attendance not processed', 'Days of this pay month so far (up to yesterday) without a processed attendance record.'],
        'no_shift' => ['Days with no shift', 'Un-punched days recorded absent only because no work schedule, roster or shift applies to the person. Holidays and the weekly offs a schedule names are never counted; without a schedule nothing says which days are off, so weekends appear too. Loss of pay is taken for these days until a schedule is assigned and attendance is reprocessed.'],
        // Master relationships R2: the data payroll, statutory and leave read from a person's position.
        'employment_data' => ['Employment data missing', 'The current position lacks what the employment data requirements policy asks for (location, department, …). Blocks the run only when that rule is on Block.'],
        'head_office_fallback' => ['Statutory establishment from the head office', 'In a company with more than one establishment, no establishment of their own (no assignment, and their location has none): PF, ESI, PT and LWF use the head office\'s.'],
        'blank_formula_variables' => ['Formulas reading blank position data', 'A formula of their salary structure reads their grade, location, department … and they have none: if, in and slab silently take their other branch.'],
        'no_leave_policy' => ['No leave policy', 'No leave policy applies to them: they cannot apply for leave and accrual credits nothing. Checked when the organisation uses leave policies.'],
        'statutory_details_missing' => ['Statutory details missing', 'No statutory details (PAN, PF, ESI, PT choices) recorded at all.'],
        'structure_missing' => ['Salary structure missing', 'No approved compensation in force at the end of the pay month (or on the last working day).'],
        'pan_missing' => ['PAN missing', 'No PAN on file (TDS applies at the higher rate).'],
        'aadhaar_missing' => ['Aadhaar missing', 'No Aadhaar reference on file.'],
        'uan_missing' => ['UAN missing', 'PF applies to the employee but no UAN is on file.'],
        'esi_ip_missing' => ['ESI IP number missing', 'ESI was deducted in the employee\'s latest calculated payroll but no ESI IP number is on file.'],
        'wage_share' => ['Wages below the wage-share minimum', 'Basic and DA as a share of gross pay in the salary breakup, against the verified wage rule (Code on Wages).'],
        'minimum_wage' => ['Below the minimum wage', 'Monthly wages (basic and DA) in the salary breakup, against the verified minimum wage of the employee\'s state.'],
        'esi_ceiling' => ['Above the ESI wage ceiling', 'ESI is marked for the employee but the ESI wages in the salary breakup are above the verified ESI ceiling (no ESI is deducted then).'],
        'unbalanced_ctc' => ['Breakup does not match the CTC', 'The salary structure\'s breakup does not add up to the employee\'s CTC, or cannot be worked out.'],
        'special_states' => ['Employees in special states', 'Serving notice or with a pending resignation, suspended, on long leave, or leaving within this pay month.'],
    ];

    /** Rule code and parameter each threshold check reads (statutory values: never in code). */
    public const RULES = [
        'wage_share' => ['WAGES', 'min_wage_share'],
        'minimum_wage' => ['MIN_WAGE', 'monthly_minimum'],
        'esi_ceiling' => ['ESI', 'wage_ceiling'],
    ];

    /** @var array<string, ComplianceRule|bool|null> rule lookups of this evaluation */
    private array $verified = [];

    /** @var array<int, bool> structure version id => any formula reads employee attributes */
    private array $needsAttributes = [];

    /**
     * Remediation I.8: what an evaluation reads per employee, read per batch of BATCH instead: each employee's
     * compensation ("employee#from#to") and statutory context (employee id). Kept for one evaluation only.
     *
     * @var array<string, PayrollCompensation>
     */
    private array $payroll = [];

    /** @var array<int, StatutoryContext> the statutory contexts of one batch of the population being checked */
    private array $statutoryContexts = [];

    /** @var list<Collection<int, Employee>> the population being checked, in batches; employee id => its batch */
    private array $batches = [];

    /** @var array<int, int> */
    private array $batchOf = [];

    private const BATCH = 500;

    public function __construct(
        private readonly CompensationOutput $compensation,
        private readonly StructureFormulas $formulas,
        private readonly FormulaEngine $engine,
        private readonly ComplianceRules $rules,
        private readonly RequiredRules $requiredRules,
        private readonly StatutoryContexts $contexts,
        private readonly PayCycle $cycle,
        private readonly PayrollRuns $runs,
        private readonly AttendanceOutput $attendance,
        private readonly SettingsRepository $settings,
        private readonly AuditRecorder $audit,
    ) {}

    /** Lifecycle states counted with "active employees only": payroll-eligible and still employed (not exited). */
    public static function activeStates(): array
    {
        return array_values(array_map(fn (LifecycleState $s) => $s->value, array_filter(LifecycleState::cases(), fn (LifecycleState $s) => $s->isPayrollEligible() && $s->isEmployed())));
    }

    /**
     * Every check for one company (or every company) and its current pay month, or the pay month named as [year, month].
     *
     * State per check: `ok` (ran, nothing found), `attention` (ran, see the rows), `no_rule` (a threshold check with no
     * verified rule: it did not run) or `not_run` (nothing to compare with, e.g. no finalized payroll last month).
     *
     * @return array{months: list<array{company: string, label: string, dates: string}>, notes: list<string>, checks: array<string, array{key: string, label: string, description: string, state: string, count: ?int, notes: list<string>, columns: array<string, string>, rows: list<array<string, mixed>>}>}
     */
    public function evaluate(?int $companyId = null, bool $activeOnly = true, bool $withAmounts = false, ?CarbonInterface $today = null, ?array $payMonth = null): array
    {
        $today = CarbonImmutable::parse($today ?? today())->startOfDay();
        $checks = [];
        foreach (self::CHECKS as $key => [$label, $description]) {
            $checks[$key] = ['key' => $key, 'label' => $label, 'description' => $description, 'state' => 'ok', 'count' => 0, 'notes' => [], 'columns' => self::columns($key, $withAmounts), 'rows' => [], 'ran' => false, 'skipped' => 0];
        }
        $months = [];
        $notes = [];
        $latestEnd = null;

        $companies = Company::query()->when($companyId !== null, fn ($q) => $q->whereKey($companyId))->orderBy('name')->get();
        $this->formulas->rememberCatalogue();
        try {
            return $this->evaluateCompanies($companies, $checks, $notes, $months, $latestEnd, $activeOnly, $withAmounts, $today, $payMonth);
        } finally {
            $this->formulas->rememberCatalogue(false);
            [$this->payroll, $this->statutoryContexts, $this->batches, $this->batchOf] = [[], [], [], []];
        }
    }

    /** @param  Collection<int, Company>  $companies */
    private function evaluateCompanies(Collection $companies, array $checks, array $notes, array $months, ?CarbonInterface $latestEnd, bool $activeOnly, bool $withAmounts, CarbonInterface $today, ?array $payMonth): array
    {
        foreach ($companies as $company) {
            try {
                // Streamline S2: the run's own pay month when one is named (the guided run checks the month it runs),
                // else the month holding today.
                if ($payMonth !== null) {
                    [$year, $month] = [(int) $payMonth[0], (int) $payMonth[1]];
                    [$start, $end] = $this->bounds((int) $company->id, $year, $month);
                } else {
                    [$year, $month, $start, $end] = $this->month((int) $company->id, $today);
                }
            } catch (RuntimeException $e) {
                $notes[] = $company->name.': '.$e->getMessage();

                continue;
            }
            $months[] = ['company' => $company->name, 'label' => Carbon::create($year, $month, 1)->format('M Y'), 'dates' => $start->format('j M').' – '.$end->format('j M Y')];
            // HROne parity TX-3: with attendance month close in use, a month whose attendance is still open is a note (never a block).
            if (($notice = app(AttendanceMonthNotice::class)->forMonth((int) $company->id, $year, $month, $company->name)) !== null) {
                $notes[] = $notice;
            }
            $latestEnd = $latestEnd === null || $end->gt($latestEnd) ? $end : $latestEnd;

            $employees = $this->population((int) $company->id, $start, $end, $activeOnly)->with(['person', 'statutoryDetail'])->orderBy('employee_code')->get();
            $this->lastMonth($checks, $company, $year, $month, $activeOnly);
            $this->thresholdRules($checks, $end);
            if ($employees->isEmpty()) {
                continue;
            }
            $period = $this->periodFor($company, $year, $month, $start, $end);
            // Remediation I.8: what is read per person is read per batch of this population (context(), payrollFor()).
            [$this->batches, $this->batchOf, $this->statutoryContexts, $this->payroll] = [$employees->chunk(self::BATCH)->values()->all(), [], [], []];
            foreach ($this->batches as $i => $batch) {
                foreach ($batch as $employee) {
                    $this->batchOf[(int) $employee->id] = $i;
                }
            }
            $this->attendanceChecks($checks, $company, $employees, $start, $end, $today);
            $this->noShiftCheck($checks, $company, $employees, $start, $end);
            $this->employmentDataChecks($checks, $company, $employees, $end);
            $this->statutoryChecks($checks, $company, $employees, $period);
            $this->compensationChecks($checks, $company, $employees, $period, $withAmounts);
            $this->specialStates($checks, $company, $employees, $start, $end);
        }

        $this->statutorySetup($checks, $latestEnd ?? $today);

        foreach ($checks as $key => $check) {
            $count = count($check['rows']);
            $state = match (true) {
                $count > 0 => 'attention',
                ! $check['ran'] && isset(self::RULES[$key]) => 'no_rule',
                ! $check['ran'] && in_array($key, ['salary_unprocessed', 'attendance_unprocessed', 'no_shift'], true) => 'not_run',
                default => 'ok',
            };
            if ($check['skipped'] > 0) {
                $check['notes'][] = $check['skipped'].' '.($check['skipped'] === 1 ? 'employee was' : 'employees were').' not checked: '.match ($key) {
                    'minimum_wage' => 'no verified minimum wage (MIN_WAGE with a monthly minimum) for their state.',
                    'esi_ceiling', 'wage_share' => 'no verified rule for their company\'s pay month.',
                    default => 'nothing to compare with.',
                };
            }
            $checks[$key] = ['state' => $state, 'count' => in_array($state, ['no_rule', 'not_run'], true) ? null : $count, 'notes' => array_values(array_unique($check['notes']))] + array_diff_key($check, ['ran' => true, 'skipped' => true]);
        }

        return ['months' => $months, 'notes' => $notes, 'checks' => $checks];
    }

    /**
     * One check's list as CSV, audited as a payroll export (the identifiers are never in it, only whether they are missing).
     */
    public function csv(string $check, User $actor, ?int $companyId = null, bool $activeOnly = true, bool $withAmounts = false): string
    {
        if (! array_key_exists($check, self::CHECKS)) {
            throw new RuntimeException('Unknown readiness check.');
        }
        $result = IndianNumber::forDownload(fn () => $this->evaluate($companyId, $activeOnly, $withAmounts))['checks'][$check];
        $out = fopen('php://temp', 'w+');
        fputcsv($out, array_values($result['columns']));
        foreach ($result['rows'] as $row) {
            fputcsv($out, array_map(fn (string $column) => self::cell($row[$column] ?? null), array_keys($result['columns'])));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        $this->audit->record(AuditAction::Export, 'payroll', null, [], null, actor: $actor, entityLabel: 'Payroll readiness: '.self::CHECKS[$check][0], metadata: [
            'export' => 'payroll_readiness', 'check' => $check, 'rows' => count($result['rows']), 'company_id' => $companyId, 'active_only' => $activeOnly, 'amounts' => $withAmounts,
        ]);

        return $csv;
    }

    /** @return array<string, string> column key => heading of a check's list */
    public static function columns(string $check, bool $withAmounts = false): array
    {
        if ($check === 'statutory_setup') {
            return ['rule' => 'Statutory rule', 'state' => 'State', 'status' => 'Status', 'establishments' => 'Establishments'];
        }
        $base = ['employee_code' => 'Employee code', 'name' => 'Employee', 'company' => 'Company', 'detail' => 'Why'];

        return $base + match ($check) {
            'wage_share' => ['wage_share' => 'Wage share (%)', 'threshold' => 'Minimum (%)'],
            'minimum_wage' => ($withAmounts ? ['wages' => 'Monthly wages'] : []) + ['threshold' => 'Minimum wage', 'state' => 'State'],
            'esi_ceiling' => ($withAmounts ? ['wages' => 'ESI wages'] : []) + ['threshold' => 'ESI ceiling'],
            'unbalanced_ctc' => $withAmounts ? ['breakup' => 'Breakup a month', 'ctc' => 'CTC a month'] : [],
            'attendance_unprocessed' => ['days' => 'Days without attendance'],
            'no_shift' => ['days' => 'Days', 'dates' => 'Dates'],
            'employment_data' => ['missing' => 'Missing'],
            'blank_formula_variables' => ['variables' => 'Blank values formulas read'],
            default => [],
        };
    }

    // --- Months and population ------------------------------------------------------------------------------------

    /**
     * The pay month holding the date for a company: its fixed period's dates when a run exists, else the pay cycle's
     * (never creates a period).
     *
     * @return array{0: int, 1: int, 2: CarbonImmutable, 3: CarbonImmutable}
     */
    private function month(int $companyId, CarbonInterface $date): array
    {
        [$year, $month] = $this->cycle->monthContaining($companyId, $date);
        [$start, $end] = $this->bounds($companyId, $year, $month);

        return [$year, $month, $start, $end];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function bounds(int $companyId, int $year, int $month): array
    {
        $period = PayrollPeriod::query()->where('company_id', $companyId)->where('year', $year)->where('month', $month)->first();
        if ($period?->isFixed()) {
            return [CarbonImmutable::parse($period->start_date)->startOfDay(), CarbonImmutable::parse($period->end_date)->startOfDay()];
        }

        return $this->cycle->bounds($companyId, $year, $month);
    }

    private function periodFor(Company $company, int $year, int $month, CarbonInterface $start, CarbonInterface $end): PayrollPeriod
    {
        // An unsaved stand-in when the month has no period row yet: the statutory context only reads its company and dates.
        return PayrollPeriod::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->first()
            ?? new PayrollPeriod(['company_id' => $company->id, 'year' => $year, 'month' => $month, 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'status' => 'open']);
    }

    private function population(int $companyId, CarbonInterface $start, CarbonInterface $end, bool $activeOnly)
    {
        return $this->runs->populationIn($companyId, $start, $end)
            ->when($activeOnly, fn ($q) => $q->whereIn('lifecycle_state', self::activeStates()));
    }

    /** @return array<string, mixed> */
    private static function employeeRow(Employee $employee, Company $company, string $detail, array $extra = []): array
    {
        return ['employee_id' => (int) $employee->id, 'employee_code' => (string) $employee->employee_code, 'name' => (string) ($employee->person?->display_name ?? ''), 'company' => (string) $company->name, 'detail' => $detail] + $extra;
    }

    // --- Checks ---------------------------------------------------------------------------------------------------

    /** Employees in last month's population without an entry in that month's finalized (or paid) run. */
    private function lastMonth(array &$checks, Company $company, int $year, int $month, bool $activeOnly): void
    {
        $previous = Carbon::create($year, $month, 1)->subMonthNoOverflow();
        $period = PayrollPeriod::query()->where('company_id', $company->id)->where('year', $previous->year)->where('month', $previous->month)->first();
        $runIds = $period === null ? [] : PayrollRun::query()->where('payroll_period_id', $period->id)->whereIn('status', ['finalized', 'paid'])->pluck('id')->all();
        if ($runIds === []) {
            $checks['salary_unprocessed']['notes'][] = $company->name.': no finalized payroll for '.$previous->format('M Y').' to compare with.';

            return;
        }
        $checks['salary_unprocessed']['ran'] = true;
        $start = CarbonImmutable::parse($period->start_date)->startOfDay();
        $end = CarbonImmutable::parse($period->end_date)->startOfDay();
        $missed = $this->population((int) $company->id, $start, $end, $activeOnly)
            ->whereDoesntHave('payrollEntries', fn ($q) => $q->whereIn('payroll_run_id', $runIds))
            ->with('person')->orderBy('employee_code')->get();
        foreach ($missed as $employee) {
            $checks['salary_unprocessed']['rows'][] = self::employeeRow($employee, $company, 'Not in the finalized payroll of '.$previous->format('M Y'));
        }
    }

    /** Days of the pay month so far (up to yesterday, inside the employee's joining and exit) without processed attendance. */
    private function attendanceChecks(array &$checks, Company $company, Collection $employees, CarbonInterface $start, CarbonInterface $end, CarbonInterface $today): void
    {
        $until = CarbonImmutable::parse($end)->min(CarbonImmutable::parse($today)->subDay());
        if ($until->lt($start)) {
            $checks['attendance_unprocessed']['notes'][] = $company->name.': the pay month has not started yet.';

            return;
        }
        $checks['attendance_unprocessed']['ran'] = true;
        if (! (bool) $this->settings->get('payroll.lop_from_attendance', true)) {
            $checks['attendance_unprocessed']['notes'][] = 'Payroll does not take loss of pay from attendance in this organisation, so missing days do not change pay.';
        }
        $processed = $this->attendance->processedDates($employees->pluck('id')->all(), $start, $until);
        foreach ($employees as $employee) {
            $from = CarbonImmutable::parse($start)->max($employee->joining_date ? CarbonImmutable::parse($employee->joining_date)->startOfDay() : $start);
            $to = $until->min($employee->exit_date ? CarbonImmutable::parse($employee->exit_date)->startOfDay() : $until);
            if ($to->lt($from)) {
                continue;
            }
            $have = array_filter($processed[(int) $employee->id] ?? [], fn (string $d) => $d >= $from->toDateString() && $d <= $to->toDateString());
            $missing = (int) $from->diffInDays($to) + 1 - count($have);
            if ($missing > 0) {
                $checks['attendance_unprocessed']['rows'][] = self::employeeRow($employee, $company, $missing.' of '.((int) $from->diffInDays($to) + 1).' days up to '.$to->format('j M').' have no processed attendance', ['days' => $missing]);
            }
        }
    }

    /**
     * Master-relationships R1: days recorded absent only because no work schedule, roster or shift applied. Payroll takes
     * loss of pay for absent days, so the run's checklist blocks on them (PayrollRunChecklist `no_shift`), per person with
     * the dates and what to do. Where payroll takes no loss of pay from attendance the check does not run.
     */
    /**
     * Master relationships R2: the position data payroll and leave depend on. Employment data the requirements policy
     * asks for (blocking only for a rule on Block); statutory establishment from the head office (companies with more
     * than one); formulas reading blank position values; no leave policy (when the organisation uses them).
     */
    private function employmentDataChecks(array &$checks, Company $company, Collection $employees, CarbonInterface $end): void
    {
        $byId = $employees->keyBy('id');
        foreach (app(PositionRequirements::class)->assessMany($employees, $end) as $employeeId => $result) {
            $checks['employment_data']['ran'] = true;
            $missing = array_values(array_filter($result->problems, fn (RequirementProblem $p) => $p->rule === EmploymentRequirements::REQUIRED));
            if ($missing === [] || ! isset($byId[$employeeId])) {
                continue;
            }
            $blocks = collect($missing)->contains(fn (RequirementProblem $p) => $p->blocks());
            $checks['employment_data']['blocking'] = ($checks['employment_data']['blocking'] ?? false) || $blocks;
            $fields = implode(', ', array_map(fn (RequirementProblem $p) => EmploymentRequirements::requirableFields()[$p->field] ?? (string) $p->field, $missing));
            $checks['employment_data']['rows'][] = self::employeeRow($byId[$employeeId], $company,
                "Missing {$fields} ({$result->policy}".($blocks ? '; on Block' : '').'). Complete the position, or change the policy.', ['missing' => $fields]);
        }

        if ($company->establishments()->count() > 1) {
            $checks['head_office_fallback']['ran'] = true;
            $establishments = app(EstablishmentAssignments::class);
            foreach ($employees->chunk(self::BATCH) as $batch) {   // one resolution per batch, not per person (I.8)
                $found = $establishments->resolveMany($batch->pluck('id')->all(), $end);
                foreach ($batch as $employee) {
                    $resolved = $found[(int) $employee->id];
                    if ($resolved['source'] === 'company_primary') {
                        $checks['head_office_fallback']['rows'][] = self::employeeRow($employee, $company,
                            'No establishment of their own: PF, ESI, PT and LWF use '.$resolved['establishment']?->name.'. Give their location an establishment, or assign one.');
                    }
                }
            }
        }

        // Through the compensation read contract (Payroll never reads salary assignments or structure versions itself),
        // read per batch of BATCH and let go after it (remediation I.8: bounded queries and memory).
        $read = [];
        foreach ($employees->chunk(self::BATCH) as $batch) {
            $this->primePayroll($batch, $end);
            $this->employeeFormulaVariables($checks, $company, $batch, $end, $read);
            $this->payroll = [];
        }

        if (Policy::query()->where('type', 'leave')->where('status', 'active')->exists()) {
            $checks['no_leave_policy']['ran'] = true;
            $resolver = app(PolicyResolver::class);
            $candidates = $resolver->candidates('leave', $end);
            foreach (app(EmployeeRuleContext::class)->buildMany($employees, $end) as $employeeId => $context) {
                if (isset($byId[$employeeId]) && $resolver->firstMatching($candidates, $context, $end)?->policy?->versionEffectiveOn($end) === null) {
                    $checks['no_leave_policy']['rows'][] = self::employeeRow($byId[$employeeId], $company,
                        'No leave policy applies: leave cannot be applied for and accrual credits nothing. Widen a leave policy\'s rules or add one.');
                }
            }
        }
    }

    /**
     * The position values a structure's formulas read: variable => component codes.
     *
     * @param  Collection<int, CompensationComponentLine>  $lines
     * @return array<string, list<string>>
     */
    private static function positionVariables(Collection $lines): array
    {
        $variables = ['grade', 'level', 'location', 'work_city', 'work_state', 'department', 'designation', 'employment_type', 'employee_category'];
        $out = [];
        foreach ($lines as $line) {
            $formula = (string) $line->component->formulaFor($line->formulaOverride);
            foreach ($variables as $variable) {
                if ($formula !== '' && preg_match('/\\b'.$variable.'\\b/', $formula) === 1) {
                    $out[$variable][] = (string) $line->component->code;
                }
            }
        }

        return array_map(fn (array $codes) => array_values(array_unique($codes)), $out);
    }

    private function noShiftCheck(array &$checks, Company $company, Collection $employees, CarbonInterface $start, CarbonInterface $end): void
    {
        if (! (bool) $this->settings->get('payroll.lop_from_attendance', true)) {
            $checks['no_shift']['notes'][] = 'Payroll does not take loss of pay from attendance in this organisation, so days with no shift do not change pay.';

            return;
        }
        $checks['no_shift']['ran'] = true;
        $days = $this->attendance->noShiftAbsences($employees->pluck('id')->all(), $start, $end);
        if ($days === []) {
            return;
        }
        $affected = $employees->filter(fn (Employee $e) => isset($days[(int) $e->id]))->values();
        // What the schedule says now: a day that has a shift or a weekly off now only needs reprocessing.
        $now = app(ShiftResolver::class)->resolveBetween($affected, $start, $end);
        foreach ($affected as $employee) {
            $dates = $days[(int) $employee->id];
            $answers = $now[(int) $employee->id] ?? [];
            $scheduled = array_values(array_filter($dates, fn (string $d) => ($answers[$d]['shift'] ?? null) !== null || (bool) ($answers[$d]['weekly_off'] ?? false)));
            $count = count($dates);
            $detail = 'No shift on '.$count.' '.($count === 1 ? 'day' : 'days').', recorded absent: '.self::dateRanges($dates).'.'.match (true) {
                count($scheduled) === $count => ' A schedule applies now: reprocess attendance for these dates.',
                $scheduled !== [] => ' A schedule applies now on '.self::dateRanges($scheduled).': reprocess those dates. Assign a work schedule, roster or shift for the rest, then reprocess attendance.',
                default => ' Assign a work schedule, roster or shift, then reprocess attendance for these dates.',
            };
            $checks['no_shift']['rows'][] = self::employeeRow($employee, $company, $detail, ['days' => $count, 'dates' => self::dateRanges($dates)]);
        }
    }

    /**
     * "1–16 Sep, 18–30 Sep", "30 Sep–2 Oct", "17 Sep": consecutive dates as ranges.
     *
     * @param  list<string>  $dates  sorted Y-m-d
     */
    private static function dateRanges(array $dates): string
    {
        $ranges = [];
        foreach ($dates as $date) {
            $day = CarbonImmutable::parse($date);
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1]->addDay()->isSameDay($day)) {
                $ranges[$last][1] = $day;
            } else {
                $ranges[] = [$day, $day];
            }
        }

        return implode(', ', array_map(fn (array $r) => match (true) {
            $r[0]->isSameDay($r[1]) => $r[0]->format('j M'),
            $r[0]->isSameMonth($r[1]) => $r[0]->format('j').'–'.$r[1]->format('j M'),
            default => $r[0]->format('j M').'–'.$r[1]->format('j M'),
        }, $ranges));
    }

    /** Statutory details, PAN, Aadhaar, UAN (PF applies) and ESI IP number (ESI deducted): presence only, tested in SQL. */
    private function statutoryChecks(array &$checks, Company $company, Collection $employees, PayrollPeriod $period): void
    {
        foreach (['statutory_details_missing', 'pan_missing', 'aadhaar_missing', 'uan_missing', 'esi_ip_missing'] as $key) {
            $checks[$key]['ran'] = true;
        }
        // Never decrypted: only whether each identifier column holds a value.
        $details = EmployeeStatutoryDetail::query()->whereIn('employee_id', $employees->pluck('id')->all())->toBase()
            ->selectRaw('employee_id, pan IS NULL AS no_pan, aadhaar_reference IS NULL AS no_aadhaar, uan IS NULL AS no_uan, esic_number IS NULL AS no_esic, pf_applicable')
            ->get()->keyBy(fn ($row) => (int) $row->employee_id);

        $noEsic = [];
        foreach ($employees as $employee) {
            $detail = $details->get((int) $employee->id);
            if ($detail === null) {
                $checks['statutory_details_missing']['rows'][] = self::employeeRow($employee, $company, 'No statutory details recorded');
            }
            if ($detail === null || (bool) $detail->no_pan) {
                $checks['pan_missing']['rows'][] = self::employeeRow($employee, $company, 'No PAN on file');
            }
            if ($detail === null || (bool) $detail->no_aadhaar) {
                $checks['aadhaar_missing']['rows'][] = self::employeeRow($employee, $company, 'No Aadhaar reference on file');
            }
            $pfChosen = $detail === null || $detail->pf_applicable === null || (bool) $detail->pf_applicable;
            if (($detail === null || (bool) $detail->no_uan) && $pfChosen && $this->context($employee, $period)->applies('EPF')) {
                $checks['uan_missing']['rows'][] = self::employeeRow($employee, $company, 'PF applies; no UAN on file');
            }
            if ($detail === null || (bool) $detail->no_esic) {
                $noEsic[(int) $employee->id] = $employee;
            }
        }

        // ESI deducted in the employee's latest calculated payroll (any run status: entries exist only once calculated).
        if ($noEsic !== []) {
            $latest = PayrollEntry::query()->whereIn('employee_id', array_keys($noEsic))->toBase()->selectRaw('employee_id, MAX(id) AS id')->groupBy('employee_id')->pluck('id', 'employee_id');
            $withEsi = $latest->isEmpty() ? [] : PayrollEntryLine::query()->whereIn('payroll_entry_id', $latest->values()->all())->where('code', 'ESI_EE')->where('amount', '>', 0)->pluck('payroll_entry_id')->all();
            foreach ($latest as $employeeId => $entryId) {
                if (in_array((int) $entryId, array_map('intval', $withEsi), true)) {
                    $checks['esi_ip_missing']['rows'][] = self::employeeRow($noEsic[(int) $employeeId], $company, 'ESI deducted in the latest payroll; no ESI IP number on file');
                }
            }
        }
    }

    /**
     * Salary structure missing, and the breakup checks: breakup against the CTC, wage share, minimum wage, ESI ceiling —
     * each threshold only from a verified rule version.
     */
    private function compensationChecks(array &$checks, Company $company, Collection $employees, PayrollPeriod $period, bool $withAmounts): void
    {
        $end = CarbonImmutable::parse($period->end_date)->startOfDay();
        $checks['structure_missing']['ran'] = true;
        $checks['unbalanced_ctc']['ran'] = true;

        // The date each employee's compensation is read on: the pay month's end, or the last working day inside it.
        $on = fn (Employee $e) => $e->exit_date && CarbonImmutable::parse($e->exit_date)->lt($end) ? CarbonImmutable::parse($e->exit_date)->startOfDay() : $end;
        $coveredAtEnd = array_flip(array_map('intval', $this->compensation->coveredEmployeeIds($end)->whereIn('employee_id', $employees->pluck('id')->all())->pluck('employee_id')->all()));
        // People leaving inside the month are read on their last day: one read per such day, not per person (I.8).
        $coveredOn = [];
        foreach ($employees->groupBy(fn (Employee $e) => $on($e)->toDateString()) as $day => $group) {
            if ($day === $end->toDateString()) {
                continue;
            }
            $coveredOn[$day] = array_flip(array_map('intval', $this->compensation->coveredEmployeeIds($day)->whereIn('employee_id', $group->pluck('id')->all())->pluck('employee_id')->all()));
        }

        $wageRule = $this->verifiedThreshold('wage_share', $end);
        $esiRule = $this->verifiedThreshold('esi_ceiling', $end);
        $minimumWageAnywhere = $this->minimumWageAnywhere();
        $classes = (array) config('humiq.payroll.guardrails.wage_share.classifications', ['basic', 'da']);

        // Per batch: the statutory contexts and the compensation on each person's date, read together, let go after it (I.8).
        foreach ($employees->chunk(self::BATCH) as $batch) {
            $this->payroll = [];
            foreach ($batch->groupBy(fn (Employee $e) => $on($e)->toDateString()) as $day => $group) {
                $this->primePayroll($group, CarbonImmutable::parse($day));
            }
            $this->compensationBatch($checks, $company, $batch, $period, $withAmounts, $on, $end, $coveredAtEnd, $coveredOn, $wageRule, $esiRule, $minimumWageAnywhere, $classes);
        }
        $this->payroll = [];
    }

    /**
     * The compensation checks of one batch (compensationChecks).
     *
     * @param  Collection<int, Employee>  $batch
     */
    private function compensationBatch(array &$checks, Company $company, Collection $batch, PayrollPeriod $period, bool $withAmounts, \Closure $on, CarbonInterface $end,
        array $coveredAtEnd, array $coveredOn, ?ComplianceRule $wageRule, ?ComplianceRule $esiRule, bool $minimumWageAnywhere, array $classes): void
    {
        foreach ($batch as $employee) {
            $date = $on($employee);
            $covered = $date->eq($end) ? isset($coveredAtEnd[(int) $employee->id]) : isset($coveredOn[$date->toDateString()][(int) $employee->id]);
            if (! $covered) {
                $checks['structure_missing']['rows'][] = self::employeeRow($employee, $company, 'No approved compensation in force on '.$date->format('j M Y'));

                continue;
            }

            $breakup = $this->breakup($employee, $date, $this->context($employee, $period));
            if ($breakup['error'] !== null) {
                $checks['unbalanced_ctc']['rows'][] = self::employeeRow($employee, $company, $breakup['error']);

                continue;
            }
            if ($breakup['ctc_mode'] !== 'components' && abs($breakup['difference']) >= 1) {
                $checks['unbalanced_ctc']['rows'][] = self::employeeRow($employee, $company, $breakup['difference'] > 0 ? 'The breakup comes to less than the CTC' : 'The breakup comes to more than the CTC',
                    $withAmounts ? ['breakup' => $breakup['breakup'], 'ctc' => $breakup['ctc_monthly']] : []);
            }

            // Wage share: basic + DA as a share of gross, against the verified minimum share.
            $wages = $breakup['sum'](fn (SalaryComponent $c) => $c->isEarning() && in_array($c->classification, $classes, true));
            if ($wageRule !== null && $breakup['gross'] > 0) {
                $share = round($wages / $breakup['gross'] * 100, 1);
                $minimum = (float) $wageRule->param(self::RULES['wage_share'][1]);
                if ($share < $minimum) {
                    $checks['wage_share']['rows'][] = self::employeeRow($employee, $company, 'Basic and DA are '.$share.'% of gross pay ('.$wageRule->label().')', ['wage_share' => $share, 'threshold' => $minimum]);
                }
            }

            $detail = $employee->statutoryDetail;
            // Minimum wage: the employee's state's verified rule with one monthly figure (a rule by skill category or zone
            // needs those on the employee first, BP-15); otherwise the employee is not checked.
            if ($minimumWageAnywhere) {
                $context = $this->context($employee, $period);
                $state = $context->establishment?->state ?? $context->ptState;
                $rule = $state ? $this->verifiedThreshold('minimum_wage', $date, $state) : null;
                if ($rule === null) {
                    $checks['minimum_wage']['skipped']++;
                } else {
                    $checks['minimum_wage']['ran'] = true;
                    $minimum = (float) $rule->param(self::RULES['minimum_wage'][1]);
                    if ($wages < $minimum) {
                        $checks['minimum_wage']['rows'][] = self::employeeRow($employee, $company, 'Monthly wages are below the minimum wage of '.$state.' ('.$rule->label().')',
                            ($withAmounts ? ['wages' => round($wages, 2)] : []) + ['threshold' => $minimum, 'state' => $state]);
                    }
                }
            }

            // ESI ceiling: ESI marked for the employee, the ESI wages of the breakup above the verified ceiling.
            $esiChosen = $detail === null || $detail->esic_applicable === null || (bool) $detail->esic_applicable;
            if ($esiRule !== null && $esiChosen && $this->context($employee, $period)->applies('ESI')) {
                $ceiling = (float) $esiRule->param(self::RULES['esi_ceiling'][1]);
                $esiWages = $breakup['sum'](fn (SalaryComponent $c) => $c->isEarning() && (bool) ($c->esi_eligibility_wages ?? $c->esi_applicable));
                if ($esiWages > $ceiling) {
                    $checks['esi_ceiling']['rows'][] = self::employeeRow($employee, $company, 'ESI is marked but the ESI wages are above the ceiling ('.$esiRule->label().')',
                        ($withAmounts ? ['wages' => round($esiWages, 2)] : []) + ['threshold' => $ceiling]);
                }
            }
        }
    }

    /** Whether the threshold checks have a verified rule for the pay month (said even when nobody is in the population). */
    private function thresholdRules(array &$checks, CarbonInterface $end): void
    {
        foreach (['wage_share' => 'No verified wage rule (WAGES with a minimum wage share)', 'esi_ceiling' => 'No verified ESI rule with a wage ceiling'] as $check => $missing) {
            if ($this->verifiedThreshold($check, $end) !== null) {
                $checks[$check]['ran'] = true;
            } else {
                $checks[$check]['notes'][] = $missing.' for '.$end->format('M Y').': the check does not run.';
            }
        }
        if (! $this->minimumWageAnywhere()) {
            $checks['minimum_wage']['notes'][] = 'No verified minimum wage rule (MIN_WAGE) exists yet: the check does not run.';
        }
    }

    /** Any verified, active MIN_WAGE version at all (before resolving each employee's state). */
    private function minimumWageAnywhere(): bool
    {
        return $this->verified['MIN_WAGE|any'] ??= ComplianceRule::query()->where('code', self::RULES['minimum_wage'][0])->where('status', ComplianceRule::ACTIVE)
            ->where('verification_status', ComplianceRule::VERIFIED)->exists();
    }

    /** Notice period or a pending resignation, suspended, on long leave, or leaving within the pay month. */
    private function specialStates(array &$checks, Company $company, Collection $employees, CarbonInterface $start, CarbonInterface $end): void
    {
        $checks['special_states']['ran'] = true;
        $openExit = array_flip(array_map('intval', ExitCase::query()->whereIn('employee_id', $employees->pluck('id')->all())->whereIn('status', ExitCase::OPEN)->pluck('employee_id')->all()));
        foreach ($employees as $employee) {
            $state = $employee->lifecycle_state instanceof LifecycleState ? $employee->lifecycle_state : LifecycleState::tryFrom((string) $employee->lifecycle_state);
            $reasons = array_values(array_filter([
                $state === LifecycleState::NoticePeriod ? 'Serving notice' : (isset($openExit[(int) $employee->id]) ? 'Resignation or exit pending' : null),
                $state === LifecycleState::Suspended ? 'Suspended' : null,
                $state === LifecycleState::OnLeave ? 'On long leave' : null,
                $state === LifecycleState::Exited ? 'Exited' : null,
                $employee->exit_date && CarbonImmutable::parse($employee->exit_date)->betweenIncluded(CarbonImmutable::parse($start), CarbonImmutable::parse($end))
                    ? 'Last working day '.CarbonImmutable::parse($employee->exit_date)->format('j M Y') : null,
            ]));
            if ($reasons !== []) {
                $checks['special_states']['rows'][] = self::employeeRow($employee, $company, implode(' · ', $reasons));
            }
        }
    }

    /** The statutory rules the tenant's establishments need on the date that are not VERIFIED (missing, draft, in review, notice open). */
    private function statutorySetup(array &$checks, CarbonInterface $on): void
    {
        $checks['statutory_setup']['ran'] = true;
        $required = $this->requiredRules->on($on);
        if ($required->isEmpty()) {
            $checks['statutory_setup']['notes'][] = 'No active establishment has statutory settings yet, so no rule is required.';
        }
        foreach ($required as $need) {
            if ($need['status'] === ComplianceRule::VERIFIED) {
                continue;
            }
            $checks['statutory_setup']['rows'][] = [
                'rule' => $need['rule']?->label() ?? $need['statute'], 'state' => (string) ($need['state'] ?? '—'),
                'status' => match ($need['status']) {
                    'missing' => 'No rule', 'notice_open' => 'Regulatory notice open'.($need['notice'] ? ': '.$need['notice'] : ''), default => ucfirst((string) $need['status']),
                },
                'establishments' => implode(', ', $need['establishments']),
            ];
        }
        if (! ComplianceRules::enforced()) {
            $checks['statutory_setup']['notes'][] = 'Enforcement of verified rules is off in this environment.';
        }
    }

    // --- Helpers --------------------------------------------------------------------------------------------------

    /** A VERIFIED, intact rule version in force with no open notice, whose parameter is a number; else null (no fallback). */
    private function verifiedThreshold(string $check, CarbonInterface $on, ?string $state = null): ?ComplianceRule
    {
        [$code, $parameter] = self::RULES[$check];
        $key = $code.'|'.$state.'|'.$on->toDateString();
        if (! array_key_exists($key, $this->verified)) {
            $rule = $this->rules->resolve($code, $on, $state);
            $usable = $rule !== null && $rule->isVerified() && $rule->checksumIntact() && $this->rules->pendingNotice($rule, $on) === null
                && is_numeric($rule->param($parameter)) && (float) $rule->param($parameter) > 0;
            $this->verified[$key] = $usable ? $rule : null;
        }

        return $this->verified[$key];
    }

    /** Employee → establishment (on the pay month's end) → state and the statutes that apply there, as payroll resolves it. */
    private function context(Employee $employee, PayrollPeriod $period): StatutoryContext
    {
        $id = (int) $employee->id;
        // The first time a person of a batch is asked about, the whole batch is resolved (one batch kept at a time).
        if (! isset($this->statutoryContexts[$id]) && isset($this->batchOf[$id])) {
            $this->statutoryContexts = $this->contexts->forMany($this->batches[$this->batchOf[$id]], $period);
        }

        return $this->statutoryContexts[$id] ?? $this->contexts->for($employee, $period);
    }

    /**
     * Formulas reading position values the employee has blank, for one batch whose compensation is read (payrollFor).
     *
     * @param  Collection<int, Employee>  $batch
     * @param  array<string, array<string, list<string>>>  $read  the variables each structure version reads, kept across batches
     */
    private function employeeFormulaVariables(array &$checks, Company $company, Collection $batch, CarbonInterface $end, array &$read): void
    {
        foreach ($batch as $employee) {
            $segment = $this->payrollFor($employee, $end, $end)->last();
            if ($segment === null) {
                continue;
            }
            // Per structure version and the employee's own formula overrides (they change what the formulas read).
            $key = ($segment->compensation->structureVersionId ?? 's'.$segment->compensation->structureId).'#'
                .md5((string) json_encode($segment->components->map(fn (CompensationComponentLine $line) => $line->formulaOverride)->values()->all()));
            $variables = $read[$key] ??= self::positionVariables($segment->components);
            if ($variables === []) {
                continue;
            }
            $checks['blank_formula_variables']['ran'] = true;
            $values = FormulaVariables::employeeAttributes($employee, $end);
            $blank = array_filter($variables, fn (array $codes, string $variable) => ($values[$variable] ?? '') === '', ARRAY_FILTER_USE_BOTH);
            if ($blank !== []) {
                $list = implode('; ', array_map(fn (string $variable, array $codes) => $variable.' ('.implode(', ', $codes).')', array_keys($blank), $blank));
                $checks['blank_formula_variables']['rows'][] = self::employeeRow($employee, $company,
                    "Formulas read {$list} and the employee has none: if, in and slab take their other branch. Set it on the position.", ['variables' => implode(', ', array_keys($blank))]);
            }
        }
    }

    /** @param  Collection<int, Employee>  $batch */
    private function primePayroll(Collection $batch, CarbonInterface $on): void
    {
        $day = $on->toDateString();
        foreach ($this->compensation->forPayrollMany($batch, $on, $on) as $id => $compensation) {
            $this->payroll["{$id}#{$day}#{$day}"] = $compensation;
        }
    }

    /** The employee's compensation for a window: from the batch read when there is one, else read now. */
    private function payrollFor(Employee $employee, CarbonInterface $from, CarbonInterface $to): PayrollCompensation
    {
        return $this->payroll[$employee->id.'#'.$from->toDateString().'#'.$to->toDateString()] ?? $this->compensation->forPayroll($employee, $from, $to);
    }

    /**
     * The monthly breakup of the employee's approved compensation on the date, with the structure's own formulas (as the
     * salary annexure works it out).
     *
     * @return array{error: ?string, ctc_mode: string, difference: float, breakup: float, ctc_monthly: float, gross: float, sum: \Closure(\Closure(SalaryComponent): bool): float}
     */
    private function breakup(Employee $employee, CarbonInterface $on, StatutoryContext $context): array
    {
        $none = fn (string $error) => ['error' => $error, 'ctc_mode' => 'ctc', 'difference' => 0.0, 'breakup' => 0.0, 'ctc_monthly' => 0.0, 'gross' => 0.0, 'sum' => fn () => 0.0];
        $segment = $this->payrollFor($employee, $on, $on)->last();
        if (! $segment instanceof CompensationSegment || $segment->components->isEmpty()) {
            return $none('The salary structure has no approved components on '.Carbon::parse($on)->format('j M Y'));
        }
        $lines = $segment->components->map(fn (CompensationComponentLine $line) => ['component' => $line->component, 'formula_override' => $line->formulaOverride, 'sort_order' => $line->sortOrder])->all();
        try {
            $preview = $this->formulas->preview($lines, $segment->parameters, [
                'ctc_annual' => $segment->compensation->ctcAnnual, 'variable_target_annual' => $segment->compensation->variableTargetAnnual,
                'values' => $segment->compensation->componentValues, 'ctc_mode' => $segment->ctcMode,
                'attributes' => $this->usesAttributes($segment) ? FormulaVariables::employeeAttributes($employee, $on) : [],
                'days' => 30, 'pf_restrict_to_ceiling' => true, 'on' => $on,
            ] + $segment->ctcChoices() + StructureFormulas::statutoryInputs($employee, $on, $context));
        } catch (Throwable $e) {
            return $none('The breakup cannot be worked out: '.$e->getMessage());
        }
        if ($preview['errors'] !== []) {
            return $none('The breakup cannot be worked out: '.$preview['errors'][0]);
        }
        $byCode = $segment->components->mapWithKeys(fn (CompensationComponentLine $line) => [$line->component->code => $line->component]);
        $rows = collect($preview['rows'])->filter(fn (array $r) => $r['monthly'] !== null && $byCode->has($r['code']));
        $sum = fn (\Closure $where) => round((float) $rows->filter(fn (array $r) => $where($byCode[$r['code']]))->sum('monthly'), 2);

        return [
            'error' => null, 'ctc_mode' => $segment->ctcMode, 'difference' => (float) $preview['totals']['difference'], 'breakup' => (float) $preview['totals']['breakup'],
            'ctc_monthly' => (float) $preview['totals']['ctc_monthly'], 'gross' => (float) $preview['totals']['gross'], 'sum' => $sum,
        ];
    }

    /** Whether any formula of the structure version reads employee attributes (grade, location …): only then are they loaded. */
    private function usesAttributes(CompensationSegment $segment): bool
    {
        $key = (int) ($segment->compensation->structureVersionId ?? 0);

        return $this->needsAttributes[$key] ??= $segment->components->contains(function (CompensationComponentLine $line) {
            $formula = $line->component->formulaFor($line->formulaOverride);
            if ($formula === null) {
                return false;
            }
            try {
                return array_intersect($this->engine->variablesIn($formula), array_keys(FormulaVariables::EMPLOYEE)) !== [];
            } catch (Throwable) {
                return true;
            }
        });
    }

    private static function cell(mixed $value): string
    {
        $text = is_float($value) ? number_format($value, 2, '.', '') : (string) ($value ?? '');

        // Spreadsheet formula injection: a cell starting with = + - @ is read as text.
        return SpreadsheetCell::guard($text);
    }
}
