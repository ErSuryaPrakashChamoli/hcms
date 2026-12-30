{{-- The result: where the money goes, why it moved, everybody in it, and the totals. Needs $r (PayrollRunReview) and $runUrl. --}}
@php
    $story = $this->story();
    $people = $this->employees();
    $money = fn ($v) => \App\Support\Money\IndianNumber::format((float) $v, 2);
    $signed = fn ($v) => ($v > 0 ? '+' : ($v < 0 ? '−' : '')).\App\Support\Money\IndianNumber::format(abs((float) $v), 2);
@endphp
<div class="pos-step-review" data-review>
    @include('filament.payroll.run-money', ['split' => $story])

    @include('filament.payroll.run-change', ['label' => $this->monthLabel()])

    <section class="pos-step-group" aria-label="Employees">
        <div class="pos-run-people-head">
            <h3 class="pos-step-subhead">Employees</h3>
            <div class="pos-run-chips" role="group" aria-label="Show">
                @foreach (\App\Filament\Pages\RunPayroll::PEOPLE_FILTERS as $key => $label)
                    @if ($key === 'all' || ($people['counts'][$key] ?? 0) > 0)
                        <button type="button" wire:click="filterPeople('{{ $key }}')" aria-pressed="{{ $this->show === $key ? 'true' : 'false' }}" data-filter="{{ $key }}">{{ $label }} <span>{{ $people['counts'][$key] ?? 0 }}</span></button>
                    @endif
                @endforeach
            </div>
            <label class="pos-run-find"><span class="sr-only">Find an employee</span><x-filament::icon icon="heroicon-m-magnifying-glass" class="pos-run-find-icon" /><input type="search" wire:model.live.debounce.300ms="find" placeholder="Name, code or department"></label>
        </div>
        <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="Employees in the run">
            <table class="pos-step-table pos-run-people">
                <thead><tr><th>Employee</th><th class="is-num">Paid days</th><th class="is-num">Earnings</th><th class="is-num">Deductions</th><th class="is-num">Net pay</th>@if ($r['previous'])<th class="is-num">On {{ $r['previous']['label'] }}</th>@endif<th><span class="sr-only">Open</span></th></tr></thead>
                <tbody>
                    @forelse ($people['rows'] as $p)
                        <tr wire:key="person-{{ $p['id'] }}" data-status="{{ $p['status'] }}">
                            <td><strong>{{ $p['name'] }}</strong><small>{{ collect([$p['code'], $p['department']])->filter()->implode(' · ') }}</small>@if ($p['issue'])<small class="pos-run-issue">{{ $p['issue'] }}</small>@endif</td>
                            <td class="is-num">{{ rtrim(rtrim(\App\Support\Money\IndianNumber::format($p['paid_days'], 2), '0'), '.') }}@if ($p['lop_days'] > 0)<small>{{ rtrim(rtrim(\App\Support\Money\IndianNumber::format($p['lop_days'], 2), '0'), '.') }} LOP</small>@endif</td>
                            <td class="is-num">{{ $money($p['earnings']) }}</td><td class="is-num">{{ $money($p['deductions']) }}</td>
                            <td class="is-num"><strong>{{ $money($p['net']) }}</strong></td>
                            @if ($r['previous'])<td class="is-num"><span class="pos-run-change" data-dir="{{ $p['change'] > 0 ? 'up' : ($p['change'] < 0 ? 'down' : 'flat') }}">{{ $p['change'] === null ? 'New' : ($p['change'] == 0.0 ? 'Same' : $signed($p['change'])) }}</span></td>@endif
                            <td class="is-num"><button type="button" class="pos-prc-link" wire:click="mountAction('breakdown', { entry: {{ $p['id'] }} })" aria-label="Breakdown of {{ $p['name'] }}">Breakdown</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="pos-run-none">Nobody here</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($people['total'] > count($people['rows']))
            <button type="button" class="pos-step-link" wire:click="morePeople">Show more ({{ \App\Support\Money\IndianNumber::format($people['total'] - count($people['rows'])) }})</button>
        @endif
    </section>

    @include('filament.payroll.run-totals')

    @include('filament.pages.run-payroll.files')
</div>
