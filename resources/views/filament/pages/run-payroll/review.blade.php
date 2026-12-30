{{-- The result: where the money goes, why it moved, everybody in it, and the totals. Needs $r (PayrollRunReview) and $runUrl. --}}
@php
    $t = $r['totals'];
    $story = $this->story();
    $people = $this->employees();
    $money = fn ($v) => number_format((float) $v, 2);
    $signed = fn ($v) => ($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs((float) $v), 2);
    $bridge = $story['bridge'];
    $scale = $bridge ? max(1, $bridge['from']['amount'], $bridge['to'], $bridge['from']['amount'] + collect($bridge['steps'])->where('amount', '>', 0)->sum('amount')) : 1;
@endphp
<div class="pos-step-review" data-review>
    <section class="pos-run-money" aria-label="Where the money goes">
        <div class="pos-run-money-head">
            <h3 class="pos-step-subhead">Where the money goes</h3>
            <p><span>Employer cost</span> <strong>{{ $money($story['cost']) }}</strong></p>
        </div>
        <div class="pos-run-split" aria-hidden="true">
            @foreach ($story['split'] as $part)<span data-part="{{ $part['key'] }}" style="flex-grow: {{ max(0.4, $part['share']) }}; --i: {{ $loop->index }}"></span>@endforeach
        </div>
        <dl class="pos-run-legend">
            @foreach ($story['split'] as $part)
                <div data-part="{{ $part['key'] }}"><dt>{{ $part['label'] }}</dt><dd><strong>{{ $money($part['amount']) }}</strong><span>{{ $part['share'] }}%</span></dd></div>
            @endforeach
        </dl>
    </section>

    <div class="pos-run-pair">
        <section class="pos-step-group" aria-label="Why it changed">
            <h3 class="pos-step-subhead">Why net pay changed</h3>
            @if (! $bridge)
                <p class="pos-step-note">No earlier closed month to compare with.</p>
            @else
                @php
                    $at = $bridge['from']['amount'];
                @endphp
                <ol class="pos-run-bridge" data-bridge>
                    <li data-kind="total"><span>{{ $bridge['from']['label'] }}</span><i aria-hidden="true"><b style="left: 0; width: {{ round($at / $scale * 100, 2) }}%"></b></i><strong>{{ $money($at) }}</strong></li>
                    @foreach ($bridge['steps'] as $s)
                        @php
                            $from = min($at, $at + $s['amount']);
                            $at += $s['amount'];
                        @endphp
                        <li data-kind="{{ $s['amount'] < 0 ? 'down' : 'up' }}">
                            <span>{{ $s['label'] }} <small>{{ $s['people'] }}</small></span>
                            <i aria-hidden="true"><b style="left: {{ round(max(0, $from) / $scale * 100, 2) }}%; width: {{ round(abs($s['amount']) / $scale * 100, 2) }}%"></b></i>
                            <strong>{{ $signed($s['amount']) }}</strong>
                        </li>
                    @endforeach
                    <li data-kind="total" data-now><span>{{ $this->monthLabel() }}</span><i aria-hidden="true"><b style="left: 0; width: {{ round(max(0, $bridge['to']) / $scale * 100, 2) }}%"></b></i><strong>{{ $money($bridge['to']) }}</strong></li>
                </ol>
            @endif
        </section>
        <section class="pos-step-group" aria-label="By department">
            <h3 class="pos-step-subhead">Cost by department</h3>
            <ol class="pos-run-depts" data-departments>
                @foreach (array_slice($story['departments'], 0, 7) as $d)
                    <li><span>{{ $d['label'] }} <small>{{ $d['people'] }}</small></span><i aria-hidden="true"><b style="width: {{ $d['share'] }}%"></b></i><strong>{{ $money($d['cost']) }}</strong></li>
                @endforeach
                @if (count($story['departments']) > 7)
                    @php($rest = collect($story['departments'])->slice(7))
                    <li><span>{{ $rest->count() }} more <small>{{ $rest->sum('people') }}</small></span><i aria-hidden="true"></i><strong>{{ $money($rest->sum('cost')) }}</strong></li>
                @endif
            </ol>
        </section>
    </div>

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
                            <td class="is-num">{{ rtrim(rtrim(number_format($p['paid_days'], 2), '0'), '.') }}@if ($p['lop_days'] > 0)<small>{{ rtrim(rtrim(number_format($p['lop_days'], 2), '0'), '.') }} LOP</small>@endif</td>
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
            <button type="button" class="pos-step-link" wire:click="morePeople">Show more ({{ number_format($people['total'] - count($people['rows'])) }})</button>
        @endif
    </section>

    <details class="pos-run-more">
        <summary>All totals<x-filament::icon icon="heroicon-m-chevron-down" class="pos-pay-chevron" /></summary>
        <dl class="pos-step-ledger">
            @foreach ([
                ['Gross earnings', $money($t['gross'])], ['Net payable', $money($t['net'])],
                ['Total deductions', $money($t['deductions'])], ['Loss of pay (days)', number_format($t['lop_days'], 1)],
                ['PF (employees)', $money($t['pf_employee'])], ['PF (employer, with admin)', $money($t['pf_employer'])],
                ['ESI (employee and employer)', $money($t['esi'])], ['Professional tax', $money($t['pt'])],
                ['TDS', $money($t['tds'])], ['Reimbursements paid', $money($t['reimbursements'])],
                ['Loan and advance recoveries', $money($t['recoveries'])], ['Joiners / leavers in the month', $r['joiners'].' / '.$r['leavers']],
            ] as [$label, $value])
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
    </details>

    @include('filament.pages.run-payroll.files')
</div>
