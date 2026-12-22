<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Attendance\Services\AttendanceOutput;
use App\Domain\Attendance\Support\AttendanceDay;
use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Support\CompensationSegment;
use App\Domain\Compensation\Support\PayrollCompensation;
use App\Domain\Compliance\Services\StatutoryEngine;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeeStatutoryDetail;
use App\Domain\Leave\Services\LeaveOutput;
use App\Domain\Payroll\Inputs\PayrollInputs;
use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\FormulaVariables;
use App\Domain\Payroll\Support\WholeRupees;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Payroll calculation engine (Phase 4). Deterministic pipeline for one employee and one period:
 *
 *   eligibility window (joining / exit) → salary segments (every approved compensation in force in
 *   the period, read through the Compensation contract, so mid-month revisions are split) → loss of pay from AttendanceOutput (absent days, half days)
 *   and LeaveOutput (unpaid leave dates) + manual LOP → proration with an explicit divisor →
 *   earnings per segment → approved adjustments → statutory (compliance rules) → net → exceptions.
 *
 * It never recalculates attendance or leave and never reads or writes compensation tables; it consumes
 * the AttendanceOutput, LeaveOutput and CompensationOutput contracts. Every line keeps
 * its basis (segments, formula, divisor, rule), and the entry keeps the inputs used.
 */
class PayrollCalculator
{
    /**
     * 2.1 = 2.0 + Phase 5 establishment-resolved statutory context recorded on each entry.
     * 2.2 = 2.1 + Phase 7 salary TDS resolved by the payment date (rule, tax year, year-to-date).
     * 2.3 = 2.2 + Phase 11 compensation read through the CompensationOutput contract (approved
     *       compensation only; the contract version and a fingerprint of the compensation used are
     *       recorded, and finalisation refuses an entry whose compensation changed since). Amounts,
     *       proration and statutory treatment are unchanged.
     * 2.4 = 2.3 + formula flexibility: a structure line's formula override applies whatever the
     *       component's calculation method (2.3 ignored it on fixed components); structure parameters,
     *       variable_target_annual and employee values (grade, work_city, years_of_service, …) as
     *       variables; text comparison and the lookup / slab / in / between / clamp / round_to functions;
     *       a division by zero in a branch not taken no longer fails the formula.
     * 2.5 = 2.4 + half days cost half a day's pay: a half_day attendance day is 0.5 LOP, and a day of
     *       half-day leave with nothing in the other half is 0.5 LOP for that half (2.4 paid both in full).
     * 2.6 = 2.5 + all the company pays by law is part of the CTC (owner, 2026-12-20): for months that end on or after
     *       StatutoryEngine::EMPLOYER_IN_CTC_FROM the balancing component gives up the PF administration and EDLI charges,
     *       employer ESI and a twelfth of the year's labour welfare fund too, named in its formula or not (2.5 paid the
     *       charges, the fund and, unless the formula took it out, ESI on top of the CTC). The structure version can have two
     *       of them the other way (owner, 2026-12-21): employer PF and its charges over the CTC, and the statutory bonus in it.
     * 2.7 = 2.6 from April 2026 (owner, 2026-12-22: EMPLOYER_IN_CTC_FROM was December 2026), and the structure version can have
     *       the PF administration and EDLI charges alone over the CTC (`pf_charges_in_ctc`); then nothing comes off for them.
     */
    public const VERSION = 'payroll-2.7';

    public const BLOCKING = ['no_salary', 'no_structure', 'negative_net', 'formula_error', 'invalid_component'];

    public function __construct(
        private readonly CompensationOutput $compensation,
        private readonly FormulaEngine $formulas,
        private readonly StatutoryEngine $statutory,
        private readonly SettingsRepository $settings,
        private readonly AttendanceOutput $attendance,
        private readonly LeaveOutput $leave,
        private readonly StructureFormulas $structures,
    ) {}

    public function calculate(Employee $employee, PayrollPeriod $period): PayrollComputation
    {
        $employee->loadMissing(['person', 'statutoryDetail', 'bankAccounts']);

        // 1. Eligibility window.
        $start = $period->start_date->copy()->startOfDay();
        $end = $period->end_date->copy()->startOfDay();
        if ($employee->joining_date && $employee->joining_date->gt($start)) {
            $start = $employee->joining_date->copy()->startOfDay();
        }
        if ($employee->exit_date && $employee->exit_date->lt($end)) {
            $end = $employee->exit_date->copy()->startOfDay();
        }

        // 2. Salary segments: approved compensation for the period, clipped to the eligibility window.
        $compensation = $this->compensation->forPayroll($employee, $period->start_date, $period->end_date);
        $segments = $end->lt($start) ? collect() : $this->segments($compensation, $start, $end);
        $last = $segments->last();
        $c = new PayrollComputation($employee, $period, $last);
        $c->daysInPeriod = $period->daysInPeriod();

        // 3. Loss of pay from the attendance and leave contracts.
        $days = $this->attendance->forEmployee($employee, $period->start_date, $period->end_date)->keyBy('date');
        $lopByDate = $this->lossOfPay($c, $employee, $days, $start, $end);
        $manualLop = (float) PayrollAdjustment::query()->where('employee_id', $employee->id)->where('payroll_period_id', $period->id)->where('type', 'lop')->approved()->sum('amount');
        // HROne parity TX-4 (owner decision TIM-2 / D-TX2): HR's attendance-side paid-day adjustment of the month, read through
        // the attendance contract as days (fewer paid days = more loss of pay). Null while switched off: nothing changes.
        $attendanceAdjustment = app(AttendancePaidDayBasis::class)->forPeriod($employee, $period);
        $attendanceLop = $attendanceAdjustment !== null ? AttendancePaidDayBasis::lossOfPay($attendanceAdjustment) : 0.0;

        // 4. Divisor.
        [$basis, $divisor] = $this->divisor($c, $days);
        $eligibleUnits = $end->lt($start) ? 0.0 : $this->units($basis, $days, $start, $end);
        $lop = min($eligibleUnits, round(array_sum($lopByDate) + $manualLop, 2));
        if ($attendanceAdjustment !== null) {
            $lop = min($eligibleUnits, max(0.0, round(array_sum($lopByDate) + $manualLop + $attendanceLop, 2)));
        }

        $c->lopDays = round($lop, 2);
        $c->paidDays = round(max(0, $eligibleUnits - $lop), 2);
        $c->inputs = [
            'calculation_version' => self::VERSION,
            'compensation' => ['contract' => $compensation->contractVersion, 'fingerprint' => $compensation->fingerprint],
            'eligible_from' => $start->toDateString(), 'eligible_to' => $end->toDateString(),
            'proration_basis' => $basis, 'divisor' => $divisor, 'eligible_units' => $eligibleUnits,
            'lop_by_date' => $lopByDate, 'manual_lop' => $manualLop,
            'attendance' => ['days_processed' => $days->count(), 'unprocessed_days' => max(0, $c->daysInPeriod - $days->count()), 'approved_overtime_minutes' => (int) $days->sum('approvedOvertimeMinutes'), 'calculation_versions' => $days->pluck('calculationVersion')->filter()->unique()->values()->all()]
                // HCM programme: unpaid hourly leave is recorded; it costs pay only through the shift's short-hours rule.
                + (($unpaidMinutes = (int) $days->sum(fn (AttendanceDay $d) => (int) ($d->adjustments['unpaid_leave_minutes'] ?? 0))) > 0 ? ['unpaid_leave_minutes' => $unpaidMinutes] : []),
            'leave' => $this->leave->forEmployee($employee, $period->start_date, $period->end_date),
            'paid_days' => $c->paidDays, 'lop_days' => $c->lopDays, 'days_in_period' => $c->daysInPeriod,
        ];
        if ($attendanceAdjustment !== null) {
            $c->inputs['attendance_paid_day_adjustment'] = $attendanceAdjustment + ['lop_days' => $attendanceLop];
            if (round($manualLop, 2) != 0.0) {
                $c->exception(AttendancePaidDayBasis::EXCEPTION, AttendancePaidDayBasis::overlapMessage($manualLop, $attendanceAdjustment));
            }
        }

        if ($segments->isEmpty()) {
            $c->exception('no_salary', 'No salary assignment is effective in this period.');

            return $c;
        }

        // 5. Earnings, segment by segment; manual LOP is taken from the last segment. HROne parity TX-4: with an attendance
        //    paid-day adjustment, each segment's loss of pay is worked out up front so the segments add up to the month's.
        $segmentLop = $attendanceAdjustment !== null ? $this->segmentLossOfPay($segments, $lopByDate, $manualLop, $attendanceLop) : null;
        $overtimeMinutes = (int) $days->sum('approvedOvertimeMinutes');
        // Data import DI-35 (previous month overtime, decision D35-2): overtime approved after its day was locked waits as an
        // attendance arrear and is paid with this month's overtime; the lines that pay it settle it. None = as before.
        $overtimeArrears = $this->attendance->overtimeArrears($employee, $period->start_date);
        if ($overtimeArrears['minutes'] !== 0) {
            $overtimeMinutes += $overtimeArrears['minutes'];
            $c->inputs['attendance']['overtime_arrear_minutes'] = $overtimeArrears['minutes'];
        }
        $overtimeUsed = false;
        $attributes = null; // employee values for formulas, read once, on first use
        $perComponent = [];
        $segmentInputs = [];

        foreach ($segments as $i => $segment) {
            /** @var CompensationSegment $segment */
            $pay = $segment->compensation;
            $items = $segment->components->filter(fn ($line) => $line->component->status->value === 'active');

            if ($items->isEmpty()) {
                $c->exception('no_structure', "Salary structure {$pay->structureCode} has no active components.");

                return $c;
            }

            $segLop = array_sum(array_filter($lopByDate, fn ($date) => $date >= $segment->from->toDateString() && $date <= $segment->to->toDateString(), ARRAY_FILTER_USE_KEY));
            if ($i === $segments->count() - 1) {
                $segLop += $manualLop;
            }
            if ($segmentLop !== null) {
                $segLop = $segmentLop[$i];
            }
            $units = $this->units($basis, $days, $segment->from, $segment->to);
            $segPaid = max(0, $units - $segLop);
            $proration = $divisor > 0 ? $segPaid / $divisor : 0.0;
            $segmentInputs[] = ['assignment_id' => $pay->assignmentId, 'structure' => $pay->structureCode, 'ctc_annual' => $pay->ctcAnnual, 'from' => $segment->from->toDateString(), 'to' => $segment->to->toDateString(), 'units' => $units, 'lop' => round($segLop, 2), 'paid_units' => round($segPaid, 2), 'proration' => round($proration, 6)];

            $full = [];
            // Owner, 2026-11-28: two amounts the balancing component depends on are settled on the full-month structure, as the
            // breakup preview shows them (StructureFormulas::preview): employer PF on PF wages under the Labour Codes (from
            // 21 Nov 2025 they include the part of gross above half, which depends on the balancing component), and — when
            // the company keeps gratuity inside CTC — the gratuity provision, taken off the balancing component (found the
            // same way there and here).
            $gratuityApplies = EmployeeStatutoryDetail::gratuityAppliesTo($employee);
            $gratuityInCtc = $gratuityApplies && (bool) ($this->statutory->context($c)->legacy->getAttributes()['gratuity_in_ctc'] ?? false) && $segment->ctcMode !== 'components';
            $pfOnCodeWages = CodeWages::inForce($period->end_date);
            // Owner, 2026-12-07: employer ESI inside CTC (esi_employer) is settled on the full-month structure too.
            $esiInCtc = $items->contains(fn ($line) => str_contains((string) $line->component->formulaFor($line->formulaOverride), 'esi_employer'));
            // 2026-12-10: gross_monthly (CTC less what the employer pays inside it) is read from the settled full month too.
            $usesGross = $items->contains(fn ($line) => str_contains((string) $line->component->formulaFor($line->formulaOverride), 'gross_monthly'));
            // Owner, 2026-12-20: all the company pays by law is part of the CTC: what the balancing component's formula does not
            // take out itself comes off it, as the breakup preview settles it. The lines are still the statutory engine's own
            // (apply), the welfare fund's in its months.
            [$pfApplies, $esiApplies, $lwfState] = [$this->statutory->pfApplies($c), $this->statutory->esiApplies($c), $segment->ctcMode !== 'components' ? $this->statutory->lwfState($c) : null];
            // Owner, 2026-12-21: and the statutory bonus where the structure has it in the CTC (a bonus run pays it, once a year).
            $employerInCtc = $segment->ctcMode !== 'components' && ($segment->bonusInCtc || (StatutoryEngine::employerInCtc($period->end_date) && ($pfApplies || $esiApplies || $lwfState !== null)));
            $segmentLines = $gratuityInCtc || $pfOnCodeWages || $esiInCtc || $usesGross || $employerInCtc ? SalaryProposalPreview::lines($segment) : [];
            $balancing = $gratuityInCtc ? $this->structures->balancingCode($segmentLines) : null;
            $costsGivenBy = $employerInCtc ? $this->structures->employerCostCode($segmentLines) : null;
            $settled = null;
            $settledTotals = function () use (&$settled, &$attributes, $gratuityInCtc, $gratuityApplies, $pfApplies, $esiApplies, $lwfState, $segment, $segmentLines, $employee, $end, $period, $c): array {
                return $settled ??= (array) ($this->structures->preview($segmentLines, $segment->parameters, [
                    'ctc_annual' => $segment->compensation->ctcAnnual, 'variable_target_annual' => $segment->compensation->variableTargetAnnual,
                    'values' => $segment->compensation->componentValues, 'ctc_mode' => $segment->ctcMode,
                    'attributes' => $attributes ??= FormulaVariables::employeeAttributes($employee, $end), 'days' => 30,
                    'pf_applies' => $pfApplies, 'pf_restrict_to_ceiling' => $this->statutory->restrictsPf($c),
                    'esi_applies' => $esiApplies, 'esi_disability' => (bool) $employee->statutoryDetail?->isPersonWithDisability($period->end_date),
                    'esi_relief_from' => $employee->statutoryDetail?->esi_relief_from,
                    'on' => $period->end_date, 'gratuity_in_ctc' => $gratuityInCtc, 'gratuity_applies' => $gratuityApplies, 'lwf_state' => $lwfState,
                ] + $segment->ctcChoices())['totals'] ?? []);
            };
            // AUD-01 (R2): inside CTC the gratuity rate shapes gross pay, so its version is gated and recorded like any rule.
            $gratuityFor = function () use ($gratuityInCtc, $settledTotals, $c, $period): float {
                $amount = $gratuityInCtc ? (float) ($settledTotals()['gratuity'] ?? 0.0) : 0.0;
                if ($amount > 0) {
                    $this->statutory->consultIfAny($c, 'GRATUITY', $period->end_date);
                }

                return $amount;
            };
            // 0 in a formula where the structure has employer PF over the CTC, so nothing comes off for it.
            $pfEmployerFor = fn (): ?float => ! $segment->pfInCtc ? 0.0 : ($pfOnCodeWages ? (float) ($settledTotals()['pf_employer'] ?? 0.0) : null);
            // HROne setup parity BP-2: input components (CTC formula tags) are values on the compensation that formulas
            // read by their lowercase code wherever they sit in the structure; they are never paid. None = as before.
            $inputValues = $items->filter(fn ($line) => $line->component->isInput())
                ->mapWithKeys(fn ($line) => [$line->component->variableName() => $pay->valueFor($line->component->code)])->all();
            $esiEmployerFor = fn (): float => (float) ($settledTotals()['esi_employer'] ?? 0.0);
            $grossFor = function () use ($settledTotals, $gratuityFor, $pay): float {
                $gratuityFor(); // the gratuity rule it is settled on is consulted and recorded, as for gratuity_ctc

                return (float) ($settledTotals()['gross_monthly'] ?? $pay->monthlyCtc());
            };
            $variables = function (string $name) use (&$full, &$attributes, $pay, $segment, $items, $c, $employee, $end, $overtimeMinutes, &$overtimeUsed, $inputValues, $gratuityFor, $pfEmployerFor, $esiEmployerFor, $grossFor) {
                if (str_starts_with($name, 'overtime_')) {
                    $overtimeUsed = true;
                }

                return match (true) {
                    isset($full[$name]) => $full[$name],
                    array_key_exists($name, $inputValues) => $inputValues[$name],
                    $name === 'ctc_annual' => $pay->ctcAnnual,
                    $name === 'ctc_monthly' => $pay->monthlyCtc(),
                    $name === 'gross_monthly' => $grossFor(),
                    $name === 'paid_days' => $c->paidDays,
                    $name === 'lop_days' => $c->lopDays,
                    $name === 'days_in_period' => (float) $c->daysInPeriod,
                    $name === 'overtime_minutes' => (float) $overtimeMinutes,
                    $name === 'overtime_hours' => round($overtimeMinutes / 60, 4),
                    $name === 'pf_employer' => $pfEmployerFor() ?? $this->statutory->estimateEmployerPf($c, array_sum(array_intersect_key($full, array_flip($this->pfVariables($items))))),
                    $name === 'esi_employer' => $esiEmployerFor(),
                    $name === 'gratuity_ctc' => $gratuityFor(),
                    $name === 'variable_target_annual' => (float) ($pay->variableTargetAnnual ?? 0),
                    isset(FormulaVariables::EMPLOYEE[$name]) => ($attributes ??= FormulaVariables::employeeAttributes($employee, $end))[$name],
                    array_key_exists($name, $segment->parameters) => (float) $segment->parameters[$name],
                    default => $pay->hasValueFor($name) ? $pay->valueFor($name) : null,
                };
            };

            foreach ($items as $item) {
                /** @var SalaryComponent $component */
                $component = $item->component;
                if ($component->is_statutory || $component->calculation_method === 'statutory' || ! $component->is_recurring || $component->isInput()) {
                    continue; // statutory lines come from the compliance engine; one-offs from adjustments; inputs are never paid
                }
                if (! in_array($component->type, SalaryComponent::TYPES, true)) {
                    $c->exception('invalid_component', "{$component->code}: unknown component type [{$component->type}].");

                    continue;
                }

                $formula = $component->formulaFor($item->formulaOverride);
                try {
                    $amount = $formula !== null ? $this->formulas->evaluate($formula, $variables) : $pay->valueFor($component->code);
                } catch (RuntimeException $e) {
                    $c->exception('formula_error', "{$component->code}: {$e->getMessage()}");
                    $amount = 0;
                }

                // Owner, 2026-12-11: a whole rupee, never negative, before later formulas read it, so the balancing
                // component takes up the rounding (WholeRupees).
                $amount = WholeRupees::component($amount);
                if ($component->code === $balancing && $formula !== null && ! str_contains($formula, 'gratuity_ctc') && ! str_contains($formula, 'gross_monthly') && ($provision = $gratuityFor()) > 0) {
                    $amount = WholeRupees::component($amount - $provision);
                }
                if ($component->code === $costsGivenBy && $formula !== null && ($off = $this->structures->employerCostsOff($formula, $settledTotals())) !== []) {
                    $amount = WholeRupees::component($amount - array_sum($off));
                }
                $full[$component->variableName()] = $amount;
                // Prorated components are paid per segment; fixed monthly amounts and overtime-driven
                // components (already period quantities) are paid once, on the current (last) salary.
                $usesOvertime = $formula && str_contains($formula, 'overtime_');
                $isLast = $i === $segments->count() - 1;
                $paid = ($component->is_proratable && ! $usesOvertime) ? round($amount * $proration, 2) : ($isLast ? $amount : 0.0);

                $perComponent[$component->id] ??= ['component' => $component, 'paid' => 0.0, 'full' => 0.0, 'formula' => $formula, 'segments' => []];
                $perComponent[$component->id]['paid'] += $paid;
                $perComponent[$component->id]['full'] = $amount;
                $perComponent[$component->id]['segments'][] = ['from' => $segment->from->toDateString(), 'to' => $segment->to->toDateString(), 'full_month' => $amount, 'paid' => round($paid, 2), 'proration' => round($proration, 6)];
            }
            if ($employerInCtc) {
                $held = StatutoryEngine::employerInCtc($period->end_date) ? [...($segment->pfInCtc ? ['pf_employer'] : []), ...($segment->chargesInCtc() ? ['pf_charges'] : []), 'esi_employer', 'lwf_employer', 'lwf_employer_year', 'lwf_state'] : [];
                $segmentInputs[array_key_last($segmentInputs)]['employer_in_ctc'] = array_filter(array_intersect_key($settledTotals(), array_flip([...$held, 'bonus_set_aside'])));
                if (($settledTotals()['bonus_set_aside'] ?? 0) > 0) {
                    $this->statutory->consultIfAny($c, 'BONUS', $period->end_date);
                }
            }
            if (! $segment->pfInCtc) {
                $segmentInputs[array_key_last($segmentInputs)]['pf_over_ctc'] = true;
            } elseif (! $segment->pfChargesInCtc) {
                $segmentInputs[array_key_last($segmentInputs)]['pf_charges_over_ctc'] = true;
            }
        }

        // HROne setup parity (PS-1): components not paid in the joining or the exit month, and per-component rounding.
        $joiningMonth = $employee->joining_date !== null && $employee->joining_date->between($period->start_date, $period->end_date);
        $exitMonth = $employee->exit_date !== null && $employee->exit_date->between($period->start_date, $period->end_date);
        foreach ($perComponent as $id => $row) {
            if (($joiningMonth && $row['component']->pay_in_joining_month === false) || ($exitMonth && $row['component']->pay_in_exit_month === false)) {
                unset($perComponent[$id]);

                continue;
            }
            $perComponent[$id]['paid'] = match ($row['component']->rounding) {
                'nearest_1' => round($row['paid']), 'up_1' => ceil(round($row['paid'], 2)), 'nearest_10' => round($row['paid'] / 10) * 10, default => $row['paid'],
            };
        }

        foreach ($perComponent as $row) {
            // HROne parity PY-02: a reimbursement paid on claim is not paid each month; its amount builds the claim balance.
            if ($row['component']->type === 'reimbursement' && $row['component']->pay_on_claim) {
                $c->inputs['claim_accruals'][$row['component']->id] = WholeRupees::line($row['paid']);

                continue;
            }
            $c->fromComponent($row['component'], round($row['paid'], 2), ['formula' => $row['formula'], 'prorated' => $row['component']->is_proratable, 'divisor' => $divisor, 'proration_basis' => $basis, 'segments' => $row['segments']]
                + array_filter(['hidden_on_payslip' => $row['component']->show_on_payslip === false ?: null, 'hidden_in_register' => $row['component']->show_in_register === false ?: null, 'rounding' => $row['component']->rounding])
                // DI-35: an overtime line carries the previous-month overtime arrears it pays, so finalization settles them.
                + ($overtimeArrears['ids'] !== [] && $row['formula'] && str_contains((string) $row['formula'], 'overtime_')
                    ? ['source' => ['key' => 'attendance_arrear', 'ids' => $overtimeArrears['ids']], 'overtime_arrear_minutes' => $overtimeArrears['minutes']] : []), $row['full']);
        }

        $c->inputs['segments'] = $segmentInputs;
        $c->inputs['assignment_id'] = $last?->compensation->assignmentId;
        $c->inputs['structure'] = $last?->compensation->structureCode;
        $c->inputs['ctc_annual'] = (float) $last?->compensation->ctcAnnual;

        if ($overtimeMinutes > 0 && ! $overtimeUsed) {
            $c->exception('overtime_unpaid', "{$overtimeMinutes} approved overtime minute(s) but no salary component uses overtime_minutes / overtime_hours; no rate was invented.");
        }

        // 6. Adjustments, statutory, net, checks.
        $this->adjustments($c);
        $this->inputSources($c);
        $this->statutory->apply($c);

        if ($c->net() < 0 && $this->settings->get('payroll.negative_net_policy', 'block') !== 'allow') {
            $c->exception('negative_net', 'Deductions exceed earnings; net pay is negative.');
        }
        // HROne setup parity BP-13: an employee paid in cash or by cheque needs no bank account (looked up only when none is on file).
        if ($employee->bankAccounts->where('is_primary', true)->isEmpty() && ! app(PaymentModes::class)->paidOutsideBank($employee->id, $period->end_date)) {
            $c->exception('no_bank', 'No primary bank account on file.');
        }

        return $c;
    }

    /** @return Collection<int, CompensationSegment> the contract's segments clipped to the eligibility window */
    private function segments(PayrollCompensation $compensation, Carbon $start, Carbon $end): Collection
    {
        return $compensation->segments
            ->map(fn (CompensationSegment $s) => new CompensationSegment($s->compensation, $s->from->copy()->max($start)->copy(), $s->to->copy()->min($end)->copy(), $s->components, $s->parameters, $s->ctcMode, $s->pfInCtc, $s->bonusInCtc, $s->pfChargesInCtc))
            ->filter(fn (CompensationSegment $s) => $s->from->lte($s->to))
            ->values();
    }

    /**
     * HROne parity TX-4: loss of pay per salary segment when an attendance paid-day adjustment counts — each segment's own
     * dates' loss of pay, manual LOP on the last segment; more loss of pay from the adjustment goes on the last segment too,
     * while days it gives back (paid days raised) come off the last segment first and then the earlier ones, never taking a
     * segment below 0. The segments then add up to the month's loss of pay.
     *
     * @param  Collection<int, CompensationSegment>  $segments
     * @param  array<string, float>  $lopByDate
     * @return array<int, float> segment index => loss-of-pay days
     */
    private function segmentLossOfPay(Collection $segments, array $lopByDate, float $manualLop, float $attendanceLop): array
    {
        $last = $segments->count() - 1;
        $lops = [];
        foreach ($segments as $i => $segment) {
            $lops[$i] = array_sum(array_filter($lopByDate, fn ($date) => $date >= $segment->from->toDateString() && $date <= $segment->to->toDateString(), ARRAY_FILTER_USE_KEY))
                + ($i === $last ? $manualLop : 0.0);
        }
        if ($lops === []) {
            return [];
        }
        if ($attendanceLop >= 0) {
            $lops[$last] = max(0.0, $lops[$last] + $attendanceLop);

            return $lops;
        }
        $giveBack = round(-$attendanceLop, 2);
        for ($i = $last; $i >= 0 && $giveBack > 0; $i--) {
            $take = min($giveBack, max(0.0, $lops[$i]));
            $lops[$i] = round($lops[$i] - $take, 2);
            $giveBack = round($giveBack - $take, 2);
        }

        return $lops;
    }

    /** @return array<string, float> date => LOP days inside the eligibility window */
    private function lossOfPay(PayrollComputation $c, Employee $employee, Collection $days, Carbon $start, Carbon $end): array
    {
        $lop = [];
        if (! (bool) $this->settings->get('payroll.lop_from_attendance', true)) {
            return $lop;
        }

        if ($days->isEmpty()) {
            $c->exception('attendance_missing', 'No processed attendance in this period; no attendance LOP applied.');
        } elseif ($days->count() < $c->daysInPeriod) {
            $c->exception('attendance_incomplete', ($c->daysInPeriod - $days->count()).' day(s) of the period have no processed attendance.');
        }

        /** @var AttendanceDay $day */
        foreach ($days as $date => $day) {
            if ($date < $start->toDateString() || $date > $end->toDateString()) {
                continue;
            }
            $halfDayLeave = ! empty($day->adjustments['half_day_leave']);
            $quantity = match (true) {
                // HCM programme M5: a half-day holiday's holiday half is paid; only an absent working half costs pay
                // (leave on it follows LeaveOutput below).
                ! empty($day->adjustments['half_holiday']) => $day->status === 'half_day' ? 0.5 : 0.0,
                $day->status === 'absent' => 1.0,
                // A half day costs half a day's pay. With half-day leave, the leave is one half and the half day the other.
                $day->status === 'half_day' => $halfDayLeave ? 0.0 : 0.5,
                // Half-day leave and nothing in the other half: that half is absent. The leave half follows LeaveOutput below.
                in_array($day->status, ['leave', 'unpaid_leave'], true) && $halfDayLeave => 0.5,
                default => 0.0,
            };
            // HP-1: a late-mark penalty adds its loss-of-pay days to the day (never more than the whole day).
            $quantity = min(1.0, $quantity + $day->penaltyDays);
            if ($quantity > 0) {
                $lop[$date] = $quantity;
            }
        }

        foreach ($this->leave->unpaidDays($employee, $start, $end) as $date => $quantity) {
            $lop[$date] = min(1.0, ($lop[$date] ?? 0) + $quantity);
        }

        ksort($lop);

        return $lop;
    }

    /** @return array{0: string, 1: float} proration basis and divisor */
    private function divisor(PayrollComputation $c, Collection $days): array
    {
        $basis = (string) $this->settings->get('payroll.proration_basis', 'calendar_days');

        if ($basis === 'fixed_days') {
            return ['fixed_days', (float) $this->settings->get('payroll.proration_fixed_days', 30)];
        }
        if ($basis === 'working_days') {
            if ($days->count() < $c->daysInPeriod) {
                $c->exception('attendance_incomplete', 'Working-day proration needs attendance for every day of the period; calendar days were used.');

                return ['calendar_days', (float) $c->daysInPeriod];
            }

            return ['working_days', (float) $days->filter(fn (AttendanceDay $d) => $d->scheduledMinutes > 0)->count()];
        }

        return ['calendar_days', (float) $c->daysInPeriod];
    }

    private function units(string $basis, Collection $days, Carbon $from, Carbon $to): float
    {
        if ($basis === 'working_days') {
            return (float) $days->filter(fn (AttendanceDay $d, string $date) => $date >= $from->toDateString() && $date <= $to->toDateString() && $d->scheduledMinutes > 0)->count();
        }

        return (float) ($from->diffInDays($to) + 1);
    }

    private function pfVariables($items): array
    {
        return $items->filter(fn ($i) => $i->component?->pf_applicable && $i->component->type === 'earning')->map(fn ($i) => $i->component->variableName())->values()->all();
    }

    /**
     * HROne parity: lines from the tagged payroll input sources (leave encashment, attendance arrears, loans,
     * claims …). Each line carries its source key and record ids so finalization settles exactly what was paid.
     * Without such records nothing is added.
     */
    private function inputSources(PayrollComputation $c): void
    {
        $order = 0;
        foreach (PayrollInputs::sources() as $source) {
            foreach ($source->inputsFor($c) as $line) {
                if (round((float) $line['amount'], 2) == 0.0) {
                    continue;
                }
                $c->addLine($line['code'], $line['name'], $line['type'], (float) $line['amount'], [
                    'taxable' => (bool) ($line['taxable'] ?? false), 'classification' => $line['classification'] ?? 'other',
                    'basis' => ($line['basis'] ?? []) + ['source' => ['key' => $source->key(), 'ids' => array_values($line['ids'])]],
                    'sort_order' => 300 + ++$order, 'pf_applicable' => (bool) ($line['pf_applicable'] ?? false), 'esi_applicable' => (bool) ($line['esi_applicable'] ?? false),
                    'include_in_gross' => (bool) ($line['include_in_gross'] ?? false),
                ]);
                $c->inputs['input_sources'][$source->key()] = array_merge($c->inputs['input_sources'][$source->key()] ?? [], array_values($line['ids']));
            }
        }
    }

    private function adjustments(PayrollComputation $c): void
    {
        $adjustments = PayrollAdjustment::query()->with('component')
            ->where('employee_id', $c->employee->id)->where('payroll_period_id', $c->period->id)
            ->where('type', '!=', 'lop')->approved()->orderBy('id')->get();

        foreach ($adjustments as $i => $adj) {
            $component = $adj->component;
            $type = match ($adj->type) {
                'deduction', 'recovery' => 'deduction', 'reimbursement' => 'reimbursement', default => 'earning'
            };
            $code = $component?->code ?? ('ADJ'.($i + 1));

            $c->addLine($code, $adj->name, $type, (float) $adj->amount, [
                'taxable' => $type === 'earning' && ($component ? $component->taxable : $adj->taxable),
                'classification' => $component?->classification ?? ($type === 'deduction' ? 'other_deduction' : ($adj->type === 'arrear' ? 'arrear' : 'other')),
                'salary_component_id' => $component?->id,
                'basis' => ['adjustment_id' => $adj->id, 'adjustment_type' => $adj->type, 'note' => $adj->note, 'source' => $adj->source_type ? ['type' => $adj->source_type, 'id' => $adj->source_id] : null],
                'sort_order' => 200 + $i,
                'pf_applicable' => (bool) $component?->pf_applicable,
                'esi_applicable' => $component ? $component->esi_applicable : $type === 'earning',
                'include_in_gross' => $component ? $component->include_in_gross : $type === 'earning',
            ]);
        }
    }
}
