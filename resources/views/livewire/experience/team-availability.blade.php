<div>
@if ($views !== [])
@php
    $states = \App\Domain\Experience\Services\AvailabilityAnalysis::STATES;
    $hours = fn (int $m) => intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
    $tones = ['present' => 'success', 'duty' => 'success', 'missed' => 'warning', 'half_day' => 'warning', 'leave' => 'info', 'absent' => 'danger', 'not_in' => 'warning', 'off' => 'neutral', 'not_processed' => 'neutral'];
    // The chart's segments from the baseline up; the greys (not in yet, day off, not processed) are context at the top.
    $stack = ['present' => ['present', 'duty'], 'missed' => ['missed'], 'half_day' => ['half_day'], 'leave' => ['leave'], 'absent' => ['absent'], 'rest' => ['not_in', 'off', 'not_processed']];
    $names = ['present' => 'Present', 'missed' => 'Missed punch', 'half_day' => 'Half day', 'leave' => 'On leave', 'absent' => 'Absent', 'rest' => ''];
    $seg = fn (array $c, string $key) => array_sum(array_map(fn ($s) => $c[$s], $stack[$key]));
    $peak = max(1, ...array_values(array_map(fn ($c) => $c['people'], $days)));
    // The chart's scale: a round even number at or above the largest day, so its middle line is a whole number too.
    $step = max(2, (int) (10 ** floor(log10($peak)) / 5));
    $top = (int) (ceil($peak / $step) * $step);
    $sum = fn (string $state) => array_sum(array_column($days, $state));
    if ($sum('duty') > 0) {
        $names['present'] = 'Present or on duty';
    }
    // Finished days on which not one person came in: more likely punches that never arrived than an empty office.
    $nobodyIn = $current === 'organisation' && $sum('absent') > 0 && $sum('present') + $sum('duty') + $sum('missed') + $sum('half_day') === 0;
    $used = array_filter(array_keys($stack), fn ($key) => array_sum(array_map(fn ($c) => $seg($c, $key), $days)) > 0);
    $single = $mode === 'day';
    // The grey part says what it is on these dates (days off, not in yet, not processed).
    $greys = array_filter($stack['rest'], fn ($state) => array_sum(array_column($days, $state)) > 0);
    $names['rest'] = ucfirst(mb_strtolower(implode(', ', array_map(fn ($state) => $states[$state], $greys))));
    $lines = fn (array $c, bool $isToday) => collect([
        ...array_map(fn ($key) => [$names[$key], $seg($c, $key)], ['present', 'missed', 'half_day', 'leave', 'absent']),
        ...array_map(fn ($state) => [$states[$state], $c[$state]], $stack['rest']),
    ])->filter(fn ($line) => $line[1] > 0)->push(['Late coming', $c['late']])->when(! $isToday, fn ($all) => $all->push(['Early going', $c['early']]))->map(fn ($line) => $line[0].' '.$line[1]);
@endphp
<x-pos.section title="Attendance">
    <div class="pos-panel pos-home-card pos-avail" wire:loading.class="is-loading" x-data>
        {{-- One row of controls above everything they change --}}
        <div class="pos-avail-bar">
            @if (count($views) > 1)
                <div class="pos-segmented" role="group" aria-label="Whose attendance">
                    @foreach ($views as $key => $name)
                        <button type="button" wire:click="setView('{{ $key }}')" aria-pressed="{{ $current === $key ? 'true' : 'false' }}">{{ $name }}</button>
                    @endforeach
                </div>
            @endif
            <div class="pos-segmented" role="group" aria-label="Period">
                @foreach (\App\Livewire\Experience\TeamAvailability::PERIODS as $key => $name)
                    <button type="button" wire:click="setPeriod('{{ $key }}')" aria-pressed="{{ $mode === $key ? 'true' : 'false' }}">{{ $name }}</button>
                @endforeach
            </div>
            <div class="pos-avail-dates">
                <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" wire:click="step(-1)" aria-label="Earlier" @disabled($rangeFrom->lte($earliest))><x-filament::icon icon="heroicon-m-chevron-left" class="size-4" /></button>
                @if ($mode === 'dates')
                    <input type="date" class="pos-avail-date" aria-label="From" value="{{ $rangeFrom->toDateString() }}" min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" wire:change="$set('from', $event.target.value)" wire:key="from-{{ $rangeFrom->toDateString() }}">
                    <span aria-hidden="true">–</span>
                    <input type="date" class="pos-avail-date" aria-label="To" value="{{ $rangeTo->toDateString() }}" min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" wire:change="$set('to', $event.target.value)" wire:key="to-{{ $rangeTo->toDateString() }}">
                @else
                    <input type="date" class="pos-avail-date" aria-label="Date" value="{{ $rangeTo->toDateString() }}" min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" wire:change="$set('date', $event.target.value)" wire:key="date-{{ $mode }}-{{ $rangeTo->toDateString() }}">
                @endif
                <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" wire:click="step(1)" aria-label="Later" @disabled($isLatest)><x-filament::icon icon="heroicon-m-chevron-right" class="size-4" /></button>
                @unless ($isLatest)<button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" wire:click="toToday">Today</button>@endunless
            </div>
            @if (count($options) > 1)
                <div class="pos-chips pos-avail-companies" role="group" aria-label="Companies">
                    <button type="button" class="pos-chip" wire:click="allCompanies" aria-pressed="{{ $chosen === [] ? 'true' : 'false' }}">All companies</button>
                    @foreach ($options as $id => $name)
                        <button type="button" class="pos-chip" wire:click="toggleCompany({{ $id }})" wire:key="co-{{ $id }}" aria-pressed="{{ in_array($id, $chosen, true) ? 'true' : 'false' }}">{{ $name }}</button>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- The period in figures --}}
        <div class="pos-avail-block">
            <div class="pos-avail-head">
                <h3 class="pos-avail-title">{{ $label }}</h3>
                @if (! $alone && $headcount > 0)<span class="pos-meta"><span class="pos-num">{{ \App\Support\Money\IndianNumber::format($headcount) }}</span> {{ $current === 'team' ? 'in your team' : ($headcount === 1 ? 'employee' : 'employees') }}</span>@endif
            </div>
            @if ($headcount === 0)
                <x-pos.state variant="empty" size="inline" title="Nobody to show for these dates." />
            @elseif ($alone && $single)
                @php($d = $mine['day'])
                <dl class="pos-avail-figures">
                    <div><dt>Status</dt><dd><x-pos.status :tone="$tones[$d['state']]" :label="$states[$d['state']]" /></dd></div>
                    <div><dt>First punch</dt><dd class="pos-num">{{ $d['in']?->format('H:i') ?? '–' }}</dd></div>
                    <div><dt>Last punch</dt><dd class="pos-num">{{ $d['out']?->format('H:i') ?? '–' }}</dd></div>
                    @unless ($live)<div><dt>Worked</dt><dd class="pos-num">{{ $d['worked'] > 0 ? $hours($d['worked']) : '–' }}</dd></div>@endunless
                    <div><dt>Late by</dt><dd class="pos-num">{{ $d['late'] > 0 ? $hours($d['late']) : '–' }}</dd></div>
                    @unless ($live)<div><dt>Left early by</dt><dd class="pos-num">{{ $d['early'] > 0 ? $hours($d['early']) : '–' }}</dd></div>@endunless
                </dl>
            @else
                @include('livewire.experience.team-availability-overview', ['t' => $focus])
            @endif
        </div>

        @if ($nobodyIn)
            <p class="pos-avail-alert" role="status">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-5" />
                <span>Nobody was marked present on these days. Check that punches are arriving.</span>
                @if (\App\Filament\Pages\EasyTimeRecords::canAccess())<a href="{{ \App\Filament\Pages\EasyTimeRecords::getUrl() }}" wire:navigate class="pos-link">Punch records</a>@endif
            </p>
        @endif

        @if ($headcount > 0)
            <div @class(['pos-avail-pair', 'is-solo' => $month === null])>
                {{-- Day by day: a chart, or the same numbers as a table --}}
                <div class="pos-avail-block" x-data="{ table: false }">
                    <div class="pos-avail-head">
                        <h3 class="pos-avail-title">{{ $single ? ($live ? 'Last 7 days' : '7 days to '.$rangeTo->format('j M')) : 'Day by day' }}</h3>
                        <button type="button" class="pos-link" x-on:click="table = ! table" x-text="table ? 'Chart' : 'Table'" aria-label="Switch between chart and table">Table</button>
                    </div>
                    @if ($alone)
                        <ul class="pos-avail-strip" x-show="! table">
                            @foreach ($days as $date => $c)
                                @php($state = collect(array_keys($states))->first(fn ($s) => $c[$s] > 0))
                                @php($day = \Illuminate\Support\Carbon::parse($date))
                                <li data-state="{{ $state ?? 'none' }}" title="{{ $day->format('D, j M') }}: {{ $states[$state] ?? 'Not employed' }}">
                                    <span class="pos-avail-strip-day">{{ $day->format('D') }}</span><span class="pos-avail-strip-date pos-num">{{ $day->format('j') }}</span>
                                    <span class="pos-avail-strip-state">{{ $states[$state] ?? '–' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <div x-show="! table">
                            <div class="pos-avail-graph">
                            <div class="pos-avail-axis pos-num" aria-hidden="true"><span>{{ \App\Support\Money\IndianNumber::format($top) }}</span><span>{{ \App\Support\Money\IndianNumber::format($top / 2) }}</span><span>0</span></div>
                            <div class="pos-avail-chart" data-many="{{ count($days) > 10 ? 'true' : 'false' }}" role="group" aria-label="People by attendance, day by day">
                                @foreach ($days as $date => $c)
                                    @php($day = \Illuminate\Support\Carbon::parse($date))
                                    @php($tip = $lines($c, $date === $today->toDateString()))
                                    <div @class(['pos-avail-col', 'is-today' => $date === $today->toDateString()]) tabindex="0" role="img" aria-label="{{ $day->format('D, j M') }}: {{ $tip->implode(', ') }}" wire:key="col-{{ $date }}">
                                        {{-- fewer people that day: a shorter column --}}
                                        <span class="pos-avail-plot" aria-hidden="true"><span class="pos-avail-cap pos-num" style="bottom: {{ round($c['people'] / $top * 100, 1) }}%">{{ $seg($c, 'present') ?: '' }}</span><span class="pos-avail-stack" style="height: {{ round($c['people'] / $top * 100, 1) }}%">
                                            @foreach (array_reverse(array_keys($stack)) as $key)
                                                @if (($n = $seg($c, $key)) > 0)<span data-seg="{{ $key }}" style="flex-grow: {{ $n }}"></span>@endif
                                            @endforeach
                                        </span></span>
                                        <span class="pos-avail-tick" aria-hidden="true">@if (count($days) <= 10){{ $day->format('D') }}<br>@endif{{ $day->format('j') }}</span>
                                        <span class="pos-avail-tip" aria-hidden="true"><strong>{{ $day->format('D, j M') }}</strong>@foreach ($tip as $line)<span>{{ $line }}</span>@endforeach</span>
                                    </div>
                                @endforeach
                            </div>
                            </div>
                            <ul class="pos-avail-legend" aria-label="Key">
                                @foreach ($used as $key)<li><span class="pos-avail-key" data-seg="{{ $key }}" aria-hidden="true"></span>{{ $names[$key] }}</li>@endforeach
                            </ul>
                        </div>
                    @endif
                    <div class="pos-avail-scroll" x-show="table" x-cloak tabindex="0" role="region" aria-label="Day by day, table">
                        <table class="pos-avail-table">
                            @if ($alone)
                                <thead><tr><th scope="col">Date</th><th scope="col">Status</th><th scope="col" class="is-num">In</th><th scope="col" class="is-num">Out</th><th scope="col" class="is-num">Worked</th><th scope="col" class="is-num">Late</th><th scope="col" class="is-num">Early</th></tr></thead>
                                <tbody>
                                    @foreach ($log as $d)
                                        <tr><th scope="row">{{ \Illuminate\Support\Carbon::parse($d['date'])->format('D, j M') }}</th><td>{{ $states[$d['state']] }}</td><td class="is-num">{{ $d['in']?->format('H:i') ?? '–' }}</td><td class="is-num">{{ $d['out']?->format('H:i') ?? '–' }}</td>
                                            <td class="is-num">{{ $d['worked'] > 0 ? $hours($d['worked']) : '–' }}</td><td class="is-num">{{ $d['late'] > 0 ? $hours($d['late']) : '–' }}</td><td class="is-num">{{ $d['early'] > 0 ? $hours($d['early']) : '–' }}</td></tr>
                                    @endforeach
                                </tbody>
                            @else
                                <thead><tr><th scope="col">Date</th><th scope="col" class="is-num">Present</th><th scope="col" class="is-num">Half day</th><th scope="col" class="is-num">Absent</th><th scope="col" class="is-num">Leave</th><th scope="col" class="is-num">Late</th><th scope="col" class="is-num">Early</th><th scope="col" class="is-num">Missed punch</th><th scope="col" class="is-num">Day off</th><th scope="col" class="is-num">Not processed</th></tr></thead>
                                <tbody>
                                    @foreach (array_reverse($days, true) as $date => $c)
                                        <tr><th scope="row">{{ \Illuminate\Support\Carbon::parse($date)->format('D, j M') }}</th><td class="is-num">{{ $seg($c, 'present') }}</td><td class="is-num">{{ $c['half_day'] }}</td><td class="is-num">{{ $c['absent'] }}</td><td class="is-num">{{ $c['leave'] }}</td>
                                            <td class="is-num">{{ $c['late'] }}</td><td class="is-num">{{ $c['early'] }}</td><td class="is-num">{{ $c['missed'] }}</td><td class="is-num">{{ $c['off'] }}</td><td class="is-num">{{ $c['not_processed'] }}</td></tr>
                                    @endforeach
                                </tbody>
                            @endif
                        </table>
                    </div>
                    @if ($single && $week)
                        <p class="pos-meta">@if ($week['rate'] !== null)Attendance {{ $week['rate'] }}% · @endif{{ $week['absent'] }} absent · {{ $week['late'] }} late coming · {{ $week['early'] }} early going</p>
                    @endif
                </div>

                @if ($month)
                    <div class="pos-avail-block pos-avail-month">
                        <h3 class="pos-avail-title">{{ $rangeTo->format('F') }} to {{ $live ? 'date' : $rangeTo->format('j M') }}</h3>
                        @include('livewire.experience.team-availability-month', ['t' => $month])
                    </div>
                @endif
            </div>
        @endif

        @php($compare = ! $alone && count($options) > 1 && count($byCompany) > 1)
        <div @class(['pos-avail-pair is-lists' => $compare])>
        @if ($compare)
            <div class="pos-avail-block">
                <h3 class="pos-avail-title">By company</h3>
                <ul class="pos-avail-cos">
                    @foreach ($byCompany as $c)
                        @php($facts = array_filter($live ? ['not in yet' => $c['not_in'], 'on duty' => $c['duty'], 'on leave' => $c['leave'], 'day off' => $c['off'], 'late' => $c['late']] : ['absent' => $c['absent'], 'half day' => $c['half_day'], 'on leave' => $c['leave'], 'late' => $c['late'], 'left early' => $c['early'], 'not in yet' => $c['not_in'], 'not processed' => $c['not_processed']]))
                        <li>
                            <span class="pos-avail-co-name">{{ $c['name'] }}</span>
                            <span class="pos-avail-co-value pos-num">@if ($live){{ \App\Support\Money\IndianNumber::format($c['present']) }}<small> of {{ \App\Support\Money\IndianNumber::format($c['headcount']) }} present</small>@else{{ $c['rate'] === null ? '–' : $c['rate'].'%' }}<small> attendance</small>@endif</span>
                            <span class="pos-avail-meter" aria-hidden="true">@foreach (array_keys($stack) as $key)@if (($n = $seg($c, $key)) > 0)<span data-seg="{{ $key }}" style="flex-grow: {{ $n }}"></span>@endif @endforeach</span>
                            <span class="pos-avail-co-facts">{{ collect($facts)->map(fn ($n, $name) => \App\Support\Money\IndianNumber::format($n).' '.$name)->implode(' · ') }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (! $alone && $headcount > 0)
            <div class="pos-avail-block" data-avail-people>
                <div class="pos-avail-head">
                    <h3 class="pos-avail-title">People</h3>
                    @if ($headcount > 10)<input type="search" class="pos-avail-date" placeholder="Find a person" aria-label="Find a person" maxlength="80" wire:model.live.debounce.400ms="search">@endif
                </div>
                <div class="pos-chips" role="group" aria-label="Show">
                    @foreach (['present', 'duty', 'not_in', 'missed', 'half_day', 'absent', 'leave', 'late', 'early', 'off', 'not_processed'] as $key)
                        @if ($focus[$key] > 0 || $show === $key)
                            <button type="button" class="pos-chip" wire:key="show-{{ $key }}" wire:click="filterPeople('{{ $key }}')" aria-pressed="{{ $show === $key ? 'true' : 'false' }}">{{ ['late' => 'Late coming', 'early' => 'Early going'][$key] ?? $states[$key] }}@if ($single)&nbsp;<span class="pos-num">{{ \App\Support\Money\IndianNumber::format($focus[$key]) }}</span>@endif</button>
                        @endif
                    @endforeach
                </div>
                @if ($people === [])
                    <x-pos.state variant="filtered" size="inline" title="Nobody matches." />
                @else
                    <div class="pos-avail-scroll" tabindex="0" role="region" aria-label="People">
                        <table class="pos-avail-table">
                            <thead><tr><th scope="col">Name</th>
                                @if ($single)<th scope="col">Status</th><th scope="col" class="is-num">First punch</th><th scope="col" class="is-num">Last punch</th><th scope="col" class="is-num">Late by</th>@unless ($live)<th scope="col" class="is-num">Early by</th>@endunless
                                @else<th scope="col" class="is-num">Present</th><th scope="col" class="is-num">Half day</th><th scope="col" class="is-num">Absent</th><th scope="col" class="is-num">Leave</th><th scope="col" class="is-num">Late</th><th scope="col" class="is-num">Early</th><th scope="col" class="is-num">Attendance</th>@endif
                                @if ($calendar)<th scope="col"><span class="sr-only">Calendar</span></th>@endif
                            </tr></thead>
                            <tbody>
                                @foreach ($people as $p)
                                    <tr wire:key="person-{{ $p['id'] }}">
                                        <th scope="row"><x-pos.person :id="$p['id']" :name="$p['name']" /></th>
                                        @if ($single)
                                            <td><x-pos.status :tone="$tones[$p['day']['state']]" :label="$states[$p['day']['state']]" /></td>
                                            <td class="is-num">{{ $p['day']['in']?->format('H:i') ?? '–' }}</td><td class="is-num">{{ $p['day']['out']?->format('H:i') ?? '–' }}</td>
                                            <td class="is-num">{{ $p['day']['late'] > 0 ? $hours($p['day']['late']) : '–' }}</td>
                                            @unless ($live)<td class="is-num">{{ $p['day']['early'] > 0 ? $hours($p['day']['early']) : '–' }}</td>@endunless
                                        @else
                                            @php($c = $p['counts'])
                                            <td class="is-num">{{ $c['present'] + $c['duty'] }}</td><td class="is-num">{{ $c['half_day'] }}</td><td class="is-num">{{ $c['absent'] }}</td><td class="is-num">{{ $c['leave'] }}</td><td class="is-num">{{ $c['late'] }}</td><td class="is-num">{{ $c['early'] }}</td><td class="is-num">{{ $p['rate'] === null ? '–' : $p['rate'].'%' }}</td>
                                        @endif
                                        @if ($calendar)<td class="is-num"><a class="pos-link" href="{{ \App\Filament\Pages\AttendanceCalendar::getUrl(['employee' => $p['id'], 'month' => $rangeTo->format('Y-m')]) }}" wire:navigate aria-label="Attendance calendar of {{ $p['name'] }}"><x-filament::icon icon="heroicon-o-calendar-days" class="size-4" /></a></td>@endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($matching > count($people))
                        <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm justify-self-start" wire:click="more">Show more ({{ \App\Support\Money\IndianNumber::format($matching - count($people)) }})</button>
                    @endif
                @endif
            </div>
        @endif
        </div>
    </div>
</x-pos.section>
@endif
</div>
