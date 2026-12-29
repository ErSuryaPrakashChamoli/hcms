{{-- Step 6 · Close payroll: waiting for approval, ready to close, or closed (and reopenable until paid or filed). --}}
@if (! $run)
    <x-pos.step-wait title="Run payroll first" go="calculate" go-label="Run payroll" />
@elseif ($run->isLocked())
    <x-pos.step-banner tone="clear" icon="heroicon-o-lock-closed" :title="'Payroll closed'.($run->finalized_at ? ' on '.\App\Support\Tenancy\ViewerClock::at($run->finalized_at)?->format('j M Y, H:i') : '')"
        sub="It can be reopened until it is marked paid or a return is filed." />
@elseif ($run->status === 'approved')
    <x-pos.step-banner tone="idle" icon="heroicon-o-lock-closed" title="Approved and ready to close"
        sub="Closing locks the month's attendance and inputs." />
@else
    <x-pos.step-wait title="Approve the month first" go="approve" go-label="Review and approve" />
@endif

@if ($run)
    <div class="pos-step-actions">
        @if ($this->finalizeAction->isVisible()) {{ $this->finalizeAction }} @endif
        @if ($run->status !== 'draft' && $this->reportAction->isVisible()) {{ $this->reportAction }} @endif
        @if ($this->reopenMonthAction->isVisible()) {{ $this->reopenMonthAction }} @endif
    </div>
@endif
