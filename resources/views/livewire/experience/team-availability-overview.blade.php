{{--
    The period at a glance: a ring of everyone's state, and a tile per state that opens those people below.
    $t: counts; shares are of all people (one day) or person-days (several days).
--}}
@php
    $total = max(1, $t['people']);
    $share = fn (int $n) => $n > 0 && $n / $total < 0.01 ? '<1%' : round($n / $total * 100).'%';
    $unit = $single ? '' : ' days';
    $arcs = array_filter(['present' => $t['present'], 'duty' => $t['duty'], 'missed' => $t['missed'], 'half_day' => $t['half_day'], 'leave' => $t['leave'], 'absent' => $t['absent']]);
    $gap = count($arcs) > 1 ? 0.8 : 0;
    $at = 0;
    // key => [label, icon, always shown, has a share]
    $tiles = $live
        ? ['present' => ['Present', 'check-circle', true, true], 'not_in' => ['Not in yet', 'clock', true, true], 'leave' => ['On leave', 'paper-airplane', true, true], 'late' => ['Late coming', 'arrow-right-end-on-rectangle', true, false],
            'duty' => ['On duty or WFH', 'briefcase', false, true], 'off' => ['Day off', 'sun', false, true]]
        : ['present' => ['Present'.$unit, 'check-circle', true, true], 'absent' => ['Absent'.$unit, 'x-circle', true, true], 'leave' => [$single ? 'On leave' : 'Leave days', 'paper-airplane', true, true], 'half_day' => [$single ? 'Half day' : 'Half days', 'sun', true, true],
            'late' => ['Late coming', 'arrow-right-end-on-rectangle', true, false], 'early' => ['Early going', 'arrow-left-start-on-rectangle', true, false],
            'duty' => ['On duty or WFH', 'briefcase', false, true], 'missed' => ['Missed punch', 'finger-print', false, true], 'off' => [$single ? 'Day off' : 'Days off', 'home', false, true], 'not_processed' => ['Not processed', 'arrow-path', false, true]];
    $tiles = array_filter($tiles, fn ($tile, $key) => $tile[2] || $t[$key] > 0, ARRAY_FILTER_USE_BOTH);
@endphp
<div class="pos-avail-now">
    <div class="pos-avail-ring">
        <svg viewBox="0 0 120 120" aria-hidden="true">
            <circle class="pos-avail-ring-track" cx="60" cy="60" r="52" />
            @foreach ($arcs as $key => $n)
                @php($length = $n / $total * 100)
                <circle data-arc="{{ $key }}" cx="60" cy="60" r="52" pathLength="100" stroke-dasharray="{{ round(max(0.6, $length - $gap), 2) }} 100" stroke-dashoffset="{{ round(-$at, 2) }}" />
                @php($at += $length)
            @endforeach
        </svg>
        <p class="pos-avail-ring-text">
            @if ($live)
                <span class="pos-avail-hero-value pos-num">{{ \App\Support\Money\IndianNumber::format($t['present']) }}</span><span class="pos-avail-hero-of">of {{ \App\Support\Money\IndianNumber::format($headcount) }} present today</span>
            @else
                <span class="pos-avail-hero-value pos-num">{{ $t['rate'] === null ? '–' : $t['rate'].'%' }}</span><span class="pos-avail-hero-of">attendance</span>
            @endif
        </p>
    </div>
    <div class="pos-avail-tiles" role="group" aria-label="{{ $label }}">
        @foreach ($tiles as $key => [$name, $icon, , $shared])
            @php($opens = ! $alone && $t[$key] > 0)
            <{{ $opens ? 'button type=button' : 'div' }} @class(['pos-avail-tile', 'is-zero' => $t[$key] === 0]) data-state="{{ $key }}" wire:key="tile-{{ $key }}"
                @if ($opens) wire:click="filterPeople('{{ $key }}')" aria-pressed="{{ $show === $key ? 'true' : 'false' }}"
                    x-on:click="$root.querySelector('[data-avail-people]')?.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })" @endif>
                <span class="pos-avail-tile-icon" aria-hidden="true"><x-filament::icon :icon="'heroicon-o-'.$icon" class="size-5" /></span>
                <span class="pos-avail-tile-label">{{ $name }}</span>
                <span class="pos-avail-tile-value pos-num">{{ \App\Support\Money\IndianNumber::format($t[$key]) }}</span>
                @if ($shared)<span class="pos-avail-tile-share pos-num">{{ $share($t[$key]) }}</span>@endif
            </{{ $opens ? 'button' : 'div' }}>
        @endforeach
    </div>
</div>
