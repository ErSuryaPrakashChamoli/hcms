{{-- A finished period in figures. $t: counts; $days: person-days over several days (else people on one day). --}}
@php($unit = $days ? ' days' : '')
<dl class="pos-avail-figures">
    @if ($headcount !== null)<div><dt>People</dt><dd class="pos-num">{{ number_format($headcount) }}</dd></div>@endif
    @if ($t['rate'] !== null)<div><dt>Attendance</dt><dd class="pos-num">{{ $t['rate'] }}%</dd></div>@endif
    <div><dt>Present{{ $unit }}</dt><dd class="pos-num">{{ number_format($t['present'] + $t['duty']) }}</dd></div>
    <div><dt>Half days</dt><dd class="pos-num">{{ number_format($t['half_day']) }}</dd></div>
    <div><dt>Absent{{ $unit }}</dt><dd class="pos-num">{{ number_format($t['absent']) }}</dd></div>
    <div><dt>Leave{{ $unit }}</dt><dd class="pos-num">{{ number_format($t['leave']) }}</dd></div>
    <div><dt>Late coming</dt><dd class="pos-num">{{ number_format($t['late']) }}</dd></div>
    <div><dt>Early going</dt><dd class="pos-num">{{ number_format($t['early']) }}</dd></div>
    @if ($t['missed'] > 0)<div><dt>Missed punch</dt><dd class="pos-num">{{ number_format($t['missed']) }}</dd></div>@endif
    @if ($t['not_processed'] > 0)<div><dt>Not processed</dt><dd class="pos-num">{{ number_format($t['not_processed']) }}</dd></div>@endif
</dl>
