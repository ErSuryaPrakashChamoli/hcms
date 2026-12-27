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
    <div class="pos-panel pos-home-card pos-avail" wire:loading.class="is-loading">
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
        </div>

        @if (count($options) > 1)
            <div class="pos-chips" role="group" aria-label="Companies">
                <button type="button" class="pos-chip" wire:click="allCompanies" aria-pressed="{{ $chosen === [] ? 'true' : 'false' }}">All companies</button>
                @foreach ($options as $id => $name)
                    <button type="button" class="pos-chip" wire:click="toggleCompany({{ $id }})" wire:key="co-{{ $id }}" aria-pressed="{{ in_array($id, $chosen, true) ? 'true' : 'false' }}">{{ $name }}</button>
                @endforeach
            </div>
        @endif

        {{-- The period in figures --}}
        <div class="pos-avail-block">
            <h3 class="pos-home-kicker">{{ $label }}</h3>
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
            @elseif ($live)
                <div class="pos-avail-now">
                    <p class="pos-avail-hero"><span class="pos-avail-hero-value pos-num">{{ number_format($focus['present']) }}</span><span class="pos-avail-hero-of">of {{ number_format($headcount) }} present today</span></p>
                    <dl class="pos-avail-figures">
                        <div><dt>{{ $current === 'team' ? 'Team members' : 'Employees' }}</dt><dd class="pos-num">{{ number_format($headcount) }}</dd></div>
                        <div><dt>Not in yet</dt><dd class="pos-num">{{ number_format($focus['not_in']) }}</dd></div>
                        <div><dt>On leave</dt><dd class="pos-num">{{ number_format($focus['leave']) }}</dd></div>
                        @if ($focus['duty'] > 0)<div><dt>On duty or WFH</dt><dd class="pos-num">{{ number_format($focus['duty']) }}</dd></div>@endif
                        @if ($focus['off'] > 0)<div><dt>Day off</dt><dd class="pos-num">{{ number_format($focus['off']) }}</dd></div>@endif
                        <div><dt>Late coming</dt><dd class="pos-num">{{ number_format($focus['late']) }}</dd></div>
                    </dl>
                </div>
            @else
                @include('livewire.experience.team-availability-totals', ['t' => $focus, 'days' => ! $single, 'headcount' => $alone ? null : $headcount])
            @endif
        </div>

        @if ($headcount > 0)
            <div @class(['pos-avail-pair', 'is-solo' => $month === null])>
                {{-- Day by day: a chart, or the same numbers as a table --}}
                <div class="pos-avail-block" x-data="{ table: false }">
                    <div class="pos-avail-head">
                        <h3 class="pos-home-kicker">{{ $single ? ($live ? 'Last 7 days' : '7 days to '.$rangeTo->format('j M')) : 'Day by day' }}</h3>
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
                            <div class="pos-avail-chart" data-many="{{ count($days) > 10 ? 'true' : 'false' }}" role="group" aria-label="People by attendance, day by day">
                                @foreach ($days as $date => $c)
                                    @php($day = \Illuminate\Support\Carbon::parse($date))
                                    @php($tip = $lines($c, $date === $today->toDateString()))
                                    <div class="pos-avail-col" tabindex="0" role="img" aria-label="{{ $day->format('D, j M') }}: {{ $tip->implode(', ') }}" wire:key="col-{{ $date }}">
                                        <span class="pos-avail-cap pos-num" aria-hidden="true">{{ $seg($c, 'present') ?: '' }}</span>
                                        {{-- fewer people that day: a shorter column --}}
                                        <span class="pos-avail-plot" aria-hidden="true"><span class="pos-avail-stack" style="height: {{ round($c['people'] / $peak * 100, 1) }}%">
                                            @foreach (array_reverse(array_keys($stack)) as $key)
                                                @if (($n = $seg($c, $key)) > 0)<span data-seg="{{ $key }}" style="flex-grow: {{ $n }}"></span>@endif
                                            @endforeach
                                        </span></span>
                                        <span class="pos-avail-tick" aria-hidden="true">@if (count($days) <= 10){{ $day->format('D') }}<br>@endif{{ $day->format('j') }}</span>
                                        <span class="pos-avail-tip" aria-hidden="true"><strong>{{ $day->format('D, j M') }}</strong>@foreach ($tip as $line)<span>{{ $line }}</span>@endforeach</span>
                                    </div>
                                @endforeach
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
                    <div class="pos-avail-block">
                        <h3 class="pos-home-kicker">{{ $rangeTo->format('F') }} to {{ $live ? 'date' : $rangeTo->format('j M') }}</h3>
                        @include('livewire.experience.team-availability-totals', ['t' => $month, 'days' => true, 'headcount' => null])
                    </div>
                @endif
            </div>
        @endif

        @if (! $alone && count($options) > 1 && count($byCompany) > 1)
            <div class="pos-avail-block">
                <h3 class="pos-home-kicker">By company</h3>
                <div class="pos-avail-scroll" tabindex="0" role="region" aria-label="By company">
                    <table class="pos-avail-table">
                        <thead><tr><th scope="col">Company</th><th scope="col" class="is-num">People</th><th scope="col" class="is-num">Present</th>@if ($live)<th scope="col" class="is-num">Not in yet</th>@else<th scope="col" class="is-num">Half day</th><th scope="col" class="is-num">Absent</th>@endif<th scope="col" class="is-num">Leave</th><th scope="col" class="is-num">Late</th>@unless ($live)<th scope="col" class="is-num">Early</th><th scope="col" class="is-num">Attendance</th>@endunless</tr></thead>
                        <tbody>
                            @foreach ($byCompany as $c)
                                <tr><th scope="row">{{ $c['name'] }}</th><td class="is-num">{{ number_format($c['headcount']) }}</td><td class="is-num">{{ number_format($c['present'] + ($live ? 0 : $c['duty'])) }}</td>@if ($live)<td class="is-num">{{ number_format($c['not_in']) }}</td>@else<td class="is-num">{{ number_format($c['half_day']) }}</td><td class="is-num">{{ number_format($c['absent']) }}</td>@endif<td class="is-num">{{ number_format($c['leave']) }}</td><td class="is-num">{{ number_format($c['late']) }}</td>@unless ($live)<td class="is-num">{{ number_format($c['early']) }}</td><td class="is-num">{{ $c['rate'] === null ? '–' : $c['rate'].'%' }}</td>@endunless</tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if (! $alone && $headcount > 0)
            <div class="pos-avail-block">
                <div class="pos-avail-head">
                    <h3 class="pos-home-kicker">People</h3>
                    @if ($headcount > 10)<input type="search" class="pos-avail-date" placeholder="Find a person" aria-label="Find a person" maxlength="80" wire:model.live.debounce.400ms="search">@endif
                </div>
                <div class="pos-chips" role="group" aria-label="Show">
                    @foreach (['present', 'duty', 'not_in', 'missed', 'half_day', 'absent', 'leave', 'late', 'early', 'off', 'not_processed'] as $key)
                        @if ($focus[$key] > 0 || $show === $key)
                            <button type="button" class="pos-chip" wire:key="show-{{ $key }}" wire:click="filterPeople('{{ $key }}')" aria-pressed="{{ $show === $key ? 'true' : 'false' }}">{{ ['late' => 'Late coming', 'early' => 'Early going'][$key] ?? $states[$key] }}@if ($single)&nbsp;<span class="pos-num">{{ number_format($focus[$key]) }}</span>@endif</button>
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
                        <button type="button" class="pos-btn pos-btn-ghost pos-btn-sm justify-self-start" wire:click="more">Show more ({{ number_format($matching - count($people)) }})</button>
                    @endif
                @endif
            </div>
        @endif
    </div>
</x-pos.section>
@endif
</div>
