{{-- The month at a glance: company and month, net pay, and the eight steps on one track. --}}
@php
    [$year, $monthNo] = $this->period();
    $date = $year > 0 && $monthNo > 0 ? \Carbon\CarbonImmutable::create($year, $monthNo, 1) : null;
    $doneSteps = collect($steps)->where('state', 'done')->count();
    $finished = $run?->status === 'paid' && $run->payslips_published_at !== null;
    $status = \App\Filament\Resources\PayrollRuns\PayrollRunResource::standing($run);
    $review = $this->review();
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
        @include('filament.payroll.run-figures', ['count' => count($steps)])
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
