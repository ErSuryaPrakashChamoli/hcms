{{-- One employee's pay (PayBreakdown): the figures, earnings beside deductions, then employer contributions, then what needs a look. A line opens on its working. --}}
<div class="pos-pay">
    <dl class="pos-step-stats pos-pay-stats">
        @foreach ($pay['stats'] as $stat)
            <div class="pos-step-stat pos-step-tone {{ $stat['key'] ? 'is-key' : '' }}" data-tone="{{ $stat['tone'] }}"><dt>{{ $stat['label'] }}</dt><dd>{{ $stat['value'] }}</dd></div>
        @endforeach
    </dl>

    @if ($dayAdjustments !== [])
        <dl class="pos-step-ledger">
            @foreach ($dayAdjustments as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
        </dl>
    @endif

    <div class="pos-pay-sections">
        @foreach ($pay['sections'] as $key => $section)
            <section class="pos-pay-section" data-section="{{ $key }}" aria-label="{{ $section['label'] }}">
                <header class="pos-pay-head"><h3>{{ $section['label'] }}</h3><strong>{{ $section['total'] }}</strong></header>
                @forelse ($section['lines'] as $line)
                    @if ($line['details'] === [])
                        <div class="pos-pay-line">
                            <span class="pos-pay-name">{{ $line['name'] }}@if ($line['how'])<small>{{ $line['how'] }}</small>@endif</span>
                            <span class="pos-pay-amount">{{ $line['amount'] }}</span>
                        </div>
                    @else
                        <details class="pos-pay-line-open">
                            <summary class="pos-pay-line">
                                <span class="pos-pay-name">{{ $line['name'] }}@if ($line['how'])<small>{{ $line['how'] }}</small>@endif</span>
                                <span class="pos-pay-amount">{{ $line['amount'] }}</span>
                                <x-filament::icon icon="heroicon-m-chevron-down" class="pos-pay-chevron" />
                            </summary>
                            <dl class="pos-pay-working">
                                @foreach ($line['details'] as [$label, $value])<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach
                            </dl>
                        </details>
                    @endif
                @empty
                    <p class="pos-pay-none">None</p>
                @endforelse
            </section>
        @endforeach
    </div>

    @if ($pay['issues'] !== [])
        <x-pos.step-banner :tone="collect($pay['issues'])->contains('blocking', true) ? 'blocked' : 'warning'" :title="count($pay['issues']) === 1 ? $pay['issues'][0]['message'] : count($pay['issues']).' issues'">
            @if (count($pay['issues']) > 1)
                <ul class="pos-step-reasons">@foreach ($pay['issues'] as $issue)<li>{{ $issue['message'] }}</li>@endforeach</ul>
            @endif
        </x-pos.step-banner>
    @endif
</div>
