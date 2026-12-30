<x-filament-panels::page>
    {{-- The salary structure builder in the step kit (theme.css .pos-step-*): the step rail on the left, the open step on the
         right, what stops the step said once at the top, and Back / Next naming the steps either side. --}}
    @php
        $steps = \App\Filament\Pages\SalaryStructureBuilder::STEPS;
        $current = $steps[$this->step] ?? $steps[0];
        $count = count($steps);
        $locked = $this->locked();
        $structure = $this->structure();
        $english = ($this->data['input_mode'] ?? 'list') === 'english';
        $money = fn ($value) => $value === null ? '—' : \App\Support\Money\IndianNumber::format((float) $value, 0);
    @endphp
    <div class="grid gap-6 lg:grid-cols-5">
        <nav aria-label="Salary structure steps">
            <x-filament::section compact>
                <ol class="pos-step-rail is-flush">
                    @foreach ($steps as $i => $s)
                        @php
                            $state = $i < $this->step ? 'done' : ($i === $this->step ? 'current' : 'waiting');
                            $open = $i <= $this->reached;
                        @endphp
                        <li data-state="{{ $state }}">
                            <button type="button" wire:click="goTo({{ $i }})" @disabled(! $open) class="pos-step-rail-btn" data-state="{{ $state }}"
                                @if ($i === $this->step) aria-current="step" @endif>
                                <span class="pos-step-rail-dot" aria-hidden="true">
                                    @if ($state === 'done')
                                        <x-filament::icon icon="heroicon-m-check" class="pos-step-rail-check" />
                                    @else
                                        {{ $i + 1 }}
                                    @endif
                                </span>
                                <span class="pos-step-rail-label">{{ $s['label'] }}</span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            </x-filament::section>
        </nav>

        <div class="grid gap-6 lg:col-span-4">
            @if ($locked)
                <x-pos.step-banner tone="pending" title="Waiting for approval"
                    sub="You can change it once it is approved or sent back.">
                    <x-slot:aside>
                        <a href="{{ \App\Filament\Resources\SalaryStructures\SalaryStructureResource::getUrl('edit', ['record' => $structure]) }}" wire:navigate class="pos-step-link">Open approvals<x-filament::icon icon="heroicon-m-arrow-up-right" class="pos-step-link-icon" /></a>
                    </x-slot:aside>
                </x-pos.step-banner>
            @endif

            <form wire:submit="{{ $this->isLast() ? 'saveDraft' : 'next' }}">
                <x-filament::section :heading="($this->step + 1).'. '.$current['label']" :description="$current['help']">
                    <div class="pos-step">
                        <p class="pos-step-count" style="--pos-step-pct: {{ (int) round(($this->step + 1) * 100 / max(1, $count)) }}">Step {{ $this->step + 1 }} of {{ $count }}</p>

                        @if ($this->problems !== [])
                            <x-pos.step-banner tone="blocked" title="Fix {{ count($this->problems) === 1 ? 'this' : 'these' }} to carry on">
                                <ul class="pos-step-reasons">@foreach ($this->problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                            </x-pos.step-banner>
                        @endif

                        {{ $this->form }}

                        {{-- Components, plain English: the button and what each line was read as --}}
                        @if ($current['key'] === 'components' && $english)
                            <div class="pos-step-actions">
                                <x-filament::button type="button" wire:click="convert" icon="heroicon-m-sparkles" wire:target="convert">Turn into components</x-filament::button>
                            </div>
                            @if ($this->report !== [])
                                <ul class="pos-step-rules" aria-live="polite">
                                    @foreach ($this->report as $entry)
                                        @php
                                            [$tone, $icon] = match ($entry['status']) {
                                                'error' => ['blocked', 'heroicon-m-exclamation-circle'],
                                                'skipped' => ['na', 'heroicon-m-minus-circle'],
                                                'note' => ['warning', 'heroicon-m-information-circle'],
                                                'new' => ['pending', 'heroicon-m-plus-circle'],
                                                default => ['clear', 'heroicon-m-check-circle'],
                                            };
                                        @endphp
                                        <li data-tone="{{ $tone }}">
                                            <span class="pos-step-rule-icon" aria-hidden="true"><x-filament::icon :icon="$icon" class="pos-step-rule-svg" /></span>
                                            <span class="pos-step-rule-text">
                                                <strong>{{ $entry['line'] }}</strong>
                                                <span @class(['is-alert' => $entry['status'] === 'error'])>{{ $entry['status'] === 'error' ? $entry['text'] : ($entry['status'] === 'skipped' ? $entry['text'] : 'Read as: '.$entry['text']) }}</span>
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        @endif

                        {{-- Check: the breakup for the sample --}}
                        @if ($current['key'] === 'check')
                            @php $b = $this->breakup(); @endphp
                            @if ($b['problems'] !== [])
                                <x-pos.step-banner tone="blocked" title="The components need a fix first">
                                    <ul class="pos-step-reasons">@foreach ($b['problems'] as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                                    <x-slot:aside><button type="button" class="pos-step-link" wire:click="goTo(2)">Back to components</button></x-slot:aside>
                                </x-pos.step-banner>
                            @else
                                @php $t = $b['totals']; @endphp
                                @if ($b['warnings'] === [])
                                    <x-pos.step-banner tone="clear" title="Adds up" />
                                @else
                                    <x-pos.step-banner tone="warning" title="Have a look">
                                        <ul class="pos-step-reasons">@foreach ($b['warnings'] as $warning)<li>{{ $warning }}</li>@endforeach</ul>
                                    </x-pos.step-banner>
                                @endif
                                @php
                                    // 2026-12-07: employee PF and ESI as payroll deducts them.
                                    $esiRate = fn (?float $rate) => rtrim(rtrim(\App\Support\Money\IndianNumber::format(((float) $rate) * 100, 2), '0'), '.').'%';
                                    $takeHome = round($t['gross'] - $t['deductions'] - $t['pf_employee'] - $t['esi_employee'], 2);
                                    // 2026-12-22: employer PF and its charges each inside the CTC or over it, as the structure has them.
                                    $charges = $t['pf_charges'] > 0 ? [['PF administration and insurance (EDLI)', $t['pf_charges']]] : [];
                                    $companyPf = $t['pf_over_ctc'] ? [] : [['Employer PF', $t['pf_employer']], ...($t['pf_charges_in_ctc'] ? $charges : [])];
                                    $overCtc = $t['pf_over_ctc'] ? [['Employer PF', $t['pf_employer']], ...$charges] : ($t['pf_charges_in_ctc'] ? [] : $charges);
                                @endphp
                                <dl class="pos-step-stats">
                                    <div class="pos-step-stat is-key"><dt>CTC a month</dt><dd>{{ $money($t['ctc_monthly']) }}</dd></div>
                                    <div class="pos-step-stat" data-tone="idle"><dt>Gross pay a month</dt><dd>{{ $money($t['gross']) }}</dd></div>
                                    <div class="pos-step-stat" data-tone="na"><dt>Employer PF a month</dt><dd>{{ $money($t['pf_employer']) }}</dd></div>
                                    @if (($t['gratuity_in_ctc'] ?? false) && ($t['gratuity'] ?? 0) > 0)
                                        <div class="pos-step-stat" data-tone="na" data-gratuity-stat><dt>Gratuity a month</dt><dd>{{ $money($t['gratuity']) }}</dd></div>
                                    @endif
                                    <div class="pos-step-stat" data-tone="idle"><dt>Take-home a month</dt><dd>{{ $money($takeHome) }}</dd></div>
                                </dl>
                                <div class="pos-step-table-wrap" tabindex="0">
                                    <table class="pos-step-table">
                                        <thead><tr><th>Component</th><th>Worked out as</th><th class="is-num">A month</th><th class="is-num">A year</th></tr></thead>
                                        <tbody>
                                            @foreach ($b['rows'] as $row)
                                                <tr>
                                                    <td>{{ $row['name'] }}@if ($row['type'] !== 'earning')<span class="pos-step-note"> {{ config('humiq.payroll.component_types.'.$row['type'], $row['type']) }}</span>@endif @if ($row['nature'] === 'variable')<span class="pos-step-note"> variable</span>@endif</td>
                                                    <td>{{ $row['how'] }}@if ($row['missing'])<span class="pos-step-note"> — type a sample amount above</span>@endif</td>
                                                    <td class="is-num">{{ $money($row['monthly']) }}</td>
                                                    <td class="is-num">{{ $money($row['annual']) }}</td>
                                                </tr>
                                            @endforeach
                                            @foreach ($companyPf as [$label, $amount])
                                                <tr>
                                                    <td>{{ $label }}</td><td>Worked out by payroll</td>
                                                    <td class="is-num">{{ $money($amount) }}</td><td class="is-num">{{ $money($amount * 12) }}</td>
                                                </tr>
                                            @endforeach
                                            <tr>
                                                <td>Employer ESI</td><td>{{ $t['esi_covered'] ? $esiRate($t['esi_employer_rate']).' of '.$money($t['esi_wages']) : 'Not covered' }}</td>
                                                <td class="is-num">{{ $money($t['esi_employer']) }}</td><td class="is-num">{{ $money($t['esi_employer'] * 12) }}</td>
                                            </tr>
                                            @if (($t['lwf_employer'] ?? 0) > 0)
                                                <tr>
                                                    <td>Employer labour welfare fund</td><td>{{ $money($t['lwf_employer_year']) }} a year, set aside monthly</td>
                                                    <td class="is-num">{{ $money($t['lwf_employer']) }}</td><td class="is-num">{{ $money($t['lwf_employer'] * 12) }}</td>
                                                </tr>
                                            @endif
                                            @if ($t['bonus_in_ctc'])
                                                <tr>
                                                    <td>Statutory bonus</td><td>{{ match (true) { $t['bonus_set_aside'] > 0 => 'Set aside monthly, paid once a year', $t['bonus_wages'] > $t['bonus_wage_ceiling'] => 'Not due: Basic and DA are above '.$money($t['bonus_wage_ceiling']), default => 'Nothing to set aside' } }}</td>
                                                    <td class="is-num">{{ $money($t['bonus_set_aside']) }}</td><td class="is-num">{{ $money($t['bonus_set_aside'] * 12) }}</td>
                                                </tr>
                                            @endif
                                            <tr>
                                                <td><strong>Total (CTC)</strong></td><td></td>
                                                <td class="is-num"><strong>{{ $money($t['breakup']) }}</strong></td><td class="is-num"><strong>{{ $money($t['breakup'] * 12) }}</strong></td>
                                            </tr>
                                            @foreach ($overCtc as [$label, $amount])
                                                <tr>
                                                    <td>{{ $label }}</td><td>Over the CTC</td>
                                                    <td class="is-num">{{ $money($amount) }}</td><td class="is-num">{{ $money($amount * 12) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div class="pos-step-table-wrap" tabindex="0">
                                    <table class="pos-step-table">
                                        <thead><tr><th>Deducted from pay</th><th>Worked out as</th><th class="is-num">A month</th><th class="is-num">A year</th></tr></thead>
                                        <tbody>
                                            <tr>
                                                <td>PF (employee)</td><td>{{ $t['pf_employee'] > 0 ? 'At the same rate as employer PF' : 'Not covered' }}</td>
                                                <td class="is-num">{{ $money($t['pf_employee']) }}</td><td class="is-num">{{ $money($t['pf_employee'] * 12) }}</td>
                                            </tr>
                                            <tr>
                                                <td>ESI (employee)</td>
                                                <td>
                                                    @if (! $t['esi_applies'])
                                                        Not covered
                                                    @elseif ($t['esi_covered'])
                                                        {{ $esiRate($t['esi_employee_rate']) }} of ESI wages {{ $money($t['esi_wages']) }}
                                                    @elseif ((float) $t['esi_eligibility_wages'] <= 0)
                                                        No earning is marked ESI applicable
                                                    @else
                                                        Not covered: ESI wages {{ $money($t['esi_eligibility_wages']) }} are above {{ $money($t['esi_wage_ceiling']) }}
                                                    @endif
                                                </td>
                                                <td class="is-num">{{ $money($t['esi_employee']) }}</td><td class="is-num">{{ $money($t['esi_employee'] * 12) }}</td>
                                            </tr>
                                            @if ($t['deductions'] > 0)
                                                <tr>
                                                    <td>Other deductions</td><td>In this structure</td>
                                                    <td class="is-num">{{ $money($t['deductions']) }}</td><td class="is-num">{{ $money($t['deductions'] * 12) }}</td>
                                                </tr>
                                            @endif
                                            <tr>
                                                <td><strong>Take-home</strong></td><td>Before professional tax and income tax</td>
                                                <td class="is-num"><strong>{{ $money($takeHome) }}</strong></td><td class="is-num"><strong>{{ $money($takeHome * 12) }}</strong></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        @endif

                        {{-- Save: the structure read back, and what happens next --}}
                        @if ($current['key'] === 'save')
                            @php $s = $this->summary(); @endphp
                            @if ($s['problems'] !== [])
                                <x-pos.step-banner tone="blocked" title="The components need a fix first">
                                    <ul class="pos-step-reasons">@foreach ($s['problems'] as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                                    <x-slot:aside><button type="button" class="pos-step-link" wire:click="goTo(2)">Back to components</button></x-slot:aside>
                                </x-pos.step-banner>
                            @endif
                            <div class="pos-step-review">
                                <section class="pos-step-group" aria-label="The structure">
                                    <div class="pos-step-group-head">
                                        <h3 class="pos-step-subhead">The structure</h3>
                                        <button type="button" class="pos-step-link" wire:click="goTo(0)">Edit<span class="fi-sr-only"> name and company</span><x-filament::icon icon="heroicon-m-pencil-square" class="pos-step-link-icon" /></button>
                                    </div>
                                    <dl class="pos-step-ledger">
                                        @foreach ($s['basics'] as [$label, $value])
                                            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                        @endforeach
                                    </dl>
                                </section>
                                <section class="pos-step-group" aria-label="Components">
                                    <div class="pos-step-group-head">
                                        <h3 class="pos-step-subhead">Components, in the order they are worked out</h3>
                                        <button type="button" class="pos-step-link" wire:click="goTo(2)">Edit<span class="fi-sr-only"> components</span><x-filament::icon icon="heroicon-m-pencil-square" class="pos-step-link-icon" /></button>
                                    </div>
                                    <ul class="pos-step-rules">
                                        @foreach ($s['sentences'] as $i => $line)
                                            <li data-tone="{{ $line['new'] ? 'pending' : 'idle' }}">
                                                <span class="pos-step-rule-icon" aria-hidden="true">{{ $i + 1 }}.</span>
                                                <span class="pos-step-rule-text"><strong>{{ $line['text'] }}</strong>@if ($line['new'])<span>New: added to your component list.</span>@endif</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </section>
                                <p class="pos-step-note">Someone else with approval rights must approve it.</p>
                                @if ($s['existing'])
                                    <p class="pos-step-note">Employees already on it are paid by the new rules from {{ $s['date'] }}.</p>
                                @endif
                            </div>
                        @endif

                        <div class="pos-step-foot">
                            <div>
                                @if ($this->step > 0)
                                    <x-filament::button color="gray" icon="heroicon-m-arrow-left" wire:click="previous" type="button">{{ $this->stepLabel($this->step - 1) }}</x-filament::button>
                                @endif
                            </div>
                            <div class="pos-step-foot-end">
                                <x-filament::link :href="\App\Filament\Resources\SalaryStructures\SalaryStructureResource::getUrl('index')" color="gray">Cancel</x-filament::link>
                                @if ($this->isLast())
                                    <x-filament::button type="submit" color="gray" icon="heroicon-m-document" :disabled="$locked">Save as draft</x-filament::button>
                                    <x-filament::button type="button" wire:click="sendForApproval" icon="heroicon-m-paper-airplane" :disabled="$locked">Send for approval</x-filament::button>
                                @else
                                    <x-filament::button type="submit" icon="heroicon-m-arrow-right" icon-position="after">Next: {{ $this->stepLabel($this->step + 1) }}</x-filament::button>
                                @endif
                            </div>
                        </div>
                    </div>
                </x-filament::section>
            </form>
        </div>
    </div>
</x-filament-panels::page>
