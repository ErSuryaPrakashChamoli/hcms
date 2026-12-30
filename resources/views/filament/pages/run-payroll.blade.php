<x-filament-panels::page>
    {{-- Streamline S2: the guided payroll run. The month and its eight steps on top (header), the open step, and the one
         thing to do next in the bar at the bottom (dock, RunPayroll::nextUp). Each step is its own partial in run-payroll/,
         built from the step kit (.pos-step-*) and the run's own pieces (.pos-run-*, theme.css). --}}
    @php
        $many = $this->isMany();
    @endphp
    @if ($many && count($this->companies()) > 1)
        <div class="pos-prm-scope" role="group" aria-label="Run payroll for">
            <button type="button" wire:click="setScope('one')" aria-pressed="{{ $many ? 'false' : 'true' }}">One company</button>
            <button type="button" wire:click="setScope('many')" aria-pressed="{{ $many ? 'true' : 'false' }}">Several companies</button>
        </div>
    @endif
    @if ($many)
        <div class="grid gap-6" wire:key="run-many" @unless ($this->ready) wire:init="load" @endunless>
            <x-filament::section :heading="'Payroll of several companies · '.$this->monthLabel()">
                <div class="pos-step">
                    <div class="pos-step-pickers is-row">
                        <label class="pos-step-picker">
                            <span>Pay month</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select wire:model.live="month" :disabled="$this->batch !== null">
                                    @foreach ($this->monthOptions() as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                    </div>
                    @include('filament.pages.run-payroll.companies')
                </div>
            </x-filament::section>
        </div>
    @else
    @php
        $steps = $this->steps();
        $index = collect($steps)->search(fn ($s) => $s['key'] === $this->step);
        $index = $index === false ? 0 : $index;
        $current = $steps[$index];
        $run = $this->run();
    @endphp
    <div class="pos-run" wire:key="run-one" wire:init="load" x-data="posPayrollRun" data-step="{{ $current['key'] }}" data-progress="{{ $run ? route('payroll-runs.progress', $run) : '' }}"
        x-on:payroll-queued.window="watch()">
        @include('filament.pages.run-payroll.header')

        <section class="pos-run-stage" aria-labelledby="pos-run-title" wire:key="stage-{{ $current['key'] }}">
            <h2 class="pos-run-stage-title" id="pos-run-title" tabindex="-1" x-ref="title"><span>{{ $index + 1 }}</span>{{ $current['label'] }}</h2>
            <div class="pos-step">
                @if ($this->companyId() === null)
                    <x-pos.step-wait icon="heroicon-o-building-office-2" title="Add a company first" text="Payroll runs per company." />
                @elseif (! $this->ready)
                    <div class="pos-step-loading" role="status"><x-filament::loading-indicator class="pos-step-loading-icon" /> Loading the month…</div>
                @else
                    @include('filament.pages.run-payroll.'.$current['key'])
                @endif
            </div>
        </section>

        @include('filament.pages.run-payroll.dock')
        @include('filament.pages.run-payroll.calculating')
    </div>
    @endif
</x-filament-panels::page>
