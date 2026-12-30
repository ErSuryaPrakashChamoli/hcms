{{-- Why net pay moved, and cost by department. Needs $story (PayrollRunStory::of) and $label (the month). --}}
@php
    $money = fn ($v) => \App\Support\Money\IndianNumber::format((float) $v, 2);
    $signed = fn ($v) => ($v > 0 ? '+' : ($v < 0 ? '−' : '')).\App\Support\Money\IndianNumber::format(abs((float) $v), 2);
    $bridge = $story['bridge'];
    $scale = $bridge ? max(1, $bridge['from']['amount'], $bridge['to'], $bridge['from']['amount'] + collect($bridge['steps'])->where('amount', '>', 0)->sum('amount')) : 1;
@endphp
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
                <li data-kind="total" data-now><span>{{ $label }}</span><i aria-hidden="true"><b style="left: 0; width: {{ round(max(0, $bridge['to']) / $scale * 100, 2) }}%"></b></i><strong>{{ $money($bridge['to']) }}</strong></li>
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
