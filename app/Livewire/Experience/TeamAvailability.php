<?php

namespace App\Livewire\Experience;

use App\Domain\Experience\Services\AvailabilityAnalysis;
use App\Filament\Pages\AttendanceCalendar;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Component;
use Throwable;

/**
 * Owner, 2026-12-27: the Attendance card on Home (AvailabilityAnalysis): who is in today, the last 7 days and the month
 * to date, or a day, week, month or chosen dates, for one, several or all companies. It loads after the page, so Home
 * opens at once. Everything the browser sends (view, companies, dates) is checked again on every request.
 */
class TeamAvailability extends Component
{
    public const PERIODS = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'dates' => 'Dates'];

    /** People listed at first, and added by "Show more". */
    private const PAGE = 10;

    /** The people list on one day: the states that need a look come first. */
    private const ATTENTION = ['absent', 'not_in', 'missed', 'half_day', 'leave', 'duty', 'present', 'off', 'not_processed'];

    /** The view Home would open on (its lens); used until the person picks one, and only when they have it. */
    #[Locked]
    public string $prefer = AvailabilityAnalysis::ME;

    public string $view = '';

    /** Companies chosen; empty = all of them. Kept while the person is signed in. */
    #[Session(key: 'pos-availability-companies')]
    public array $companies = [];

    public string $period = 'day';

    public ?string $date = null;

    public ?string $from = null;

    public ?string $to = null;

    /** The people list: one state, 'late' or 'early'; '' = everyone. */
    public string $show = '';

    public string $search = '';

    public int $limit = self::PAGE;

    /** Loaded once Home is on screen. */
    public static function getDefaultProperties(): array
    {
        return ['lazy' => true];
    }

    public function placeholder(): View
    {
        return view('livewire.experience.team-availability-placeholder');
    }

    public function mount(string $prefer = AvailabilityAnalysis::ME): void
    {
        $this->prefer = $prefer;
    }

    public function setView(string $view): void
    {
        $this->view = $view;
        $this->resetList();
    }

    public function setPeriod(string $period): void
    {
        $this->period = $period;
        $this->resetList();
    }

    public function toggleCompany(int $company): void
    {
        $chosen = $this->chosen();
        $this->companies = in_array($company, $chosen, true) ? array_values(array_diff($chosen, [$company])) : [...$chosen, $company];
        $this->limit = self::PAGE;
    }

    public function allCompanies(): void
    {
        $this->companies = [];
        $this->limit = self::PAGE;
    }

    /** One day, week, month or range back (-1) or on (1). */
    public function step(int $by): void
    {
        $by = $by < 0 ? -1 : 1;
        $today = app(AvailabilityAnalysis::class)->today();
        [$from, $to] = $this->range($today);
        if ($this->period === 'dates') {
            $length = (int) $from->diffInDays($to) + 1;
            $this->from = $from->copy()->addDays($by * $length)->toDateString();
            $this->to = $to->copy()->addDays($by * $length)->toDateString();
        } else {
            $this->date = (match ($this->period) {
                'week' => $from->copy()->addWeeks($by),
                'month' => $from->copy()->startOfMonth()->addMonthsNoOverflow($by),
                default => $from->copy()->addDays($by),
            })->toDateString();
        }
        $this->limit = self::PAGE;
    }

    public function toToday(): void
    {
        $this->reset('date', 'from', 'to');
        $this->limit = self::PAGE;
    }

    public function filterPeople(string $show): void
    {
        $this->show = $this->show === $show ? '' : $show;
        $this->limit = self::PAGE;
    }

    public function updatedSearch(): void
    {
        $this->limit = self::PAGE;
    }

    public function more(): void
    {
        $this->limit = min(5000, max(self::PAGE, $this->limit) + 25);
    }

    public function render(): View
    {
        $user = auth()->user();
        $analysis = app(AvailabilityAnalysis::class);
        $views = $user !== null && app(TenantContext::class)->has() ? $analysis->views($user) : [];
        if ($views === []) {
            return view('livewire.experience.team-availability', ['views' => []]);
        }
        $view = isset($views[$this->view]) ? $this->view : (isset($views[$this->prefer]) ? $this->prefer : array_key_first($views));
        $period = isset(self::PERIODS[$this->period]) ? $this->period : 'day';
        $companies = $view === AvailabilityAnalysis::ME ? [] : $analysis->companies($user, $view);
        $chosen = array_values(array_intersect($this->chosen(), array_keys($companies)));

        $today = $analysis->today();
        [$from, $to] = $this->range($today);
        $ranges = ['focus' => [$from, $to]];
        if ($period === 'day') {
            $ranges += ['week' => [$to->copy()->subDays(6), $to], 'month' => [$to->copy()->startOfMonth(), $to]];
        }
        $data = $analysis->analyse($user, $view, $chosen, $ranges);

        // The chart: the chosen dates, or the seven days that end on the chosen day.
        [$chartFrom, $chartTo] = array_map(fn (Carbon $d) => $d->toDateString(), $ranges['week'] ?? $ranges['focus']);
        $days = array_filter($data['days'], fn (string $date) => $date >= $chartFrom && $date <= $chartTo, ARRAY_FILTER_USE_KEY);

        $live = $period === 'day' && $to->toDateString() === $data['today'];
        [$people, $matching] = $this->people(self::sorted($data['people'], $period === 'day'));

        return view('livewire.experience.team-availability', [
            'views' => $views, 'current' => $view, 'alone' => $view === AvailabilityAnalysis::ME, 'mode' => $period,
            'options' => $companies, 'chosen' => $chosen,
            'rangeFrom' => $from, 'rangeTo' => $to, 'today' => $today, 'earliest' => $this->earliest($today), 'live' => $live,
            'label' => $this->label($period, $from, $to, $today), 'isLatest' => $to->toDateString() >= $data['today'],
            'focus' => $data['ranges']['focus'], 'week' => $data['ranges']['week'] ?? null, 'month' => $data['ranges']['month'] ?? null,
            'days' => $days, 'byCompany' => $this->byCompany($data['companies'], $companies), 'headcount' => count($data['people']),
            'people' => $people, 'matching' => $matching, 'mine' => $view === AvailabilityAnalysis::ME ? ($data['people'][0] ?? null) : null,
            'log' => array_reverse(array_values(array_filter($data['log'], fn (array $d) => $d['date'] >= $chartFrom && $d['date'] <= $chartTo))),
            'calendar' => $user->can('attendance.view') && AttendanceCalendar::canAccess(),
        ]);
    }

    /**
     * The people who match the list's filter and search, and how many there are in all.
     *
     * @param  list<array<string, mixed>>  $people
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function people(array $people): array
    {
        $term = mb_strtolower(trim(mb_substr($this->search, 0, 80)));
        $rows = array_values(array_filter($people, fn (array $p) => ($this->show === '' || ($p['counts'][$this->show] ?? 0) > 0)
            && ($term === '' || str_contains(mb_strtolower($p['name'].' '.$p['code']), $term))));

        return [array_slice($rows, 0, min(5000, max(self::PAGE, $this->limit))), count($rows)];
    }

    /**
     * Whoever needs a look first: on one day by state (late coming before on time), over several days the lowest
     * attendance. Equal ones stay in name order.
     *
     * @param  list<array<string, mixed>>  $people  by name
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $people, bool $single): array
    {
        $rank = fn (array $p) => match (true) {
            ! $single => $p['rate'] ?? 101,
            $p['day']['state'] === 'present' && $p['day']['late'] > 0 => 3.5,
            default => array_search($p['day']['state'], self::ATTENTION, true),
        };
        usort($people, fn (array $a, array $b) => $rank($a) <=> $rank($b));

        return $people;
    }

    /**
     * The largest company first.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $names
     * @return list<array<string, mixed>>
     */
    private function byCompany(array $rows, array $names): array
    {
        $out = [];
        foreach ($rows as $id => $row) {
            $out[] = ['name' => $names[$id] ?? ($id === 0 ? 'No company' : 'Earlier company')] + $row;
        }
        usort($out, fn (array $a, array $b) => [$b['headcount'], mb_strtolower($a['name'])] <=> [$a['headcount'], mb_strtolower($b['name'])]);

        return $out;
    }

    /** @return array{0: Carbon, 1: Carbon} the dates shown: never ahead of today, never further back than the analysis goes */
    private function range(Carbon $today): array
    {
        $anchor = $this->day($this->date, $today, $today);
        if ($this->period === 'dates') {
            $to = $this->day($this->to, $today, $today);
            $from = $this->day($this->from, $to->copy()->subDays(6), $today);
            if ($from->gt($to)) {
                [$from, $to] = [$to, $from];
            }

            return [$from->max($to->copy()->subDays(AvailabilityAnalysis::MAX_DAYS - 1)), $to];
        }

        return match ($this->period) {
            'week' => [$anchor->copy()->startOfWeek(Carbon::MONDAY), $anchor->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay()->min($today)],
            'month' => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()->startOfDay()->min($today)],
            default => [$anchor, $anchor->copy()],
        };
    }

    /** A date the browser sent, kept between the earliest day and today; anything else is the default. */
    private function day(?string $value, Carbon $default, Carbon $today): Carbon
    {
        try {
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1 ? Carbon::createFromFormat('!Y-m-d', (string) $value) : $default->copy();
        } catch (Throwable) {
            $day = $default->copy();
        }

        return $day->max($this->earliest($today))->min($today)->copy();
    }

    private function earliest(Carbon $today): Carbon
    {
        return $today->copy()->startOfMonth()->subMonthsNoOverflow(AvailabilityAnalysis::MONTHS_BACK);
    }

    private function label(string $period, Carbon $from, Carbon $to, Carbon $today): string
    {
        return match (true) {
            $period === 'day' && $to->equalTo($today) => 'Today',
            $period === 'day' => $to->format('D, j M Y'),
            $period === 'month' => $from->format('F Y'),
            default => $from->format('j M').' – '.$to->format('j M Y'),
        };
    }

    /** @return list<int> */
    private function chosen(): array
    {
        return array_values(array_unique(array_map('intval', array_filter($this->companies, 'is_scalar'))));
    }

    private function resetList(): void
    {
        $this->show = '';
        $this->search = '';
        $this->limit = self::PAGE;
    }
}
