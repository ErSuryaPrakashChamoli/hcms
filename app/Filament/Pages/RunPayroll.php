<?php

namespace App\Filament\Pages;

use App\Domain\Attendance\Services\AttendanceMonthCloses;
use App\Domain\Attendance\Services\AttendanceMonthDesk;
use App\Domain\Attendance\Services\AttendanceMonthPopulation;
use App\Domain\Attendance\Services\AttendanceMonthRuns;
use App\Domain\Organisation\Models\Company;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollRunChecklist;
use App\Domain\Payroll\Services\PayrollRunReview;
use App\Domain\Payroll\Services\PayrollRuns;
use App\Domain\Payroll\Services\PayrollRunStory;
use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use App\Filament\Resources\PayrollRuns\RelationManagers\EntriesRelationManager;
use App\Filament\Support\Pages\Concerns\FixesPayrollChecks;
use App\Filament\Support\Pages\Concerns\RunsSeveralCompanies;
use App\Filament\Support\PayBreakdown;
use App\Filament\Support\PayrollActions;
use App\Filament\Support\PayrollCheckFixes;
use App\Filament\Support\PayrollCorrections;
use App\Filament\Support\PayrollReportActions;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use RuntimeException;
use UnitEnum;

/**
 * Streamline S2 (owner 2026-11-05; HROne's "Process salary"): one guided run of a company's pay month, step by step —
 * pay month · attendance · pre-payroll checks · run payroll · review and approve · close payroll · publish payslips ·
 * pay. Attendance comes first and every check is ticked before the run starts (ST-3, ST-4, enforced again by the run's
 * Calculate action wherever it is pressed); the month closes, then payslips are published (ST-2); the latest closed
 * month can be reopened (ST-1). Every action on the run is the run page's own (PayrollActions::forRun), bound to this
 * month's run, so the rules and messages are the same on both screens.
 *
 * Owner, 2026-12-27: every check is fixed from the check itself (FixesPayrollChecks, PayrollCheckFixes) or skipped with a
 * reason, and several companies run at one go (RunsSeveralCompanies).
 */
class RunPayroll extends Page
{
    use FixesPayrollChecks, RunsSeveralCompanies;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPlayCircle;

    protected static string|UnitEnum|null $navigationGroup = 'Payroll';

    protected static ?string $navigationLabel = 'Run payroll';

    protected static ?string $title = 'Run payroll';

    protected static ?string $slug = 'run-payroll';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.run-payroll';

    /** step key => [label, what happens in it] */
    public const STEPS = [
        'month' => ['Pay month', ''],
        'attendance' => ['Attendance', ''],
        'checks' => ['Pre-payroll checks', ''],
        'calculate' => ['Run payroll', ''],
        'approve' => ['Review and approve', ''],
        'close' => ['Close payroll', ''],
        'publish' => ['Publish payslips', ''],
        'pay' => ['Pay', ''],
    ];

    #[Url]
    public ?string $company = null;

    #[Url]
    public ?string $month = null;

    #[Url]
    public ?string $step = null;

    /** Set by wire:init: the heavy reads (attendance, the checklist) wait for the page to load. */
    public bool $ready = false;

    private ?PayrollRun $runMemo = null;

    private bool $runRead = false;

    private ?array $attendanceMemo = null;

    private ?array $itemsMemo = null;

    private ?array $reviewMemo = null;

    private ?PayrollCheckFixes $fixesMemo = null;

    private ?array $storyMemo = null;

    private ?array $peopleMemo = null;

    /** The employees of the result: which ones (a key of PEOPLE_FILTERS), a name or code, and how many are shown. */
    public string $show = 'all';

    public string $find = '';

    public int $rows = self::PEOPLE_ROWS;

    public const PEOPLE_ROWS = 12;

    public const PEOPLE_FILTERS = ['all' => 'Everyone', 'issues' => 'To look at', 'changed' => 'Big changes', 'new' => 'New', 'lop' => 'Loss of pay', 'added' => 'Pay added'];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->hasPermission('payroll.view')
            && ($user->hasPermission('payroll.calculate') || $user->hasPermission('payroll.approve') || $user->hasPermission('payroll.finalize'));
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $companies = $this->companies();
        if (! array_key_exists((int) $this->company, $companies)) {
            $this->company = $companies === [] ? null : (string) array_key_first($companies);
        }
        if ($this->companyId() !== null && ! array_key_exists((string) $this->month, $this->monthOptions())) {
            $this->month = $this->defaultMonth();
        }
    }

    public function load(): void
    {
        $this->ready = true;
        if ($this->isMany()) {
            $this->loadBoard();

            return;
        }
        if (! array_key_exists((string) $this->step, self::STEPS)) {
            $this->step = $this->firstOpenStep();
        }
    }

    /** @return array<int, string> */
    public function companies(): array
    {
        return Company::query()->orderBy('name')->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    /** @return array<string, string> Y-m => "Oct 2026 · 1 Oct – 31 Oct" */
    public function monthOptions(): array
    {
        $months = $this->companyId() === null ? [] : app(AttendanceMonthDesk::class)->months($this->companyId(), 12, 1);

        // Each company has its own dates for a month: with several, the month alone names it.
        return $this->isMany() ? array_combine(array_keys($months), array_map(fn (string $label) => Str::before($label, ' · '), $months)) : $months;
    }

    public function companyId(): ?int
    {
        return filled($this->company) ? (int) $this->company : null;
    }

    /** @return array{0: int, 1: int} */
    public function period(): array
    {
        return [(int) substr((string) $this->month, 0, 4), (int) substr((string) $this->month, 5, 2)];
    }

    public function monthLabel(): string
    {
        [$year, $month] = $this->period();

        return $year > 0 && $month > 0 ? CarbonImmutable::create($year, $month, 1)->format('M Y') : '';
    }

    public function updatedCompany(): void
    {
        if (! array_key_exists((int) $this->company, $this->companies())) {
            $this->company = (string) array_key_first($this->companies());
        }
        $this->month = $this->defaultMonth();
        $this->afterChange();
    }

    public function updatedMonth(): void
    {
        if (! array_key_exists((string) $this->month, $this->monthOptions())) {
            $this->month = $this->defaultMonth();
        }
        $this->isMany() ? $this->loadBoard() : $this->afterChange();
    }

    public function goTo(string $step): void
    {
        if (array_key_exists($step, self::STEPS)) {
            $this->step = $step;
        }
    }

    public function next(): void
    {
        $keys = array_keys(self::STEPS);
        $i = array_search($this->step, $keys, true);
        $this->step = $keys[min(count($keys) - 1, (int) $i + 1)];
    }

    public function previous(): void
    {
        $keys = array_keys(self::STEPS);
        $i = array_search($this->step, $keys, true);
        $this->step = $keys[max(0, (int) $i - 1)];
    }

    /** Tick a pre-payroll check as checked, as it stands now. */
    public function tick(string $key): void
    {
        abort_unless(auth()->user()?->can('payroll.calculate'), 403);
        try {
            [$year, $month] = $this->period();
            app(PayrollRunChecklist::class)->tick((int) $this->companyId(), $year, $month, $key, auth()->user());
            Notification::make()->success()->title(PayrollRunChecklist::ITEMS[$key][0].' checked')->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Cannot tick this check')->body($e->getMessage())->persistent()->send();
        }
        $this->recount();
    }

    /** Count again: attendance and the checks, and this month's run. The open step stays. */
    public function recount(): void
    {
        Cache::forget($this->snapshotKey('attendance'));
        Cache::forget($this->snapshotKey('items'));
        Cache::forget($this->snapshotKey('days'));
        [$this->attendanceMemo, $this->itemsMemo, $this->people, $this->runRead, $this->runMemo, $this->fixesMemo] = [null, null, [], false, null, null];
    }

    public function fixes(): PayrollCheckFixes
    {
        return $this->fixesMemo ??= new PayrollCheckFixes($this->items() ?? []);
    }

    /** @return list<array{label: string, count: int, note: ?string, by: ?string, at: ?string}> what the month went ahead without */
    public function skips(): array
    {
        [$year, $month] = $this->period();

        return $this->companyId() === null ? [] : app(PayrollRunChecklist::class)->skips($this->companyId(), $year, $month);
    }

    // --- What the steps show ------------------------------------------------------------------------------------------

    public function run(): ?PayrollRun
    {
        if (! $this->runRead) {
            $this->runRead = true;
            [$year, $month] = $this->period();
            $period = $this->companyId() === null ? null : PayrollPeriod::query()->where('company_id', $this->companyId())->where('year', $year)->where('month', $month)->first();
            $this->runMemo = $period?->runs()->with(['period', 'company'])->latest('id')->first();
        }

        return $this->runMemo;
    }

    /** @return array<string, mixed>|null */
    public function attendance(): ?array
    {
        if (! $this->ready || $this->companyId() === null) {
            return null;
        }
        [$year, $month] = $this->period();
        try {
            return $this->attendanceMemo ??= $this->snapshot('attendance', fn () => app(PayrollRunChecklist::class)->attendance($this->companyId(), $year, $month));
        } catch (RuntimeException $e) {
            return $this->attendanceMemo = ['error' => $e->getMessage()];
        }
    }

    /** @return list<array<string, mixed>>|null */
    public function items(): ?array
    {
        if (! $this->ready || $this->companyId() === null) {
            return null;
        }
        [$year, $month] = $this->period();

        return $this->itemsMemo ??= $this->snapshot('items', fn () => app(PayrollRunChecklist::class)->items($this->companyId(), $year, $month));
    }

    /**
     * The checks behind an open drawer are the ones it was opened on: a keystroke in the drawer does not count the whole
     * month again. Anything that decides (a tick, a skip, the run) counts for itself.
     */
    private function snapshot(string $what, \Closure $read): array
    {
        $key = $this->snapshotKey($what);
        if ($this->mountedActions !== [] && is_array($kept = Cache::get($key))) {
            return $kept;
        }

        return tap($read(), fn (array $fresh) => Cache::put($key, $fresh, now()->addMinutes(15)));
    }

    private function snapshotKey(string $what): string
    {
        return "run-payroll:{$what}:".app(TenantContext::class)->id().':'.auth()->id().":{$this->company}:{$this->month}";
    }

    /** @return list<string> why the run cannot start yet (none once attendance is done and every check is ticked) */
    public function blockers(): array
    {
        if (! $this->ready || $this->companyId() === null) {
            return [];
        }
        [$year, $month] = $this->period();

        return app(PayrollRunChecklist::class)->blockers($this->companyId(), $year, $month, $this->items());
    }

    /**
     * Each step with its state: done, attention (something needs a look before the run), current or waiting.
     *
     * @return list<array{key: string, label: string, help: string, state: string}>
     */
    public function steps(): array
    {
        $states = $this->stepStates();

        return array_map(fn (string $key) => ['key' => $key, 'label' => self::STEPS[$key][0], 'help' => self::STEPS[$key][1], 'state' => $states[$key]], array_keys(self::STEPS));
    }

    public function attendanceRequired(): bool
    {
        return app(PayrollRunChecklist::class)->attendanceFirst();
    }

    public function checklistRequired(): bool
    {
        return app(PayrollRunChecklist::class)->checklistRequired();
    }

    public function runUrl(): ?string
    {
        return ($run = $this->run()) !== null && PayrollRunResource::canView($run) ? PayrollRunResource::getUrl('view', ['record' => $run]) : null;
    }

    public function attendanceUrl(): ?string
    {
        return RunAttendance::canAccess() ? RunAttendance::getUrl(['company' => $this->company, 'month' => $this->month]) : null;
    }

    /** Where each check is resolved: [button label, the screen's class]. Only screens the person may open are offered. */
    private const RESOLVE = [
        'new_joiners' => ['Open employees', 'App\\Filament\\Resources\\Employees\\EmployeeResource'],
        'exits' => ['Open exits', 'App\\Filament\\Resources\\ExitCases\\ExitCaseResource'],
        'org_changes' => ['Open employees', 'App\\Filament\\Resources\\Employees\\EmployeeResource'],
        'final_settlements' => ['Open exits', 'App\\Filament\\Resources\\ExitCases\\ExitCaseResource'],
        'uploads' => ['Open payroll uploads', 'App\\Filament\\Resources\\PayrollUploads\\PayrollUploadResource'],
        'one_time_inputs' => ['Open adjustments', 'App\\Filament\\Resources\\PayrollAdjustments\\PayrollAdjustmentResource'],
        'salary_revisions' => ['Open salary revisions', 'App\\Filament\\Resources\\CompensationChanges\\CompensationChangeResource'],
        'structure_missing' => ['Assign salary structures', 'App\\Filament\\Pages\\SalaryStructureRegister'],
        'pay_checks' => ['Open salary structures', 'App\\Filament\\Pages\\SalaryStructureRegister'],
        'leave' => ['Open leave requests', 'App\\Filament\\Resources\\LeaveRequests\\LeaveRequestResource'],
        'arrears' => ['Open attendance arrears', 'App\\Filament\\Resources\\AttendanceArrears\\AttendanceArrearResource'],
        'statutory' => ['Open statutory profiles', 'App\\Filament\\Resources\\EstablishmentStatutoryProfiles\\EstablishmentStatutoryProfileResource'],
        'tax_regime' => ['Open tax declarations', 'App\\Filament\\Resources\\TaxDeclarations\\TaxDeclarationResource'],
        'bank' => ['Open employees', 'App\\Filament\\Resources\\Employees\\EmployeeResource'],
        'loans' => ['Open loans', 'App\\Filament\\Resources\\Loans\\LoanResource'],
        'claims' => ['Open claims', 'App\\Filament\\Resources\\ReimbursementClaims\\ReimbursementClaimResource'],
        'holds' => ['Open salary holds', 'App\\Filament\\Resources\\SalaryHolds\\SalaryHoldResource'],
        'declarations' => ['Open tax declarations', 'App\\Filament\\Resources\\TaxDeclarations\\TaxDeclarationResource'],
        'encashments' => ['Open leave encashments', 'App\\Filament\\Resources\\LeaveEncashments\\LeaveEncashmentResource'],
        'last_month' => ['Open payroll runs', 'App\\Filament\\Resources\\PayrollRuns\\PayrollRunResource'],
    ];

    /** @return array{label: string, url: string}|null the screen where a check is resolved, when the person may open it */
    public function resolveLink(string $key): ?array
    {
        [$label, $class] = self::RESOLVE[$key] ?? [null, null];
        if ($class === null || ! class_exists($class) || ! (bool) rescue(fn () => $class::canAccess(), false, false)) {
            return null;
        }

        return ['label' => $label, 'url' => is_subclass_of($class, \Filament\Resources\Resource::class) ? $class::getUrl('index') : $class::getUrl()];
    }

    /** @return array<string, mixed>|null the calculated month's review (totals, change from last month, unusual changes) */
    public function review(): ?array
    {
        $run = $this->run();
        if (! $this->ready || $run === null || $run->calculated_at === null) {
            return null;
        }

        return $this->reviewMemo ??= app(PayrollRunReview::class)->summary($run);
    }

    /** @return array<string, mixed>|null where the money goes, why it moved, departments, earlier months, each calculation (PayrollRunStory) */
    public function story(): ?array
    {
        $run = $this->run();
        if (! $this->ready || $run === null || $run->calculated_at === null) {
            return null;
        }

        return $this->storyMemo ??= app(PayrollRunStory::class)->of($run);
    }

    /** @return array{counts: array<string, int>, rows: list<array<string, mixed>>, total: int} the result's employees, as filtered */
    public function employees(): array
    {
        $run = $this->run();
        if ($run === null || $run->calculated_at === null) {
            return ['counts' => [], 'rows' => [], 'total' => 0];
        }
        $all = collect($this->peopleMemo ??= app(PayrollRunStory::class)->people($run));
        $counts = ['all' => $all->count()];
        foreach (array_keys(self::PEOPLE_FILTERS) as $key) {
            $counts[$key] ??= $all->filter(fn (array $p) => in_array($key, $p['tags'], true))->count();
        }
        $find = mb_strtolower(trim($this->find));
        $rows = $all->when($this->show !== 'all', fn ($c) => $c->filter(fn (array $p) => in_array($this->show, $p['tags'], true)))
            ->when($find !== '', fn ($c) => $c->filter(fn (array $p) => str_contains(mb_strtolower($p['code'].' '.$p['name'].' '.$p['department']), $find)));

        return ['counts' => $counts, 'rows' => $rows->take(max(self::PEOPLE_ROWS, $this->rows))->values()->all(), 'total' => $rows->count()];
    }

    public function filterPeople(string $key): void
    {
        $this->show = array_key_exists($key, self::PEOPLE_FILTERS) ? $key : 'all';
        $this->rows = self::PEOPLE_ROWS;
    }

    public function updatedFind(): void
    {
        $this->rows = self::PEOPLE_ROWS;
    }

    public function morePeople(): void
    {
        $this->rows += 50;
    }

    /** @return list<array<string, mixed>> each day of the pay month with how many people have it processed */
    public function attendanceDays(): array
    {
        if (! $this->ready || $this->companyId() === null) {
            return [];
        }
        [$year, $month] = $this->period();

        return $this->snapshot('days', function () use ($year, $month) {
            [$start, $end] = app(AttendanceMonthCloses::class)->window((int) $this->companyId(), $year, $month);

            return app(PayrollRunStory::class)->attendanceDays((int) $this->companyId(), CarbonImmutable::parse($start), CarbonImmutable::parse($end));
        });
    }

    /** @return list<array{label: string, net: float, current: bool}> the company's closed months before this one, the latest last */
    public function monthsBefore(): array
    {
        [$year, $month] = $this->period();

        return $this->companyId() === null ? [] : app(PayrollRunReview::class)->closedBefore($this->companyId(), $year, $month)->take(6)->reverse()
            ->map(fn (PayrollRun $r) => ['label' => $r->period->label(), 'net' => (float) $r->total('net'), 'current' => false])->values()->all();
    }

    /** What was recorded after the calculation, so the result on screen is out of date (null = it is current). */
    public function changedSince(): ?string
    {
        return ($run = $this->run()) === null ? null : PayrollCorrections::changed($run);
    }

    /**
     * The one thing to do next on the open step, for the bar at the bottom: an action of this page, the calculation, another
     * step, or nothing but a line saying what is waited for. There is never more than one, so nothing is missed.
     *
     * @return array{do: string, name: ?string, label: ?string, hint: ?string} do = action | calculate | go | check | month | none
     */
    public function nextUp(): array
    {
        $say = fn (string $do, ?string $name = null, ?string $label = null, ?string $hint = null) => ['do' => $do, 'name' => $name, 'label' => $label, 'hint' => $hint];
        $action = fn (string $name, ?string $hint, ?string $otherwise = null) => $this->{$name.'Action'}->isVisible() ? $say('action', $name, null, $hint) : $say('none', null, null, $otherwise ?? $hint);
        $keys = array_keys(self::STEPS);
        $after = $keys[(int) array_search($this->step, $keys, true) + 1] ?? null;
        $on = $after === null ? $say('none') : $say('go', $after, self::STEPS[$after][0]);
        if (! $this->ready || $this->companyId() === null) {
            return $say('none');
        }
        $run = $this->run();

        return match ($this->step) {
            'month' => $run === null ? $action('startRun', null, 'Not started') : $on,
            'attendance' => $this->nextForAttendance($say, $action, $on),
            'checks' => ($open = collect($this->items())->filter(PayrollRunChecklist::isOpen(...)))->isEmpty() || collect($this->blockers())->reject(fn (string $r) => str_starts_with($r, 'Attendance first'))->isEmpty() ? $on
                : $say('check', $open->sortBy(fn (array $i) => $i['status'] === PayrollRunChecklist::BLOCKED ? 0 : 1)->first()['key'], 'Next check', $open->count().' to look at'),
            'calculate' => match (true) {
                $run === null => $action('startRun', null, 'Not started'),
                ! $run->isEditable() => $on,
                $this->blockers() !== [] => ($to = collect($this->blockers())->contains(fn (string $r) => str_starts_with($r, 'Attendance first')) ? 'attendance' : 'checks') === 'attendance'
                    ? $say('go', $to, 'Finish attendance', count($this->blockers()).' to finish first') : $say('go', $to, 'Finish the checks', count($this->blockers()).' to finish first'),
                ! $this->calculateAction->isVisible() => $say('none', null, null, 'Waiting for payroll to be calculated'),
                $run->status === 'draft' => $say('calculate', null, $run->calculated_at === null ? 'Calculate pay' : 'Calculate again', $run->calculated_at === null ? null : 'The run has to be calculated again'),
                $this->changedSince() !== null => $say('calculate', null, 'Calculate again', $this->changedSince()),
                default => $on,
            },
            'approve' => match ($run?->status) {
                null, 'draft' => $say('go', 'calculate', 'Go to Run payroll', 'Calculate the month first'),
                'calculated' => match (true) {
                    $this->changedSince() !== null => $say('go', 'calculate', 'Go to Run payroll', $this->changedSince()),
                    $run->entries()->where('status', 'exception')->exists() => $say('go', 'checks', 'Fix them', 'Some people cannot be paid yet'),
                    default => $action('validate', null, 'Waiting for the run to be validated'),
                },
                'validated' => $run->created_by !== null && $run->created_by === auth()->id() ? $say('none', null, null, 'Someone else has to approve it') : $action('approve', null, 'Waiting for approval'),
                default => $on,
            },
            'close' => match (true) {
                $run?->isLocked() => $on,
                $run?->status === 'approved' => $action('finalize', null, 'Waiting for payroll to be closed'),
                default => $say('go', 'approve', 'Go to Review and approve', 'Approve the month first'),
            },
            'publish' => match (true) {
                ! $run?->isLocked() => $say('go', 'close', 'Go to Close payroll', 'Close the month first'),
                $run->payslips_published_at !== null => $on,
                default => $action('publishPayslips', null, 'Waiting for payslips to be published'),
            },
            'pay' => match (true) {
                ! $run?->isLocked() => $say('go', 'close', 'Go to Close payroll', 'Close the month first'),
                $run->status !== 'paid' => $action('markPaid', null, 'Waiting for the salaries to be paid'),
                ($next = $this->monthAfter()) !== null => $say('month', $next, 'Open '.CarbonImmutable::parse($next.'-01')->format('F Y')),
                default => $say('none'),
            },
            default => $on,
        };
    }

    private function nextForAttendance(\Closure $say, \Closure $action, array $on): array
    {
        $a = $this->attendance();

        return match (true) {
            $a === null, isset($a['error']) => $say('none'),
            $a['done'], $a['skipped'] => $on,
            $a['running'] => $say('none', null, null, 'Attendance is being processed'),
            $a['ended'] && $a['incomplete'] > 0 && $this->processAttendanceAction->isVisible() => $action('processAttendance', $a['incomplete'].' '.Str::plural('person', $a['incomplete']).' to process'),
            $a['ended'] && $a['incomplete'] === 0 && $a['close_enabled'] && ! $a['closed'] => $action('closeAttendance', 'Everyone is processed', 'Waiting for the attendance month to be closed'),
            ! $this->attendanceRequired() => $on,
            default => $say('none', null, null, $a['ended'] ? 'Attendance is not complete' : $a['label'].' has not ended yet'),
        };
    }

    /** The month after the open one, when it can be run. */
    private function monthAfter(): ?string
    {
        [$year, $month] = $this->period();
        $next = CarbonImmutable::create($year, $month, 1)->addMonthNoOverflow()->format('Y-m');

        return array_key_exists($next, $this->monthOptions()) ? $next : null;
    }

    public function openMonth(string $month): void
    {
        $this->month = $month;
        $this->updatedMonth();
        $this->step = 'month';
    }

    // --- Actions ------------------------------------------------------------------------------------------------------

    public function startRunAction(): Action
    {
        return Action::make('startRun')->label(fn () => 'Start '.$this->monthLabel())->icon(Heroicon::OutlinedPlayCircle)
            ->authorize(fn () => auth()->user()->can('payroll.calculate'))
            ->visible(fn () => $this->run() === null)
            ->action(function () {
                try {
                    [$year, $month] = $this->period();
                    $run = app(PayrollRuns::class)->open(Company::query()->findOrFail($this->companyId()), $year, $month, auth()->user());
                    Notification::make()->success()->title('Payroll for '.$run->period->label().' started')->send();
                    $this->afterChange();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Cannot start the month')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    public function processAttendanceAction(): Action
    {
        return Action::make('processAttendance')->label('Process attendance')->icon(Heroicon::OutlinedArrowPath)->color('gray')
            ->authorize(fn () => auth()->user()->hasPermission('attendance.process'))
            ->requiresConfirmation()->modalHeading(fn () => 'Process attendance · '.$this->monthLabel())
            ->action(function () {
                try {
                    [$year, $month] = $this->period();
                    [$start, $end] = app(AttendanceMonthCloses::class)->window((int) $this->companyId(), $year, $month);
                    $employees = app(AttendanceMonthPopulation::class)->filtered((int) $this->companyId(), $start, $end, []);
                    $run = app(AttendanceMonthRuns::class)->start((int) $this->companyId(), $year, $month, $employees, auth()->user(), []);
                    Notification::make()->success()->title('Attendance is being processed')->body("{$run->total} employee(s) queued for {$run->label()}. You will be told when it is done.")->send();
                    $this->afterChange();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Cannot process attendance')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    public function closeAttendanceAction(): Action
    {
        return Action::make('closeAttendance')->label('Close attendance month')->icon(Heroicon::OutlinedLockClosed)->color('success')
            ->authorize(fn () => auth()->user()->hasPermission('attendance.process'))
            ->visible(fn () => app(AttendanceMonthCloses::class)->enabled())
            ->requiresConfirmation()->modalHeading(fn () => 'Close attendance · '.$this->monthLabel())
            ->modalDescription('Requests, corrections, overrides and uploads for the month stop.')
            ->schema([Textarea::make('note')->label('Note (optional)')->maxLength(255)])
            ->action(function (array $data) {
                try {
                    [$year, $month] = $this->period();
                    $row = app(AttendanceMonthCloses::class)->close((int) $this->companyId(), $year, $month, auth()->user(), $data['note'] ?? null);
                    Notification::make()->success()->title("{$row->label()} attendance closed")->send();
                    $this->afterChange();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Cannot close the month')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    /** Calculate from the bar at the bottom: the page shows how far it is while this runs (posPayrollRun, humiq.js). */
    public function calculateNow(): void
    {
        $run = $this->run();
        abort_unless($run !== null && $run->isEditable() && (auth()->user()?->can('payroll.calculate') ?? false), 403);
        PayrollActions::calculate($run);
        $this->afterChange();
    }

    /** A calculation in the background has ended: read the month again and open the step it is at. */
    public function refreshed(): void
    {
        $this->afterChange();
    }

    /** One person's pay, line by line, as on the run page. */
    public function breakdownAction(): Action
    {
        $entry = fn (array $arguments) => $this->run()?->entries()->with(['employee.person', 'lines', 'run.period'])->find((int) ($arguments['entry'] ?? 0));

        return Action::make('breakdown')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth(Width::FiveExtraLarge)
            ->modalHeading(fn (array $arguments) => $entry($arguments)?->employee?->auditLabel() ?? 'Breakdown')
            ->modalContent(function (array $arguments) use ($entry) {
                abort_unless(($found = $entry($arguments)) !== null, 404);

                return view('filament.payroll.breakdown', ['pay' => PayBreakdown::of($found), 'dayAdjustments' => EntriesRelationManager::dayAdjustments($found)]);
            });
    }

    /** A ready layout of the payroll report (PayrollReport::LAYOUTS), in one click. */
    public function layoutFileAction(): Action
    {
        return Action::make('layoutFile')->action(fn (array $arguments) => PayrollReportActions::ready($this->run() ?? abort(404), (string) ($arguments['layout'] ?? ''), (string) ($arguments['format'] ?? '')));
    }

    public function calculateAction(): Action
    {
        return $this->runAction('calculate');
    }

    public function calculateInBackgroundAction(): Action
    {
        return $this->runAction('calculateInBackground')->after(fn () => $this->dispatch('payroll-queued'));
    }

    public function validateAction(): Action
    {
        return $this->runAction('validate');
    }

    public function leaveOutAction(): Action
    {
        return $this->runAction('leaveOut');
    }

    public function approveAction(): Action
    {
        return $this->runAction('approve');
    }

    public function finalizeAction(): Action
    {
        return $this->runAction('finalize');
    }

    public function publishPayslipsAction(): Action
    {
        return $this->runAction('publishPayslips');
    }

    public function reopenMonthAction(): Action
    {
        return $this->runAction('reopenMonth')->color('gray');
    }

    public function reopenAction(): Action
    {
        return $this->runAction('reopen')->color('gray');
    }

    public function bankFileAction(): Action
    {
        return $this->runAction('bankFile');
    }

    public function journalVoucherAction(): Action
    {
        return $this->runAction('journalVoucher');
    }

    public function markPaidAction(): Action
    {
        return $this->runAction('markPaid')->after(function () {
            $this->afterChange();
            if ($this->run()?->status === 'paid') {
                $this->dispatch('payroll-paid');
            }
        });
    }

    public function paymentDateAction(): Action
    {
        return $this->runAction('paymentDate')->label('Change')->link();
    }

    public function addPayAction(): Action
    {
        return $this->runAction('addPay');
    }

    public function paySheetAction(): Action
    {
        return $this->runAction('paySheet', false);
    }

    public function reportAction(): Action
    {
        return $this->runAction('report', false);
    }

    /** The run page's own action, bound to this month's run (it is only rendered while the month has a run). */
    private function runAction(string $name, bool $changes = true): Action
    {
        $action = collect(PayrollActions::forRun())->first(fn (Action $a) => $a->getName() === $name);

        $action->record(fn () => $this->run());

        return $changes ? $action->after(fn () => $this->afterChange()) : $action;
    }

    // --- Internals ----------------------------------------------------------------------------------------------------

    /** @return array<string, string> */
    private function stepStates(): array
    {
        $run = $this->run();
        $status = $run?->status;
        $reached = fn (array $statuses) => in_array($status, $statuses, true);
        $attendance = $this->attendance();
        $items = $this->items();
        $checksDone = $items !== null && collect($this->blockers())->reject(fn (string $r) => str_starts_with($r, 'Attendance first'))->isEmpty();
        $states = [
            'month' => $this->companyId() !== null ? 'done' : 'current',
            'attendance' => $attendance === null ? 'waiting' : (($attendance['done'] ?? false) || ($attendance['skipped'] ?? false) || ! $this->attendanceRequired() ? 'done' : 'attention'),
            'checks' => $items === null ? 'waiting' : ($checksDone ? 'done' : 'attention'),
            'calculate' => $reached(['calculated', 'validated', 'approved', 'finalized', 'paid']) ? 'done' : 'waiting',
            'approve' => $reached(['approved', 'finalized', 'paid']) ? 'done' : 'waiting',
            'close' => $reached(['finalized', 'paid']) ? 'done' : 'waiting',
            'publish' => $run?->payslips_published_at !== null ? 'done' : 'waiting',
            'pay' => $reached(['paid']) ? 'done' : 'waiting',
        ];
        if (array_key_exists((string) $this->step, $states) && $states[$this->step] !== 'done') {
            $states[$this->step] = 'current';
        }

        return $states;
    }

    private function firstOpenStep(): string
    {
        foreach ($this->stepStates() as $key => $state) {
            if ($key !== 'month' && $state !== 'done') {
                return $key;
            }
        }

        return 'pay';
    }

    /** The month to show: the one being run, else the month after the latest closed one, else last month. */
    private function defaultMonth(): ?string
    {
        $companyId = $this->companyId();
        if ($companyId === null) {
            return null;
        }
        $options = $this->monthOptions();
        $open = PayrollRun::query()->where('company_id', $companyId)->whereIn('status', [...PayrollRun::EDITABLE, 'approved'])->with('period')->latest('id')->first();
        $closed = PayrollPeriod::query()->where('company_id', $companyId)->where('status', 'closed')->orderByDesc('year')->orderByDesc('month')->first();
        $candidates = array_filter([
            $open?->period ? sprintf('%04d-%02d', $open->period->year, $open->period->month) : null,
            $closed ? CarbonImmutable::create($closed->year, $closed->month, 1)->addMonthNoOverflow()->format('Y-m') : null,
            array_keys($options)[2] ?? null, // the options run from next month back: [0] next, [1] this, [2] last month
            array_key_first($options),
        ]);
        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $options)) {
                return $candidate;
            }
        }

        return null;
    }

    private function afterChange(): void
    {
        $this->recount();
        [$this->reviewMemo, $this->storyMemo, $this->peopleMemo] = [null, null, null];
        if ($this->ready) {
            $this->step = $this->firstOpenStep();
        }
    }
}
