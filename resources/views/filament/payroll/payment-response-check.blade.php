{{-- Salary payment reconciliation: the bank response file checked against the run's payments, before anything is recorded. --}}
@php
    $outcomes = \App\Domain\Payroll\Services\PayrollPayments::OUTCOMES;
    $statuses = \App\Domain\Payroll\Models\PayrollPaymentLine::STATUSES;
    $tone = fn (string $o) => match ($o) { 'apply' => 'success', 'no_change', 'pending' => 'gray', default => 'danger' };
    $shown = array_slice($check['rows'], 0, 300);
@endphp
<div class="space-y-3" data-payment-response-check>
    @if ($file)
        <p class="text-sm text-gray-500">{{ $file }}</p>
    @endif
    <div class="flex flex-wrap gap-2">
        @foreach ($check['counts'] as $outcome => $n)
            @if ($n > 0)
                <x-filament::badge :color="$tone($outcome)">{{ $outcomes[$outcome] }}: {{ $n }}</x-filament::badge>
            @endif
        @endforeach
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-xs text-gray-500">
                    <th class="py-1 pe-3">Row</th>
                    <th class="py-1 pe-3">Employee</th>
                    <th class="py-1 pe-3">Status</th>
                    <th class="py-1 pe-3 text-right">File amount</th>
                    <th class="py-1 pe-3 text-right">HumIQ amount</th>
                    <th class="py-1 pe-3">UTR</th>
                    <th class="py-1 pe-3">Result</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($shown as $row)
                    <tr class="border-t border-gray-100 dark:border-white/5" data-outcome="{{ $row['outcome'] }}">
                        <td class="py-1 pe-3 tabular-nums">{{ $row['row'] }}</td>
                        <td class="py-1 pe-3">{{ $row['employee'] ?? ($row['code'] ?? $row['account'] ?? '—') }}</td>
                        <td class="py-1 pe-3">{{ $row['status'] ? $statuses[$row['status']] : ($row['status_text'] !== '' ? $row['status_text'] : '—') }}</td>
                        <td class="py-1 pe-3 text-right tabular-nums">{{ $row['amount'] !== null ? \App\Support\Money\IndianNumber::format((float) $row['amount'], 2) : '—' }}</td>
                        <td class="py-1 pe-3 text-right tabular-nums">{{ $row['expected'] !== null ? \App\Support\Money\IndianNumber::format((float) $row['expected'], 2) : '—' }}</td>
                        <td class="py-1 pe-3">{{ $row['reference'] ?? '—' }}</td>
                        <td class="py-1 pe-3">
                            <x-filament::badge :color="$tone($row['outcome'])">{{ $outcomes[$row['outcome']] }}</x-filament::badge>
                            @if ($row['note'])
                                <span class="text-xs text-gray-500">{{ $row['note'] }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if (count($check['rows']) > count($shown))
        <p class="text-xs text-gray-500">+ {{ count($check['rows']) - count($shown) }} more rows</p>
    @endif
</div>
