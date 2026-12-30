{{--
    Owner, 2026-11-27: the Compare step of a salary change (SalaryChangeWizard::previewData). What the proposal comes to in
    a few figures (CTC, gross and net pay, each with its change), how a gross or net target was met, every line before →
    after, the read-only statutory estimate (owner, 2026-11-28: from the rule version in force, drafts marked; PT and LWF
    by the employee's state; ESI on wages under the Labour Codes; the gratuity provision), the salary checks and the
    payment mode. Nothing here is saved.
--}}
@php
    // Paise only when an amount has any (whole rupees by default since 2026-12-11).
    $money = fn ($value) => $value === null ? '—' : \App\Support\Money\IndianNumber::format((float) $value, abs((float) $value - round((float) $value)) >= 0.005 ? 2 : 0);
    $signed = fn (?float $p) => $p === null ? null : ($p > 0 ? '+' : '').\App\Support\Money\IndianNumber::format($p, 2).'%';
@endphp
<div class="pos-sal-preview" data-proposal-preview>
    @if ($failure)
        <x-pos.step-banner tone="blocked" :title="$failure" sub="Change it on Salary details." data-preview-failure />
    @else
        @php
            $c = $compare;
            $h = $c['headline'];
            $cur = $c['currency'];
        @endphp
        <dl class="pos-step-stats" data-preview-figures>
            <div class="pos-step-stat is-key"><dt>Annual CTC</dt><dd>{{ $cur }} {{ $money($h['ctc_annual']) }}</dd>
                @if ($h['ctc'] !== null)<span class="pos-step-delta" data-delta="ctc">{{ $signed($h['ctc']) }} on {{ $cur }} {{ $money($current?->ctcAnnual) }}</span>@endif</div>
            <div class="pos-step-stat"><dt>Gross pay a month</dt><dd>{{ $money($h['gross_monthly']) }}</dd>
                @if ($h['gross'] !== null)<span class="pos-step-delta" data-delta="gross">{{ $signed($h['gross']) }}</span>@endif</div>
            <div class="pos-step-stat"><dt>{{ \App\Domain\Payroll\Support\RegularTakeHome::LABEL }}{{ $c['complete'] ? '' : '*' }}</dt><dd>{{ $money($h['net_monthly']) }}</dd>
                @if ($h['net'] !== null)<span class="pos-step-delta" data-delta="net">{{ $signed($h['net']) }}</span>@endif</div>
            <div class="pos-step-stat"><dt>Effective from</dt><dd>{{ \Illuminate\Support\Carbon::parse($proposal['effective_from'])->format('j M Y') }}</dd>
                <span class="pos-step-delta">{{ config('humiq.compensation.change_types.'.$proposal['change_type'], $proposal['change_type']) }}</span></div>
        </dl>

        @if ($solved)
            <p class="pos-sal-solved" data-solved="{{ $solved['basis'] }}">
                <x-filament::icon icon="heroicon-m-calculator" class="size-4" />
                <span>Given on <strong>{{ mb_strtolower($solved['label']) }}</strong>:
                    @if ($solved['current'] !== null){{ $money($solved['current']) }} in force → @endif
                    target <strong>{{ $solved['currency'] }} {{ $money($solved['target']) }}</strong>{{ ['ctc' => ' a year', 'gross' => ' a month'][$solved['basis']] ?? '' }}.
                    The formulas give {{ $money($solved['achieved']) }}, annual CTC {{ $solved['currency'] }} {{ $money($h['ctc_annual']) }}.</span>
            </p>
        @endif

        @if ($arr = ($arrears ?? null))
            {{-- Owner, 2026-11-27: a date in a month whose payroll is already finalised. --}}
            @if ($arr['enabled'])
                <x-pos.step-banner tone="pending" icon="heroicon-o-banknotes" data-arrears-preview
                    :title="'Arrears for '.($arr['count'] === 1 ? $arr['first'] : $arr['first'].' to '.$arr['last']).': asked before they are paid in '.$arr['payout'].' payroll'"
                    :sub="'Payslips finalised through '.$arr['through_label'].' stay as issued.'">
                    @if (abs($arr['monthly']) >= 0.5)
                        <p class="pos-sal-arrears-estimate">About <strong>{{ \App\Filament\Support\Compensation\SalaryFormat::signed($arr['estimate'], $arr['currency']) }}</strong>
                            in gross pay: {{ \App\Filament\Support\Compensation\SalaryFormat::signed($arr['monthly'], $arr['currency']) }} a month × {{ $arr['count'] === 1 ? 'the month' : $arr['count'].' months' }}, before loss of pay.</p>
                    @endif
                </x-pos.step-banner>
            @else
                <x-pos.step-banner tone="warning" data-arrears-preview
                    :title="'Payroll is finalised through '.$arr['through_label'].', so this date will be refused'"
                    sub="Use a later date, or switch on arrears in Setup → Payroll." />
            @endif
        @endif

        @include('filament.compensation.salary-compare', ['compare' => $c, 'caption' => 'The salary before and after this change'])

        @php
            $est = $result['estimate'];
        @endphp
        <div class="pos-sal-cols">
            <section class="pos-sal-card" aria-labelledby="pp-statutory">
                <h4 id="pp-statutory" class="pos-sal-card-title">Statutory deductions (estimate for {{ $est['month'] }})</h4>
                <p class="pos-caption">Income tax (TDS) is not estimated{{ ($est['provisional'] ?? false) ? ' · some rules are not verified yet' : '' }}.</p>
                @if ($est['note'])<p class="pos-caption">{{ $est['note'] }}</p>@endif
                <ul class="pos-sal-checks" data-estimate>
                    @foreach ($est['schemes'] as $code => $scheme)
                        <li data-scheme="{{ $code }}" data-scheme-state="{{ $scheme['state'] }}" data-tone="{{ in_array($scheme['state'], ['no_rule', 'no_state'], true) ? 'warning' : ($scheme['state'] === 'estimated' ? 'ok' : 'muted') }}">
                            <span class="pos-sal-check-label">{{ $scheme['label'] }}</span><span>{{ $scheme['text'] }}</span>
                        </li>
                    @endforeach
                    @if ($est['gratuity'] ?? null)
                        <li data-scheme="GRATUITY" data-tone="ok">
                            <span class="pos-sal-check-label">Gratuity provision</span>
                            <span>{{ $money($est['gratuity']['amount']) }} a month: 15/26 of a month's wages ({{ $money($est['gratuity']['wages']) }}) a year, {{ $est['gratuity']['in_ctc'] ? 'part of the CTC' : 'over and above the CTC' }}.</span>
                        </li>
                    @endif
                </ul>
            </section>
            <section class="pos-sal-card" aria-labelledby="pp-checks">
                <h4 id="pp-checks" class="pos-sal-card-title">Salary checks</h4>
                <p class="pos-caption">Advisory only.</p>
                <ul class="pos-sal-checks" data-checks>
                    @foreach ($result['checks'] as $check)
                        <li data-check="{{ $check['check'] }}" data-check-state="{{ $check['state'] }}" data-tone="{{ $check['state'] === 'attention' ? 'warning' : ($check['state'] === 'ok' ? 'ok' : 'muted') }}"><span>{{ $check['text'] }}</span></li>
                    @endforeach
                </ul>
                <p class="pos-caption" data-pay-mode>Salary payment mode: {{ $result['pay_mode']['label'] }}
                    @if ($payModesUrl)· <a href="{{ $payModesUrl }}" class="pos-link" target="_blank">Payment modes</a>@endif</p>
            </section>
        </div>

        <details class="pos-sal-details">
            <summary>How each component is worked out</summary>
            @include('filament.payroll.structure-preview', ['result' => $result['preview'], 'failure' => null])
        </details>
    @endif
</div>
