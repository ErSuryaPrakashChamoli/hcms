{{-- Step 5 · Review and approve: where approval stands (one banner), the calculated month's review, then the actions. --}}
@if (! $run)
    <x-pos.step-wait title="Run payroll first" go="calculate" go-label="Run payroll" />
@else
    @php
        [$tone, $icon, $title, $sub] = match ($run->status) {
            'draft' => ['na', 'heroicon-o-calculator', 'Calculate the month first', null],
            'calculated' => ['idle', 'heroicon-o-shield-check', 'Validate the result', 'A run with blocking exceptions cannot go further.'],
            'validated' => ['pending', 'heroicon-o-clock', 'Waiting for approval', 'Someone other than the person who ran it approves it.'],
            default => ['clear', 'heroicon-o-check-badge', 'Approved'.($run->approved_at ? ' on '.$run->approved_at->format('j M Y') : ''), null],
        };
    @endphp

    @if ($run->status === 'draft')
        <x-pos.step-wait icon="heroicon-o-calculator" :title="$title" go="calculate" go-label="Run payroll" />
    @else
        <x-pos.step-banner :tone="$tone" :icon="$icon" :title="$title" :sub="$sub" />
    @endif

    @php($skips = $this->skips())
    @if ($skips !== [])
        <x-pos.step-banner tone="warning" icon="heroicon-o-forward" :title="count($skips).' '.\Illuminate\Support\Str::plural('check', count($skips)).' skipped'">
            <ul class="pos-step-reasons" data-skips>
                @foreach ($skips as $skip)
                    <li><strong>{{ $skip['label'] }}</strong> {{ collect([$skip['note'], $skip['by'], $skip['at']])->filter()->implode(' · ') }}</li>
                @endforeach
            </ul>
        </x-pos.step-banner>
    @endif
    @if ($run->left_out)
        <x-pos.step-banner tone="warning" icon="heroicon-o-user-minus" :title="count($run->left_out).' left out, not paid this month'">
            <ul class="pos-step-reasons" data-left-out>
                @foreach (array_slice($run->left_out, 0, 20) as $person)
                    <li><strong>{{ $person['code'] ?? '' }} {{ $person['name'] ?? '' }}</strong> {{ $person['why'] ?? '' }}</li>
                @endforeach
                @if (count($run->left_out) > 20)<li>and {{ count($run->left_out) - 20 }} more</li>@endif
            </ul>
        </x-pos.step-banner>
    @endif
    @php($stuck = $run->status === 'calculated' ? $run->entries()->where('status', 'exception')->with('employee.person')->limit(20)->get() : collect())
    @if ($stuck->isNotEmpty())
        <x-pos.step-banner tone="blocked" title="Payroll cannot pay these people">
            <ul class="pos-step-reasons" data-stuck>
                @foreach ($stuck as $entry)
                    <li><strong>{{ $entry->employee?->auditLabel() }}</strong> {{ collect($entry->exceptions)->first(fn ($e) => ($e['blocking'] ?? false) || in_array($e['type'] ?? null, \App\Domain\Payroll\Services\PayrollCalculator::BLOCKING, true))['message'] ?? '' }}</li>
                @endforeach
            </ul>
            <x-slot:aside>
                <x-filament::button size="sm" color="gray" icon="heroicon-m-arrow-left" wire:click="goTo('checks')">Fix</x-filament::button>
                @if ($this->leaveOutAction->isVisible()) {{ $this->leaveOutAction }} @endif
            </x-slot:aside>
        </x-pos.step-banner>
    @endif

    @if ($r = $this->review())
        @include('filament.pages.run-payroll.review', ['r' => $r, 'runUrl' => $this->runUrl()])
    @endif

    <div class="pos-step-actions">
        @if ($this->validateAction->isVisible()) {{ $this->validateAction }} @endif
        @if ($this->approveAction->isVisible()) {{ $this->approveAction }} @endif
        @if ($this->reopenAction->isVisible()) {{ $this->reopenAction }} @endif
        @if ($run->status !== 'draft' && $this->reportAction->isVisible()) {{ $this->reportAction }} @endif
        @if ($run->isEditable() && $run->status !== 'draft')
            <x-filament::button color="gray" icon="heroicon-o-pencil-square" wire:click="goTo('calculate')">Add or correct</x-filament::button>
        @endif
        @if ($run->status !== 'draft' && ($url = $this->runUrl()))
            <a href="{{ $url }}" wire:navigate class="pos-step-link">Open the run<x-filament::icon icon="heroicon-m-arrow-up-right" class="pos-step-link-icon" /></a>
        @endif
    </div>
@endif
