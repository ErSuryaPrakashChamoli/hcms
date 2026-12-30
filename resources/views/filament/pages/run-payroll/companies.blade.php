{{--
    Several companies at one go: tick the ones to run, press the stage. Each company shows where its month stands and what
    is still open; the queue is worked one company per request (the keyed wire:init asks for the next).
--}}
@php
    $names = $this->companies();
    $busy = $this->queue !== [];
    $working = $busy ? $this->queue[0][1] : null;
    $pickable = collect($this->board)->filter(fn (array $s) => $s['people'] > 0)->keys()->map(fn ($id) => (string) $id);
    $allPicked = $pickable->isNotEmpty() && $pickable->diff($this->picked)->isEmpty();
    $labels = [null => 'Not started', 'draft' => 'Draft', 'calculated' => 'Calculated', 'validated' => 'Waiting for approval', 'approved' => 'Approved', 'finalized' => 'Closed', 'paid' => 'Paid'];
    $stages = ['runMany', 'approveMany', 'closeMany', 'publishMany'];
@endphp
@if ($busy)<span wire:key="pump-{{ $this->pumped }}" wire:init="pump" hidden></span>@endif

<div class="pos-prm" data-companies @if ($busy) aria-busy="true" @endif>
    <div class="pos-prm-bar">
        <label class="pos-prm-all">
            <input type="checkbox" class="fi-checkbox-input" wire:click="pickAll" @checked($allPicked) @disabled($busy || $pickable->isEmpty())>
            <span>All companies</span>
        </label>
        <span class="pos-prm-count">{{ count($this->picked) }} of {{ count($names) }} chosen</span>
        <div class="pos-prm-actions">
            @if ($this->batch !== null)
                <span class="pos-prm-progress" role="status"><x-filament::loading-indicator class="pos-step-loading-icon" />
                    {{ \App\Domain\Payroll\Services\PayrollRunBatch::STAGES[$this->batch['stage']][0] }}: {{ $this->batch['done'] + $this->batch['stopped'] + 1 }} of {{ $this->batch['total'] }}. Keep this page open.</span>
            @elseif (! $busy)
                @foreach ($stages as $stage)
                    @if ($this->{$stage.'Action'}->isVisible()) {{ $this->{$stage.'Action'} }} @endif
                @endforeach
            @endif
        </div>
    </div>

    <ul class="pos-prm-list">
        @foreach ($names as $id => $name)
            @php
                $s = $this->board[$id] ?? null;
                $open = $s === null ? 0 : count($s['open']) + ($s['attendance'] ? 0 : 1);
                $tone = match (true) { $s === null, $s['people'] === 0 => 'na', ($s['result']['ok'] ?? true) === false, $s['blocked'] > 0 => 'blocked', $s['stage'] === 'run' && $open > 0 => 'warning', in_array($s['stage'], ['approve', 'close', 'publish'], true) => 'pending', $s['stage'] === null => 'clear', default => 'idle' };
            @endphp
            <li class="pos-prm-item" wire:key="prm-{{ $id }}" data-company="{{ $id }}" data-tone="{{ $tone }}">
                <input type="checkbox" class="fi-checkbox-input" wire:model.live="picked" value="{{ $id }}" aria-label="Choose {{ $name }}" @disabled($busy || $s === null || $s['people'] === 0)>
                <div class="pos-prm-main">
                    <strong>{{ $name }}</strong>
                    @if ($s === null)
                        <span class="pos-prm-meta">Checking…</span>
                    @elseif ($working === $id && $this->batch !== null)
                        <span class="pos-prm-meta">Working…</span>
                    @else
                        <span class="pos-prm-meta">
                            {{ $s['people'] }} {{ \Illuminate\Support\Str::plural('person', $s['people']) }}
                            @if ($s['net'] !== null) · net {{ \App\Support\Money\IndianNumber::format($s['net'], 2) }}@endif
                            @if ($s['exceptions'] > 0) · {{ $s['exceptions'] }} cannot be paid @endif
                            @if ($s['left_out'] > 0) · {{ $s['left_out'] }} left out @endif
                            @if ($s['skipped'] > 0) · {{ $s['skipped'] }} {{ \Illuminate\Support\Str::plural('check', $s['skipped']) }} skipped @endif
                        </span>
                        @if ($s['stage'] === 'run' && $open > 0)
                            <span class="pos-prm-open">Open: {{ implode(', ', array_slice([...($s['attendance'] ? [] : ['Attendance']), ...$s['open']], 0, 4)) }}@if ($open > 4) and {{ $open - 4 }} more @endif</span>
                        @endif
                        @if ($s['result'] ?? null)
                            <span class="pos-prm-result" data-ok="{{ $s['result']['ok'] ? 'yes' : 'no' }}">{{ $s['result']['message'] }}</span>
                        @endif
                    @endif
                </div>
                @if ($s !== null)
                    <span class="pos-step-pill" data-tone="{{ $tone }}">{{ $s['people'] === 0 ? 'Nobody to pay' : ($s['stage'] === 'publish' ? 'Closed' : ($s['stage'] === null && $s['status'] === 'finalized' ? 'Payslips published' : ($labels[$s['status']] ?? $s['status']))) }}</span>
                    @if (! $busy)
                        <button type="button" class="pos-prc-link" wire:click="openCompany({{ $id }}@if ($s['stage'] === 'run' && $open > 0), '{{ $s['attendance'] ? 'checks' : 'attendance' }}'@endif)">{{ $s['stage'] === 'run' && $open > 0 ? 'Fix or skip' : 'Open' }}<x-filament::icon icon="heroicon-m-arrow-right" class="pos-prc-link-icon" /></button>
                    @endif
                @endif
            </li>
        @endforeach
    </ul>
</div>
