{{-- Step 8 · Pay: the files to send, then paid. --}}
@if (! $run || ! $run->isLocked())
    <x-pos.step-wait title="Close payroll first" go="close" go-label="Close payroll" />
@else
    @php
        $paid = $run->status === 'paid';
        // Salary payment reconciliation: "3 of 5 paid · 1 failed" while not everyone is paid.
        $payments = app(\App\Domain\Payroll\Services\PayrollPayments::class);
        $paymentsLabel = $payments->label($run);
        $everyonePaid = $paymentsLabel === null || $payments->unpaid($run) === 0;
    @endphp
    @if ($paid)
        <div class="pos-run-finale" data-finale x-data="{ party: false }" x-on:payroll-paid.window="party = true">
            <template x-if="party"><div class="pos-run-confetti" aria-hidden="true"><template x-for="n in 28"><i x-bind:style="`--n: ${n}`"></i></template></div></template>
            <span class="pos-run-finale-icon" aria-hidden="true"><x-filament::icon icon="heroicon-m-check" class="pos-run-finale-svg" /></span>
            <p class="pos-run-finale-title">{{ $this->monthLabel() }} is paid</p>
            <p class="pos-run-finale-sub">{{ \App\Support\Money\IndianNumber::format((float) $run->total('net'), 2) }} to {{ \App\Support\Money\IndianNumber::format((int) $run->total('employees')) }} {{ \Illuminate\Support\Str::plural('employee', (int) $run->total('employees')) }}{{ $run->paid_at ? ' on '.$run->paid_at->format('j M Y') : '' }}</p>
            @unless ($run->payslips_published_at)
                <x-filament::button color="gray" wire:click="goTo('publish')">Publish payslips</x-filament::button>
            @endunless
        </div>
    @else
        <x-pos.step-banner tone="idle" icon="heroicon-o-banknotes" title="Send the bank file, then mark the salaries paid">
            @if ($paymentsLabel)<p class="pos-step-note" data-payments>{{ $paymentsLabel }}</p>@endif
        </x-pos.step-banner>
    @endif
    @if ($paid && ! $everyonePaid)
        <p class="pos-step-note" data-payments>{{ $paymentsLabel }}</p>
    @endif
    @include('filament.pages.run-payroll.files')
@endif
