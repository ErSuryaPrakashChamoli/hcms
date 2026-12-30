<x-filament-widgets::widget>
    {{-- The top of the payroll run page, in the look of Run payroll: header with the track, the chosen step's figures, Add or correct, the money. --}}
    @if ($run === null)
        <p class="pos-step-note">Not available.</p>
    @else
        @php
            $labels = \App\Domain\Payroll\Services\PayrollRunCockpit::STEPS;
            $keys = array_keys($labels);
            $at = array_search('current', $states, true) ?: 'pay';
            $reached = (int) array_search($at, $keys, true);
            $doneSteps = count(array_keys($states, 'done', true));
            $finished = $run->status === 'paid';
            $status = \App\Filament\Resources\PayrollRuns\PayrollRunResource::standing($run);
        @endphp
        {{-- Keyed by the step the run is on: when it moves on, the track opens on the new step. --}}
        <div class="pos-run" wire:init="load" wire:key="run-{{ $run->id }}-{{ $run->status }}" x-data="{ step: @js($at) }"
            x-init="$nextTick(() => { const li = $refs.track.querySelector('[aria-current]')?.closest('li'); if (li) $refs.track.scrollLeft = li.offsetLeft - ($refs.track.clientWidth - li.offsetWidth) / 2 })">
            <header class="pos-run-hero" @if ($finished) data-finished @endif>
                <div class="pos-run-hero-top">
                    <div class="pos-run-hero-main">
                        <p class="pos-run-company">{{ $run->company?->name }}</p>
                        <p class="pos-run-month">{{ \Carbon\CarbonImmutable::create($run->period->year, $run->period->month, 1)->format('F Y') }}</p>
                        <p class="pos-run-status" data-tone="{{ $status[1] }}"><span class="pos-run-status-dot" aria-hidden="true"></span>{{ $status[0] }} · {{ $run->period->rangeLabel() }}@if ($run->reopen_count > 0) · reopened {{ $run->reopen_count }}×@endif</p>
                        @if ($guided !== null && ! $finished)
                            <a class="pos-run-guided" href="{{ $guided }}">Open in Run payroll<x-filament::icon icon="heroicon-m-arrow-right" class="pos-run-guided-icon" /></a>
                        @endif
                    </div>
                    @include('filament.payroll.run-figures', ['count' => count($labels)])
                </div>
                <nav aria-label="Payroll steps" class="pos-run-track-nav" x-ref="track">
                    <ol class="pos-run-track is-short" style="--n: {{ count($labels) }}; --at: {{ $reached }}">
                        @foreach ($labels as $key => $label)
                            <li data-state="{{ $states[$key] }}">
                                <button type="button" x-on:click="step = '{{ $key }}'" data-step="{{ $key }}" data-state="{{ $states[$key] }}" @if ($key === $at) aria-current="step" @endif x-bind:aria-current="step === '{{ $key }}' ? 'step' : null"
                                    aria-label="{{ $loop->iteration.'. '.$label.': '.match ($states[$key]) { 'done' => 'done', 'current' => 'open', default => 'to do' } }}">
                                    <span class="pos-run-node" aria-hidden="true">@if ($states[$key] === 'done')<x-filament::icon icon="heroicon-m-check" class="pos-run-node-icon" />@else{{ $loop->iteration }}@endif</span>
                                    <span class="pos-run-node-label">{{ $label }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ol>
                </nav>
            </header>

            <section class="pos-run-stage" aria-label="The chosen step">
                @if ($steps === null)
                    <div class="pos-step-loading" role="status"><x-filament::loading-indicator class="pos-step-loading-icon" /> Loading the run…</div>
                @else
                    @foreach ($steps as $step)
                        <div class="pos-step" x-show="step === '{{ $step['key'] }}'" @if ($step['key'] !== $at) x-cloak @endif data-step-facts="{{ $step['key'] }}">
                            <h2 class="pos-run-stage-title"><span>{{ $loop->iteration }}</span>{{ $step['label'] }}@if ($step['optional'])<small>Optional</small>@endif</h2>
                            <dl class="pos-run-counts">
                                @foreach ($step['counters'] as $counter)
                                    @php
                                        $value = $counter['value'];
                                        $of = is_string($value) && preg_match('/^(\d+) of (\d+)$/', $value, $m) ? [(int) $m[1], (int) $m[2]] : null;
                                        $answer = in_array($value, ['Yes', 'No'], true) ? $value : null;
                                    @endphp
                                    <div @if (in_array($value, [0, null], true)) data-none @endif @if ($of || $answer) data-look="{{ $of ? 'ring' : 'answer' }}" @endif @if ($answer === 'Yes' || ($of && $of[1] > 0 && $of[0] >= $of[1])) data-done @endif>
                                        @if ($of)
                                            <span class="pos-run-count-ring" style="--pct: {{ $of[1] > 0 ? min(100, round($of[0] / $of[1] * 100)) : 0 }}" aria-hidden="true"></span>
                                        @elseif ($answer)
                                            <span class="pos-run-answer" aria-hidden="true"><x-filament::icon :icon="$answer === 'Yes' ? 'heroicon-m-check' : 'heroicon-o-shield-check'" /></span>
                                        @endif
                                        <dt>{{ $counter['label'] }}</dt><dd>{{ $value ?? '—' }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    @endforeach
                @endif
                @if ($run->isEditable())
                    <div class="pos-step-group">
                        <h3 class="pos-step-subhead">Add or correct</h3>
                        @include('filament.payroll.corrections', ['run' => $run])
                    </div>
                @else
                    @php
                        $reopen = $run->status === 'approved' ? $this->reopenAction : $this->reopenMonthAction;
                    @endphp
                    @if ($reopen->isVisible())
                        <x-pos.step-banner tone="pending" icon="heroicon-o-lock-open" title="Reopen to correct attendance, pay or deductions">
                            <x-slot:aside>{{ $reopen }}</x-slot:aside>
                        </x-pos.step-banner>
                    @endif
                @endif
            </section>

            @if ($split !== null)
                <section class="pos-run-stage" aria-label="The month's pay">
                    @include('filament.payroll.run-money')
                    @include('filament.payroll.run-totals', ['r' => $review])
                </section>
            @endif
        </div>
    @endif
    <x-filament-actions::modals />
</x-filament-widgets::widget>
