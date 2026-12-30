{{-- Net pay month by month: $months (label, net, current). --}}
@php($most = max(1, (float) collect($months)->max('net')))
<section class="pos-step-group" aria-label="{{ $title }}">
    <h3 class="pos-step-subhead">{{ $title }}</h3>
    <ol class="pos-run-trend">
        @foreach ($months as $m)
            <li @if ($m['current']) data-current @endif>
                <span class="pos-run-trend-value">{{ \App\Support\Money\IndianNumber::format($m['net']) }}</span>
                <span class="pos-run-trend-bar" style="--h: {{ round(max(0, $m['net']) / $most * 100, 1) }}; --i: {{ $loop->index }}" title="{{ $m['label'] }}: {{ \App\Support\Money\IndianNumber::format($m['net'], 2) }}"></span>
                <span class="pos-run-trend-label">{{ $m['label'] }}</span>
            </li>
        @endforeach
    </ol>
</section>
