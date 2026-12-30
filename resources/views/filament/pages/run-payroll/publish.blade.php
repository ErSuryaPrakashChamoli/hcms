{{-- Step 7 · Publish payslips: waits for the close; then ready to publish, or published. --}}
@if (! $run || ! $run->isLocked())
    <x-pos.step-wait title="Close payroll first" go="close" go-label="Close payroll" />
@else
    @if ($run->payslips_published_at)
        <x-pos.step-banner tone="clear" icon="heroicon-o-paper-airplane" :title="'Payslips published on '.\App\Support\Tenancy\ViewerClock::at($run->payslips_published_at)?->format('j M Y, H:i')" />
    @else
        <x-pos.step-banner tone="idle" icon="heroicon-o-document-text" :title="\App\Support\Money\IndianNumber::format((int) $run->total('employees')).' payslips are ready'" />
    @endif
    <div class="pos-step-actions">
        @if ($this->reopenMonthAction->isVisible()) {{ $this->reopenMonthAction }} @endif
    </div>
@endif
