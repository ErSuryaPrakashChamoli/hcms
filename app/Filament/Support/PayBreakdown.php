<?php

namespace App\Filament\Support;

use App\Domain\Payroll\Models\PayrollAdjustment;
use App\Domain\Payroll\Models\PayrollEntry;
use App\Domain\Payroll\Models\PayrollEntryLine;
use App\Domain\Payroll\Services\PayrollRunCockpit;
use App\Support\Money\IndianNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Owner, 2026-12-29: one employee's pay as the Breakdown drawer shows it: earnings, deductions and employer contributions,
 * each line with one short "how" and its working in words behind it. The working is the line's stored basis; record ids and
 * checksums stay out of sight.
 */
final class PayBreakdown
{
    private const SECTIONS = ['earnings' => ['Earnings', ['earning', 'reimbursement']], 'deductions' => ['Deductions', ['deduction']], 'employer' => ['Employer contributions', ['employer_contribution']]];

    /** Basis keys with a wording of their own; anything else is shown by its key in words. */
    private const LABELS = [
        'formula' => 'Formula', 'full_month' => 'Full month', 'divisor' => 'Days in the month', 'rule' => 'Rule', 'wages' => 'Wages', 'base' => 'Worked out on', 'rate' => 'Rate', 'eps' => 'To pension (EPS)',
        'epf' => 'To provident fund (EPF)', 'eps_wages' => 'Pension wages', 'edli_wages' => 'EDLI wages', 'state' => 'State', 'gross' => 'Gross', 'note' => 'Note', 'days' => 'Days', 'per_day' => 'Per day',
        'dates' => 'Dates', 'loan' => 'Loan', 'months' => 'Months', 'interest' => 'Interest in it', 'claims' => 'Claims', 'reports' => 'Reports', 'advance' => 'Advance', 'pay_month' => 'Pay month', 'reason' => 'Reason',
        'financial_year' => 'Financial year', 'payment_date' => 'Payment date', 'legal_basis' => 'Law', 'regime' => 'Tax regime', 'months_remaining' => 'Months left in the year', 'ytd_taxable' => 'Taxable so far this year',
        'this_month_taxable' => 'Taxable this month', 'projected_gross' => 'Expected for the year', 'hra_exempt' => 'HRA exempt', 'standard_deduction' => 'Standard deduction', 'chapter_via' => 'Chapter VI-A',
        'taxable_income' => 'Taxable income', 'tax_before_rebate' => 'Tax before rebate', 'already_deducted' => 'Already deducted', 'annual_tax' => 'Tax for the year',
    ];

    /** Kept for tracing (the audit and the returns read them), not for reading. */
    private const HIDDEN = ['prorated', 'proration_basis', 'segments', 'source', 'adjustment_id', 'adjustment_type', 'state_source', 'wage_definition', 'split', 'override', 'employer_relief', 'rule_code', 'rule_version', 'jurisdiction', 'verification_status', 'evidence_reference', 'redemptions', 'pledge',
        'variable_pay_request', 'transfer_request', 'consent_given_at'];

    private const COUNTS = ['divisor', 'days', 'paid_days', 'months_remaining', 'claims', 'points', 'min_days', 'max_days', 'previous_salary_months'];

    /**
     * @return array{stats: list<array{label: string, value: string, key: bool, tone: string}>, sections: array<string, array{label: string, total: string, lines: list<array{name: string, how: ?string, amount: string, details: list<array{0: string, 1: string}>}>}>, issues: list<array{message: string, blocking: bool}>}
     */
    public static function of(PayrollEntry $entry): array
    {
        $totals = ['earnings' => $entry->total_earnings, 'deductions' => $entry->total_deductions, 'employer' => null];
        $lines = $entry->lines->sortBy([['sort_order', 'asc'], ['id', 'asc']]);
        $sections = [];
        foreach (self::SECTIONS as $key => [$label, $types]) {
            $own = $lines->whereIn('type', $types);
            if ($own->isNotEmpty() || $key !== 'employer') {
                $sections[$key] = ['label' => $label, 'total' => self::money($totals[$key] ?? $own->sum(fn (PayrollEntryLine $l) => (float) $l->amount)), 'lines' => $own->map(self::line(...))->values()->all()];
            }
        }
        $lop = (float) $entry->lop_days;

        return [
            'stats' => [
                ['label' => 'Net pay', 'value' => self::money($entry->net_pay), 'key' => true, 'tone' => 'idle'],
                ['label' => 'Earnings', 'value' => self::money($entry->total_earnings), 'key' => false, 'tone' => 'idle'],
                ['label' => 'Deductions', 'value' => self::money($entry->total_deductions), 'key' => false, 'tone' => 'idle'],
                ['label' => 'Paid days', 'value' => self::number((float) $entry->paid_days).' of '.self::number((float) $entry->days_in_period), 'key' => false, 'tone' => 'idle'],
                ['label' => 'Loss of pay', 'value' => self::number($lop), 'key' => false, 'tone' => $lop > 0 ? 'warning' : 'idle'],
            ],
            'sections' => $sections,
            'issues' => array_map(fn (array $e) => ['message' => (string) ($e['message'] ?? ''), 'blocking' => (bool) ($e['blocking'] ?? false)], array_values($entry->exceptions ?? [])),
        ];
    }

    /** @return array{name: string, how: ?string, amount: string, details: list<array{0: string, 1: string}>} */
    private static function line(PayrollEntryLine $line): array
    {
        $basis = (array) ($line->basis ?? []);

        return ['name' => (string) $line->name, 'how' => self::how($line, $basis), 'amount' => self::money($line->amount), 'details' => self::details($basis)];
    }

    private static function how(PayrollEntryLine $line, array $basis): ?string
    {
        $amount = (float) $line->amount;
        $source = is_array($basis['source'] ?? null) ? ($basis['source']['key'] ?? null) : null;

        return match (true) {
            isset($basis['override']) => 'Amount set by hand',
            isset($basis['adjustment_id']) => implode(' · ', array_filter([PayrollAdjustment::TYPES[$basis['adjustment_type'] ?? ''] ?? 'Adjustment', $basis['note'] ?? null])),
            isset($basis['days'], $basis['per_day']) => self::number((float) $basis['days']).' days × '.self::money($basis['per_day']),
            isset($basis['loan']) => (string) $basis['loan'],
            $source !== null => PayrollRunCockpit::SOURCES[$source] ?? Str::headline((string) $source),
            isset($basis['regime']) => ucfirst((string) $basis['regime']).' regime',
            isset($basis['rate'], $basis['wages']) => self::percent($basis['rate']).' of '.self::money($basis['base'] ?? $basis['wages']),
            isset($basis['state']) => (string) $basis['state'],
            isset($basis['wages']) => 'On '.self::money($basis['wages']),
            isset($basis['full_month']) && abs((float) $basis['full_month'] - $amount) >= 1 => 'Full month '.self::money($basis['full_month']),
            default => null,
        };
    }

    /** @return list<array{0: string, 1: string}> */
    private static function details(array $basis): array
    {
        $rows = [];
        foreach ($basis as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::HIDDEN, true) || $value === null || $value === '' || $value === [] || is_bool($value) || str_ends_with($key, '_id') || str_ends_with($key, '_checksum') || str_ends_with($key, '_url')) {
                continue;
            }
            $text = self::value($key, $value);
            if ($text !== null) {
                $rows[] = [self::LABELS[$key] ?? Str::ucfirst(str_replace('_', ' ', $key)), $text];
            }
        }
        // A salary that changed inside the month: one row per part.
        $segments = array_values(array_filter((array) ($basis['segments'] ?? []), is_array(...)));
        foreach (count($segments) > 1 ? $segments : [] as $segment) {
            $rows[] = [self::day($segment['from'] ?? null).' – '.self::day($segment['to'] ?? null), self::number((float) ($segment['paid'] ?? 0)).' days of '.self::money($segment['full_month'] ?? 0)];
        }
        foreach ((array) ($basis['split'] ?? []) as $part) {
            if (is_array($part) && isset($part['rule'])) {
                $rows[] = [self::day($part['from'] ?? null).' – '.self::day($part['to'] ?? null), (string) $part['rule']];
            }
        }

        return $rows;
    }

    private static function value(string $key, mixed $value): ?string
    {
        return match (true) {
            is_array($value) => array_is_list($value) && array_filter($value, is_scalar(...)) === $value
                ? implode(', ', array_map(fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) === 1 ? self::day($v) : (string) $v, $value)) : null,
            $key === 'rate' || str_ends_with($key, '_rate') => is_numeric($value) ? self::percent($value) : (string) $value,
            in_array($key, self::COUNTS, true) => is_numeric($value) ? self::number((float) $value) : (string) $value,
            is_int($value), is_float($value) => self::money($value),
            preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value) === 1 => Carbon::parse($value)->format('j M Y'),
            $key === 'regime' => ucfirst((string) $value),
            default => (string) $value,
        };
    }

    private static function day(mixed $date): string
    {
        return filled($date) ? Carbon::parse($date)->format('j M') : '…';
    }

    private static function money(mixed $value): string
    {
        return IndianNumber::format((float) $value, 2);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** 0.12 and 12 both read 12%. */
    private static function percent(mixed $rate): string
    {
        $rate = (float) $rate;

        return self::number($rate > 0 && $rate < 1 ? $rate * 100 : $rate).'%';
    }
}
