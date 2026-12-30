{{-- Step 4 · Run payroll: what still stops it, everything that can be added or corrected first, and each calculation so far. --}}
@if (! $run)
    <x-pos.step-wait icon="heroicon-o-play-circle" :title="$this->monthLabel().' has not started'" />
@else
    @php
        $blockers = $run->isEditable() ? $this->blockers() : [];
        $attendanceBlocks = collect($blockers)->contains(fn (string $r) => str_starts_with($r, 'Attendance first'));
        $checksBlock = collect($blockers)->contains(fn (string $r) => ! str_starts_with($r, 'Attendance first'));
        $story = $this->story();
    @endphp

    @if ($blockers !== [])
        <x-pos.step-banner tone="warning" :title="count($blockers).' '.\Illuminate\Support\Str::plural('thing', count($blockers)).' before the run can start'">
            <ul class="pos-step-reasons">
                @foreach ($blockers as $reason)
                    @php
                        [$what, $why] = str_contains($reason, ': ') ? explode(': ', $reason, 2) : [$reason, ''];
                    @endphp
                    <li><strong>{{ $what }}</strong>@if ($why) {{ $why }}@endif</li>
                @endforeach
            </ul>
            @if ($attendanceBlocks && $checksBlock)
                <x-slot:aside>
                    <x-filament::button size="sm" color="gray" wire:click="goTo('attendance')">Attendance</x-filament::button>
                    <x-filament::button size="sm" color="gray" wire:click="goTo('checks')">Pre-payroll checks</x-filament::button>
                </x-slot:aside>
            @endif
        </x-pos.step-banner>
    @elseif (! $run->isEditable())
        <x-pos.step-banner tone="clear" icon="heroicon-o-calculator" :title="'Calculated '.\App\Support\Tenancy\ViewerClock::at($run->calculated_at)?->format('j M Y, H:i')">
            <x-slot:aside>@if ($this->reopenAction->isVisible()) {{ $this->reopenAction }} @endif</x-slot:aside>
        </x-pos.step-banner>
    @elseif ($run->calculated_at === null)
        <x-pos.step-banner tone="idle" icon="heroicon-o-bolt" title="Ready to calculate" />
    @endif

    @if ($run->isEditable())
        <section class="pos-step-group" aria-label="Add or correct">
            <h3 class="pos-step-subhead">Add or correct</h3>
            @include('filament.payroll.corrections', ['run' => $run])
        </section>
    @endif

    @if ($story && $story['history'] !== [])
        <section class="pos-step-group" aria-label="Calculations">
            <h3 class="pos-step-subhead">Calculations</h3>
            <ol class="pos-run-history" data-history>
                @foreach ($story['history'] as $h)
                    <li>
                        <span class="pos-run-history-when">{{ \App\Support\Tenancy\ViewerClock::at($h['when'])?->format('j M, H:i') }}</span>
                        <span class="pos-run-history-by">{{ $h['by'] }}</span>
                        <span class="pos-run-history-net">{{ \App\Support\Money\IndianNumber::format($h['net'], 2) }}</span>
                        <span class="pos-run-change" data-dir="{{ $h['change'] > 0 ? 'up' : ($h['change'] < 0 ? 'down' : 'flat') }}">{{ $h['change'] === null ? 'First' : ($h['change'] == 0.0 ? 'No change' : ($h['change'] > 0 ? '+' : '−').\App\Support\Money\IndianNumber::format(abs($h['change']), 2)) }}</span>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    <div class="pos-step-actions">
        @if ($this->calculateInBackgroundAction->isVisible() && $blockers === []) {{ $this->calculateInBackgroundAction }} @endif
        @if ($this->reportAction->isVisible()) {{ $this->reportAction }} @endif
        @if ($url = $this->runUrl())
            <a href="{{ $url }}" wire:navigate class="pos-step-link">Open the run<x-filament::icon icon="heroicon-m-arrow-up-right" class="pos-step-link-icon" /></a>
        @endif
    </div>
@endif
