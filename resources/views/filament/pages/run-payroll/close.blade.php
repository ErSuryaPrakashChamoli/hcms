{{-- Step 6 · Close payroll: waiting for approval, ready to close, or closed (and reopenable until paid or filed). --}}
@if (! $run)
    <x-pos.step-wait title="Run payroll first" go="calculate" go-label="Run payroll" />
@elseif ($run->isLocked())
    <x-pos.step-banner tone="clear" icon="heroicon-o-lock-closed" :title="'Payroll closed'.($run->finalized_at ? ' on '.\App\Support\Tenancy\ViewerClock::at($run->finalized_at)?->format('j M Y, H:i') : '')"
        sub="It can be reopened until it is marked paid or a return is filed." />
@elseif ($run->status === 'approved')
    <x-pos.step-banner tone="idle" icon="heroicon-o-lock-closed" title="Approved and ready to close" />
    <ul class="pos-run-effects">
        <li><x-filament::icon icon="heroicon-o-lock-closed" class="pos-run-effects-icon" />Attendance and pay inputs are locked</li>
        <li><x-filament::icon icon="heroicon-o-document-text" class="pos-run-effects-icon" />{{ \App\Support\Money\IndianNumber::format((int) $run->total('employees')) }} payslips are made</li>
        <li><x-filament::icon icon="heroicon-o-arrow-uturn-left" class="pos-run-effects-icon" />It can be reopened until it is paid</li>
    </ul>
@else
    <x-pos.step-wait title="Approve the month first" go="approve" go-label="Review and approve" />
@endif

@if ($run)
    <div class="pos-step-actions">
        @if ($this->reopenMonthAction->isVisible()) {{ $this->reopenMonthAction }} @endif
    </div>
@endif
