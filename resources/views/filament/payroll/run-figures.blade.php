{{-- Net pay and how far the month is, on the header of a run. Needs $run, $review (or null), $doneSteps, $count, $finished. --}}
@php
    $net = $run?->calculated_at !== null ? (float) $run->total('net') : null;
    $delta = $review['change']['net'] ?? null;
@endphp
@if ($net !== null)
    <dl class="pos-run-net">
        <dt>Net pay</dt>
        <dd wire:key="net-{{ $run->id }}-{{ $net }}"><span x-data="posCount('net-{{ $run->id }}', {{ $net }})" x-text="text">{{ \App\Support\Money\IndianNumber::format($net, 2) }}</span></dd>
        <dd class="pos-run-net-meta">
            {{ \App\Support\Money\IndianNumber::format((int) $run->total('employees')) }} {{ \Illuminate\Support\Str::plural('employee', (int) $run->total('employees')) }}
            @if ($delta !== null) · <strong>{{ $delta > 0 ? '+' : '' }}{{ \App\Support\Money\IndianNumber::format($delta, 1) }}%</strong> on {{ $review['previous']['label'] }}@endif
        </dd>
    </dl>
@endif
<div class="pos-run-ring" role="img" aria-label="{{ $doneSteps }} of {{ $count }} steps done" style="--pct: {{ (int) round($doneSteps * 100 / $count) }}">
    <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" pathLength="100" class="is-track" /><circle cx="18" cy="18" r="15.9" pathLength="100" class="is-fill" /></svg>
    <span aria-hidden="true">@if ($finished)<x-filament::icon icon="heroicon-m-check" class="pos-run-ring-check" />@else<strong>{{ $doneSteps }}</strong>of {{ $count }}@endif</span>
</div>
