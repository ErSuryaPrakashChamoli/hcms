{{-- The month so far: its attendance, how the person-days split, and late coming and early going. $t: counts. --}}
@php
    $total = max(1, $t['people']);
    $rows = array_filter([
        ['present', 'Present', $t['present'] + $t['duty'], true], ['half_day', 'Half day', $t['half_day'], false], ['absent', 'Absent', $t['absent'], true], ['leave', 'On leave', $t['leave'], true],
        ['missed', 'Missed punch', $t['missed'], false], ['rest', 'Not in yet', $t['not_in'], false], ['rest', 'Day off', $t['off'], false], ['rest', 'Not processed', $t['not_processed'], false],
    ], fn (array $row) => $row[3] || $row[2] > 0);
@endphp
<p class="pos-avail-rate"><span class="pos-avail-hero-value pos-num">{{ $t['rate'] === null ? '–' : $t['rate'].'%' }}</span><span class="pos-avail-hero-of">attendance</span></p>
<span class="pos-avail-meter" aria-hidden="true">@foreach (array_keys($stack) as $key)@if (($n = $seg($t, $key)) > 0)<span data-seg="{{ $key }}" style="flex-grow: {{ $n }}"></span>@endif @endforeach</span>
<dl class="pos-avail-split">
    @foreach ($rows as [$key, $name, $n])
        <div><dt><span class="pos-avail-key" data-seg="{{ $key }}" aria-hidden="true"></span>{{ $name }}</dt><dd class="pos-num">{{ \App\Support\Money\IndianNumber::format($n) }}<small>{{ $n > 0 && $n / $total < 0.01 ? '<1' : round($n / $total * 100) }}%</small></dd></div>
    @endforeach
</dl>
<dl class="pos-avail-timing">
    <div><dt>Late coming</dt><dd class="pos-num">{{ \App\Support\Money\IndianNumber::format($t['late']) }}</dd></div>
    <div><dt>Early going</dt><dd class="pos-num">{{ \App\Support\Money\IndianNumber::format($t['early']) }}</dd></div>
</dl>
