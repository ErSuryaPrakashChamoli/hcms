{{-- The month at a glance: company and month, net pay, and the eight steps on one track. --}}
@php
    [$year, $monthNo] = $this->period();
    $date = $year > 0 && $monthNo > 0 ? \Carbon\CarbonImmutable::create($year, $monthNo, 1) : null;
    $doneSteps = collect($steps)->where('state', 'done')->count();
    $finished = $run?->status === 'paid' && $run->payslips_published_at !== null;
    $status = match (true) {
        $run === null => ['Not started', 'idle'],
        $run->status === 'draft' => ['Draft', 'idle'],
        $run->status === 'calculated' => ['Calculated', 'now'],
        $run->status === 'validated' => ['Waiting for approval', 'warn'],
        $run->status === 'approved' => ['Approved', 'ok'],
        $run->status === 'paid' => ['Paid', 'ok'],
        default => ['Closed', 'ok'],
    };
    $review = $this->review();
    $net = $run?->calculated_at !== null ? (float) $run->total('net') : null;
    $delta = $review['change']['net'] ?? null;
    $reached = collect($steps)->search(fn (array $s) => $s['state'] !== 'done');
    $reached = $reached === false ? count($steps) - 1 : $reached;
@endphp
<header class="pos-run-hero" @if ($finished) data-finished @endif>
    <div class="pos-run-hero-top">
        <div class="pos-run-hero-main">
            <div class="pos-run-pickers">
                <label class="pos-run-picker"><span class="sr-only">Company</span>
                    <select wire:model.live="company">
                        @foreach ($this->companies() as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </label>
                <label class="pos-run-picker"><span class="sr-only">Pay month</span>
                    <select wire:model.live="month">
                        @foreach ($this->monthOptions() as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </select>
                </label>
                @if (count($this->companies()) > 1)
                    <button type="button" class="pos-run-scope" wire:click="setScope('many')">Several companies</button>
                @endif
            </div>
            <p class="pos-run-month">{{ $date?->format('F Y') ?? 'Payroll' }}</p>
            <p class="pos-run-status" data-tone="{{ $status[1] }}"><span class="pos-run-status-dot" aria-hidden="true"></span>{{ $status[0] }}@if ($run?->reopen_count > 0) · reopened {{ $run->reopen_count }}×@endif</p>
        </div>
        @if ($net !== null)
            <dl class="pos-run-net">
                <dt>Net pay</dt>
                <dd wire:key="net-{{ $run->id }}-{{ $net }}"><span x-data="posCount('net-{{ $run->id }}', {{ $net }})" x-text="text">{{ number_format($net, 2) }}</span></dd>
                <dd class="pos-run-net-meta">
                    {{ number_format((int) $run->total('employees')) }} {{ \Illuminate\Support\Str::plural('employee', (int) $run->total('employees')) }}
                    @if ($delta !== null) · <strong>{{ $delta > 0 ? '+' : '' }}{{ number_format($delta, 1) }}%</strong> on {{ $review['previous']['label'] }}@endif
                </dd>
            </dl>
        @endif
        <div class="pos-run-ring" role="img" aria-label="{{ $doneSteps }} of {{ count($steps) }} steps done" style="--pct: {{ (int) round($doneSteps * 100 / count($steps)) }}">
            <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" pathLength="100" class="is-track" /><circle cx="18" cy="18" r="15.9" pathLength="100" class="is-fill" /></svg>
            <span aria-hidden="true">@if ($finished)<x-filament::icon icon="heroicon-m-check" class="pos-run-ring-check" />@else<strong>{{ $doneSteps }}</strong>of {{ count($steps) }}@endif</span>
        </div>
    </div>
    <nav aria-label="Payroll steps" class="pos-run-track-nav">
        <ol class="pos-run-track" style="--n: {{ count($steps) }}; --at: {{ $reached }}">
            @foreach ($steps as $i => $s)
                <li data-state="{{ $s['state'] }}">
                    <button type="button" wire:click="goTo('{{ $s['key'] }}')" data-step="{{ $s['key'] }}" data-state="{{ $s['state'] }}"
                        @if ($s['key'] === $current['key']) aria-current="step" @endif aria-label="{{ ($i + 1).'. '.$s['label'].': '.match ($s['state']) { 'done' => 'done', 'attention' => 'needs a look', 'current' => 'open', default => 'to do' } }}">
                        <span class="pos-run-node" aria-hidden="true">
                            @if ($s['state'] === 'done')<x-filament::icon icon="heroicon-m-check" class="pos-run-node-icon" />
                            @elseif ($s['state'] === 'attention')!
                            @else{{ $i + 1 }}@endif
                        </span>
                        <span class="pos-run-node-label">{{ $s['label'] }}</span>
                    </button>
                </li>
            @endforeach
        </ol>
    </nav>
</header>
