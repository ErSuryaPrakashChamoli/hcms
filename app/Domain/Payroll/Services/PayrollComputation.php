<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Compensation\Support\CompensationSegment;
use App\Domain\Employment\Models\Employee;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\SalaryComponent;
use App\Domain\Payroll\Support\CodeWages;
use App\Domain\Payroll\Support\WholeRupees;
use Carbon\CarbonInterface;

/** Mutable working state for one employee in one period; the calculator and statutory engine append lines. */
final class PayrollComputation
{
    /** @var array<int, array<string, mixed>> */
    public array $lines = [];

    /** @var array<int, array{type: string, message: string}> */
    public array $exceptions = [];

    public float $paidDays = 0;

    public float $lopDays = 0;

    public int $daysInPeriod = 0;

    /** @var array<string, mixed> */
    public array $inputs = [];

    public function __construct(
        public readonly Employee $employee,
        public readonly PayrollPeriod $period,
        /** The approved compensation in force at the end of the eligible window (from CompensationOutput). */
        public readonly ?CompensationSegment $compensation,
    ) {}

    public function addLine(string $code, string $name, string $type, float $amount, array $extra = []): void
    {
        $this->lines[] = [
            'code' => strtoupper($code),
            'name' => $name,
            'type' => $type,
            // Owner, 2026-12-11: every line a whole rupee, never negative (WholeRupees; off = to the paisa, as before).
            'amount' => WholeRupees::line($amount),
            'taxable' => (bool) ($extra['taxable'] ?? false),
            'classification' => $extra['classification'] ?? 'other',
            'salary_component_id' => $extra['salary_component_id'] ?? null,
            'basis' => $extra['basis'] ?? [],
            'sort_order' => $extra['sort_order'] ?? (count($this->lines) + 1) * 10,
            'pf_applicable' => (bool) ($extra['pf_applicable'] ?? false),
            'esi_applicable' => (bool) ($extra['esi_applicable'] ?? false),
            'include_in_gross' => (bool) ($extra['include_in_gross'] ?? false),
        ] + array_filter([
            // HROne setup parity (PS-1): explicit wage flags; absent = derived as before.
            'pt_wages' => $extra['pt_wages'] ?? null,
            'lwf_wages' => $extra['lwf_wages'] ?? null,
            'esi_eligibility_wages' => $extra['esi_eligibility_wages'] ?? null,
            'exempt_in_regimes' => $extra['exempt_in_regimes'] ?? null,
        ], fn ($v) => $v !== null);
    }

    public function fromComponent(SalaryComponent $component, float $amount, array $basis = [], ?float $fullMonthAmount = null): void
    {
        $this->addLine($component->code, $component->name, $component->type, $amount, [
            'taxable' => $component->taxable && $component->type !== 'reimbursement',
            'classification' => $component->classification,
            'salary_component_id' => $component->id,
            'basis' => $basis + ['full_month' => WholeRupees::line($fullMonthAmount ?? $amount)],
            'sort_order' => $component->sort_order,
            'pf_applicable' => $component->pf_applicable,
            'esi_applicable' => $component->esi_applicable,
            'include_in_gross' => $component->include_in_gross,
            'pt_wages' => $component->pt_wages,
            'lwf_wages' => $component->lwf_wages,
            'esi_eligibility_wages' => $component->esi_eligibility_wages,
            'exempt_in_regimes' => $component->exempt_in_regimes,
        ]);
    }

    /** @param  bool  $blocking  force blocking (e.g. unverified statutory rules under enforcement) */
    public function exception(string $type, string $message, bool $blocking = false): void
    {
        $this->exceptions[] = ['type' => $type, 'message' => $message] + ($blocking ? ['blocking' => true] : []);
    }

    public function amount(string $code): float
    {
        return (float) (collect($this->lines)->firstWhere('code', strtoupper($code))['amount'] ?? 0);
    }

    public function has(string $code): bool
    {
        return collect($this->lines)->contains('code', strtoupper($code));
    }

    public function sum(callable $filter): float
    {
        return round(collect($this->lines)->filter($filter)->sum('amount'), 2);
    }

    public function earnings(): float
    {
        return $this->sum(fn ($l) => in_array($l['type'], ['earning', 'reimbursement'], true));
    }

    public function gross(): float
    {
        return $this->sum(fn ($l) => $l['type'] === 'earning' && $l['include_in_gross']);
    }

    /** HROne setup parity (PS-1): professional tax wages — earnings flagged for PT, else part of gross as before. */
    public function ptWages(): float
    {
        return $this->sum(fn ($l) => $l['type'] === 'earning' && ($l['pt_wages'] ?? $l['include_in_gross']));
    }

    /** LWF wages — earnings flagged for LWF, else part of gross as before. */
    public function lwfWages(): float
    {
        return $this->sum(fn ($l) => $l['type'] === 'earning' && ($l['lwf_wages'] ?? $l['include_in_gross']));
    }

    /**
     * PF wages. Owner, 2026-11-28: from 21 Nov 2025 (the Labour Codes) they are wages as the Codes define them — the core
     * (basic, DA, retaining allowance, and any earning the organisation marks "PF applicable") in full, plus the rest of
     * gross pay above half of it (CodeWages; EPFO wage-ceiling FAQ Q25). Before then, the earnings marked PF applicable.
     */
    public function pfWages(bool $fullMonth = false): float
    {
        if (CodeWages::inForce($this->period->end_date)) {
            return $this->codeWages(self::pfCounted(...), $fullMonth, fn (array $line) => self::pfCore($line, $this->period->end_date));
        }

        return $fullMonth
            ? round(collect($this->lines)->filter(fn ($l) => $l['type'] === 'earning' && $l['pf_applicable'])->sum(fn ($l) => (float) ($l['basis']['full_month'] ?? $l['amount'])), 2)
            : $this->sum(fn ($l) => $l['type'] === 'earning' && $l['pf_applicable']);
    }

    /** The remuneration PF wages are measured against: earnings in gross pay, and any earning marked PF applicable. */
    public static function pfCounted(array $line): bool
    {
        return (bool) (($line['include_in_gross'] ?? false) || ($line['pf_applicable'] ?? false));
    }

    /** PF wages in full: the Codes' core heads and the earnings the organisation marks PF applicable. */
    public static function pfCore(array $line, CarbonInterface|string|null $on = null): bool
    {
        return (bool) ($line['pf_applicable'] ?? false) || CodeWages::isCore($line['classification'] ?? null, $on);
    }

    public function esiWages(): float
    {
        return $this->sum(fn ($l) => $l['type'] === 'earning' && $l['esi_applicable']);
    }

    /**
     * Wages under the Labour Codes (CodeWages) over the earnings a statute counts: the core heads (basic, DA, retaining
     * allowance) in full, the rest only above half of the total. $fullMonth reads each line's full-month amount (the
     * eligibility tests), otherwise what is paid this month (the contribution base).
     *
     * @param  callable(array<string, mixed>): bool  $counted
     * @param  (callable(array<string, mixed>): bool)|null  $isCore  what counts in full (default: the Codes' core heads)
     */
    public function codeWages(callable $counted, bool $fullMonth = false, ?callable $isCore = null): float
    {
        $core = 0.0;
        $total = 0.0;
        foreach ($this->lines as $line) {
            if ($line['type'] !== 'earning' || ! $counted($line)) {
                continue;
            }
            $amount = $fullMonth ? (float) ($line['basis']['full_month'] ?? $line['amount']) : (float) $line['amount'];
            $total += $amount;
            if ($isCore !== null ? $isCore($line) : CodeWages::isCore($line['classification'] ?? null, $this->period->end_date)) {
                $core += $amount;
            }
        }

        return CodeWages::of(round($core, 2), round($total, 2), $this->period->end_date);
    }

    public function taxableEarnings(): float
    {
        return $this->sum(fn ($l) => in_array($l['type'], ['earning'], true) && $l['taxable']);
    }

    public function deductions(): float
    {
        return $this->sum(fn ($l) => $l['type'] === 'deduction');
    }

    public function employerContributions(): float
    {
        return $this->sum(fn ($l) => $l['type'] === 'employer_contribution');
    }

    public function net(): float
    {
        return round($this->earnings() - $this->deductions(), 2);
    }

    public function blocking(): bool
    {
        return $this->blockingMessages() !== [];
    }

    /** @return list<string> why the employee cannot be paid */
    public function blockingMessages(): array
    {
        // Phase 5: one source of truth (PayrollCalculator::BLOCKING, which also lists
        // invalid_component) plus exceptions raised as blocking by the statutory engine.
        return collect($this->exceptions)->filter(fn ($e) => ($e['blocking'] ?? false) || in_array($e['type'], PayrollCalculator::BLOCKING, true))->pluck('message')->values()->all();
    }
}
