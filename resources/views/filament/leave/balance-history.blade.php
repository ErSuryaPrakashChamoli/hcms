{{-- A leave balance row's history (LeaveBalanceHistory): the policy rule, then every credit and debit with the balance after it, and what the opening balance replaced. --}}
@php($fig = fn (float $v) => \App\Domain\Leave\Services\LeaveBalanceHistory::figure($v))
<div class="pos-fmt-wrap">
    <div class="pos-fmt">
        <section class="pos-fmt-sec" aria-label="Leave policy">
            <p class="pos-fmt-lead">{{ $policy }}</p>
            <div class="pos-fmt-codes">
                <div class="pos-fmt-code"><strong>Credited</strong><span>{{ $fig($totals['credited']) }} {{ $unit }}</span></div>
                <div class="pos-fmt-code"><strong>Taken off</strong><span>{{ $fig(abs($totals['taken off'])) }} {{ $unit }}</span></div>
                <div class="pos-fmt-code"><strong>Balance</strong><span>{{ $fig($totals['balance']) }} {{ $unit }}</span></div>
            </div>
        </section>
        <section class="pos-fmt-sec" aria-label="Credits and debits">
            @if ($entries === [])
                <p class="pos-fmt-lead">Nothing credited or taken off this leave year.</p>
            @else
                @include('filament.leave.balance-entries', ['entries' => $entries, 'label' => 'Credits and debits'])
            @endif
        </section>
        @if ($earlier !== [])
            <details class="pos-fmt-sec">
                <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-200">Replaced by the opening balance ({{ count($earlier) }})</summary>
                <div class="mt-3">
                    @include('filament.leave.balance-entries', ['entries' => $earlier, 'label' => 'Entries the opening balance replaced'])
                </div>
            </details>
        @endif
    </div>
</div>
