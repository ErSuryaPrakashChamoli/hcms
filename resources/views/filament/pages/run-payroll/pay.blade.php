{{-- Step 8 · Pay: three numbered tasks (bank file, journal voucher, mark as paid), each with its own button. --}}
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
        <x-pos.step-banner tone="clear" icon="heroicon-o-banknotes" :title="'Marked paid'.($run->paid_at ? ' on '.$run->paid_at->format('j M Y') : '')" />
    @endif
    <ol class="pos-step-tasks">
        <li class="pos-step-task">
            <span class="pos-step-task-n" aria-hidden="true">1</span>
            <span class="pos-step-task-text"><strong>Bank file</strong></span>
            @if ($this->bankFileAction->isVisible()) {{ $this->bankFileAction }} @endif
        </li>
        <li class="pos-step-task">
            <span class="pos-step-task-n" aria-hidden="true">2</span>
            <span class="pos-step-task-text"><strong>Journal voucher</strong></span>
            @if ($this->journalVoucherAction->isVisible()) {{ $this->journalVoucherAction }} @endif
        </li>
        <li class="pos-step-task" @if ($paid) data-done @endif>
            <span class="pos-step-task-n" aria-hidden="true">@if ($paid)<x-filament::icon icon="heroicon-m-check" class="pos-step-task-check" />@else 3 @endif</span>
            <span class="pos-step-task-text"><strong>Mark as paid</strong><span data-payments>{{ $paid && $everyonePaid ? 'Done.' : ($paymentsLabel ?? 'Once the transfers have gone out.') }}</span></span>
            @if ($this->markPaidAction->isVisible()) {{ $this->markPaidAction }} @endif
        </li>
    </ol>
    <div class="pos-step-actions">{{ $this->reportAction }}</div>
@endif
