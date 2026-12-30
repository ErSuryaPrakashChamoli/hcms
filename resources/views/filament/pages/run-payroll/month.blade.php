{{-- Step 1 · Pay month: its dates and pay date, and the months before it. --}}
@php
    [$year, $monthNo] = $this->period();
    $dates = \App\Filament\Support\PayrollActions::periodDates($this->companyId(), $year, $monthNo);
    $a = $this->attendance();
    $before = $this->monthsBefore();
@endphp
<dl class="pos-run-facts">
    <div><dt>Pay period</dt><dd>{{ $dates ? \Illuminate\Support\Str::after($dates, 'Covers ') : '—' }}</dd></div>
    <div><dt>People</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) ($a['employees'] ?? 0)) }}</dd></div>
    <div><dt>Pay date</dt><dd>{{ $run?->period?->payment_date?->format('j M Y') ?? 'Month end' }}</dd>
        @if ($run && $this->paymentDateAction->isVisible())<dd class="pos-run-facts-act">{{ $this->paymentDateAction }}</dd>@endif
    </div>
    <div><dt>Payslips</dt><dd>{{ $run?->payslips_published_at ? 'Published '.$run->payslips_published_at->format('j M') : ($run?->isLocked() ? 'Ready to publish' : 'Not issued yet') }}</dd></div>
</dl>
@if (count($before) > 0)
    @include('filament.pages.run-payroll.trend', ['months' => $before, 'title' => 'Net pay so far'])
@endif
