{{-- Ledger entries of a leave balance (balance-history). Replaced entries have no running balance. --}}
@php($fig = fn (float $v) => \App\Domain\Leave\Services\LeaveBalanceHistory::figure($v))
@php($running = ($entries[0]['balance'] ?? null) !== null)
<div class="pos-fmt-scroll" tabindex="0" role="region" aria-label="{{ $label }}">
    <table class="pos-fmt-table">
        <thead><tr><th scope="col">Date</th><th scope="col">Entry</th><th scope="col">Change</th>@if ($running)<th scope="col">Balance</th>@endif<th scope="col">Note</th><th scope="col">By</th></tr></thead>
        <tbody>
            @foreach ($entries as $entry)
                <tr>
                    <td class="whitespace-nowrap">{{ $entry['date'] }}</td>
                    <td class="whitespace-nowrap">{{ $entry['movement'] }}</td>
                    <td>{{ $entry['change'] > 0 ? '+' : '' }}{{ $fig($entry['change']) }}</td>
                    @if ($running)
                        <td>{{ $fig($entry['balance']) }}</td>
                    @endif
                    <td>{{ $entry['note'] ?? '—' }}</td>
                    <td>{{ $entry['by'] ?? 'System' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
