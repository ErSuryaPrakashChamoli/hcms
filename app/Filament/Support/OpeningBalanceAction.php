<?php

namespace App\Filament\Support;

use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\EmployeeSelection;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Imports\LeaveSheetImports;
use App\Domain\Leave\Models\LeaveBalance;
use App\Domain\Leave\Models\LeaveLedgerEntry;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveYear;
use App\Domain\Leave\Services\OpeningBalances;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Filament\Support\Review\Outcome;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * "Set opening balances" on Leave → Balances (owner, 2026-12-18: a company just onboarded starts everyone at 0, or at the
 * balance HR gives each person, and the leave policy credits from the next month). Who → Balances → Review: the employees,
 * then a grid of employees and leave types typed straight into (the top row fills a whole column), then what happens.
 * A blank cell leaves that balance alone. OpeningBalances::set() posts them, one audited operation for the lot.
 *
 * Also the "Leave balance" step of the New hire wizard (hireFields / fromHire).
 */
final class OpeningBalanceAction
{
    public const NAME = 'setOpeningBalances';

    /** Most employees shown in the grid; above it one balance is given for everyone chosen (or the Excel upload is used). */
    public const GRID_LIMIT = 200;

    public static function make(): Action
    {
        return Action::make(self::NAME)->label('Set opening balances')->icon(Heroicon::OutlinedFlag)
            ->visible(fn () => LeaveCreditAction::allowed(auth()->user()))
            ->authorize(fn () => LeaveCreditAction::allowed(auth()->user()))
            ->modalHeading('Set opening balances')
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitActionLabel('Set balances')
            ->steps([
                Step::make('Who')->columns(2)->schema([
                    Select::make('company_id')->label('Company')->multiple()->preload()->searchable()->placeholder('All')->live()->extraFieldWrapperAttributes(['data-pos-review-blank' => 'All'])
                        ->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')->all()),
                    Select::make('department_id')->label('Department')->multiple()->preload()->searchable()->placeholder('All')->live()->extraFieldWrapperAttributes(['data-pos-review-blank' => 'All'])
                        ->options(fn () => Department::query()->orderBy('name')->limit(1000)->pluck('name', 'id')->all()),
                    WorkforceBulkWizards::employeeSelect('employee_ids', 'Employees', true)->multiple()->placeholder('Everyone')->live()->columnSpanFull()->extraFieldWrapperAttributes(['data-pos-review-blank' => 'Everyone'])
                        ->getOptionLabelsUsing(fn (array $values) => Employee::query()->with('person')->whereKey($values)->get()->mapWithKeys(fn (Employee $e) => [$e->id => $e->auditLabel()])->all()),
                    DatePicker::make('as_on')->label('Balance as on')->required()->live()->default(fn () => today()->toDateString())
                        ->maxDate(fn () => today())->minDate(fn () => self::yearStart())
                        ->helperText(fn (Get $get) => filled($get('as_on')) ? 'The policy credits again from '.OpeningBalances::creditsFrom($get('as_on'))->format('j M Y').'.' : null),
                    Radio::make('start')->label('Start with')->required()->default('zero')
                        ->options(['zero' => '0 for everyone', 'current' => 'The balance they have now', 'blank' => 'Blank (only what I fill in changes)']),
                ])->afterValidation(function (Get $get, Set $set): void {
                    $start = (string) $get('start');
                    $rows = self::startingRows(self::chosen($get('company_id'), $get('department_id'), $get('employee_ids')), $start);
                    // Coming back to this step keeps what was typed, unless the starting choice changed.
                    $typed = $get('balances_start') === $start ? (array) $get('balances') : [];
                    $set('balances', array_replace($rows, array_intersect_key($typed, $rows)));
                    $set('balances_start', $start);
                }),
                Step::make('Balances')->schema([
                    Hidden::make('balances_start'),
                    ViewField::make('balances')->hiddenLabel()->view('filament.leave.opening-balances-grid')
                        ->extraFieldWrapperAttributes(['data-pos-review-skip' => ''])
                        ->viewData(fn (Get $get) => self::grid($get('company_id'), $get('department_id'), $get('employee_ids')))
                        ->rule(fn () => function (string $attribute, mixed $value, Closure $fail): void {
                            try {
                                self::rows((array) $value) !== [] || $fail('Enter at least one balance.');
                            } catch (RuntimeException $e) {
                                $fail($e->getMessage());
                            }
                        }),
                ]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get) => self::review($get))->columnSpanFull(),
                    TextInput::make('note')->label('Reason')->required()->maxLength(255)->default('Opening balance'),
                ]),
            ])
            ->action(function (array $data, Action $action) {
                try {
                    $done = self::assign(auth()->user(), $data);
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Balances not set')->body($e->getMessage())->persistent()->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title('Opening balances set for '.$done.' '.str('employee')->plural($done))->send();
            });
    }

    /**
     * Post the balances: every employee chosen again within the user's access, each checked as the row's "Adjust" is.
     *
     * @param  array<string, mixed>  $data  the wizard's data
     * @return int how many employees were set
     */
    public static function assign(?User $user, array $data): int
    {
        if (! LeaveCreditAction::allowed($user)) {
            throw new RuntimeException('You cannot change leave balances.');
        }
        $on = Carbon::parse((string) ($data['as_on'] ?? ''))->startOfDay();
        if ($on->isAfter(today()) || $on->lt(self::yearStart())) {
            throw new RuntimeException('Choose a date in this leave year, up to today.');
        }
        $note = trim((string) ($data['note'] ?? ''));
        if ($note === '') {
            throw new RuntimeException('Give a reason.');
        }
        $employees = self::chosen($data['company_id'] ?? null, $data['department_id'] ?? null, $data['employee_ids'] ?? null);
        $rows = self::rows((array) ($data['balances'] ?? []));
        $everyone = $employees->count() > self::GRID_LIMIT;
        $work = $employees->map(fn (Employee $e) => ['employee' => $e, 'days' => $rows[$everyone ? 'all' : 'e'.$e->id] ?? []])->filter(fn (array $w) => $w['days'] !== []);
        if ($work->isEmpty()) {
            throw new RuntimeException('Enter at least one balance.');
        }
        foreach ($work as ['employee' => $employee, 'days' => $days]) {
            if (! $user->can('adjust', new LeaveBalance(['employee_id' => $employee->id, 'leave_type_id' => array_key_first($days), 'period_year' => app(LeaveYear::class)->periodFor($on)]))) {
                throw new RuntimeException($employee->auditLabel().' is outside your leave access.');
            }
        }

        @set_time_limit(0);
        app(AuditRecorder::class)->operation('leave', 'Opening balances as on '.$on->toDateString(), function () use ($work, $on, $note) {
            foreach ($work as ['employee' => $employee, 'days' => $days]) {
                app(OpeningBalances::class)->set($employee, $days, $on, $note);
            }

            return ['succeeded' => $work->count()];
        }, $note, LeaveLedgerEntry::class);

        return $work->count();
    }

    /** @return Collection<int, Employee> employed people in the user's access, by name */
    private static function chosen(mixed $companies, mixed $departments, mixed $employees): Collection
    {
        $ids = fn (mixed $value) => array_values(array_filter(array_map('intval', (array) ($value ?? []))));
        $only = $ids($employees);
        $query = app(EmployeeSelection::class)->query(['source' => 'filters', 'company_id' => $ids($companies), 'department_id' => $ids($departments), 'everyone' => true])
            ->employed()->when($only !== [], fn ($q) => $q->whereIn('employees.id', $only));

        return $query->with('person')->get()->sortBy(fn (Employee $e) => mb_strtolower((string) $e->person?->display_name), SORT_NATURAL)->values();
    }

    /** @return array{employees: list<array{key: string, name: string, code: string}>, types: list<array{key: string, label: string}>, total: int, limit: int} */
    private static function grid(mixed $companies, mixed $departments, mixed $employees): array
    {
        $chosen = self::chosen($companies, $departments, $employees);

        return [
            'employees' => $chosen->count() > self::GRID_LIMIT ? [] : $chosen->map(fn (Employee $e) => ['key' => 'e'.$e->id, 'name' => (string) $e->person?->display_name, 'code' => (string) $e->employee_code])->all(),
            'types' => array_values(array_map(fn (LeaveType $t) => ['key' => 't'.$t->id, 'label' => LeaveSheetImports::heading($t)], LeaveSheetImports::leaveColumns())),
            'total' => $chosen->count(), 'limit' => self::GRID_LIMIT,
        ];
    }

    /**
     * The grid as it opens.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<string, array<string, string>> "e{employee}" (or "all") => "t{leave type}" => balance
     */
    private static function startingRows(Collection $employees, string $start): array
    {
        $types = LeaveSheetImports::leaveColumns();
        $blank = [];
        foreach ($types as $type) {
            $blank['t'.$type->id] = $start === 'zero' ? '0' : '';
        }
        $rows = ['all' => $blank];
        if ($employees->count() > self::GRID_LIMIT) {
            return $rows;
        }
        $now = $start !== 'current' ? collect() : LeaveBalance::query()->whereIn('employee_id', $employees->modelKeys())->where('period_year', app(LeaveYear::class)->periodFor(now()))
            ->get(['employee_id', 'leave_type_id', 'closing'])->groupBy('employee_id');
        $rows['all'] = $start === 'current' ? array_map(fn () => '', $blank) : $blank;
        foreach ($employees as $employee) {
            $rows['e'.$employee->id] = $blank;
            foreach ($now->get($employee->id) ?? [] as $balance) {
                // A balance below zero starts blank: an opening balance is what is left.
                if (isset($blank['t'.$balance->leave_type_id]) && (float) $balance->closing >= 0) {
                    $rows['e'.$employee->id]['t'.$balance->leave_type_id] = LeaveType::figure((float) $balance->closing);
                }
            }
        }

        return $rows;
    }

    /**
     * The grid read back: only the cells filled in, as numbers.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, array<int, float>> "e{employee}" (or "all") => leave type id => balance
     */
    private static function rows(array $state): array
    {
        $types = collect(LeaveSheetImports::leaveColumns())->keyBy('id');
        $rows = [];
        foreach ($state as $key => $cells) {
            foreach (is_array($cells) ? $cells : [] as $typeKey => $value) {
                $type = $types->get((int) substr((string) $typeKey, 1));
                $value = trim(is_scalar($value) ? (string) $value : '');
                if ($type === null || $value === '') {
                    continue;
                }
                if (! is_numeric($value) || (float) $value < 0 || (float) $value > 999) {
                    $who = $key === 'all' ? 'Everyone' : (Employee::query()->with('person')->find((int) substr((string) $key, 1))?->auditLabel() ?? 'An employee');
                    throw new RuntimeException("{$who}, {$type->name}: enter a number from 0 to 999.");
                }
                $rows[(string) $key][(int) $type->id] = round((float) $value, 2);
            }
        }

        return $rows;
    }

    private static function review(Get $get): Outcome
    {
        $outcome = Outcome::make('What happens when you set them');
        $employees = self::chosen($get('company_id'), $get('department_id'), $get('employee_ids'));
        $rows = rescue(fn () => self::rows((array) $get('balances')), [], false);
        $everyone = $employees->count() > self::GRID_LIMIT;
        $set = $employees->filter(fn (Employee $e) => ($rows[$everyone ? 'all' : 'e'.$e->id] ?? []) !== []);
        if ($set->isEmpty() || blank($get('as_on'))) {
            return $outcome->status('blocked', 'Not ready')->problems('blocked', 'No balance entered.');
        }
        $on = Carbon::parse($get('as_on'));
        $from = OpeningBalances::creditsFrom($on);
        $types = collect(LeaveSheetImports::leaveColumns())->values();
        $shown = $set->take(10);

        $outcome->headline($set->count().' '.str('employee')->plural($set->count()).' will have these balances as on '.$on->format('j M Y').'.')
            ->fact('Policy credits from', $from->format('j M Y'))
            ->table('Balances', ['Employee', ...$types->map(fn (LeaveType $t) => LeaveSheetImports::heading($t))->all()],
                $shown->map(fn (Employee $e) => [$e->auditLabel(), ...$types->map(fn (LeaveType $t) => isset($rows[$everyone ? 'all' : 'e'.$e->id][$t->id]) ? LeaveType::figure($rows[$everyone ? 'all' : 'e'.$e->id][$t->id]) : 'No change')->all()])->values()->all(),
                $set->count() - $shown->count(), range(1, $types->count()))
            ->note('What was credited, adjusted or taken up to that day is replaced, and stays in History.', 'keep');

        $ahead = app(OpeningBalances::class)->approvedAfter($set->modelKeys(), $on);
        if ($ahead !== []) {
            $names = $set->whereIn('id', array_keys($ahead))->map(fn (Employee $e) => $e->auditLabel().' '.LeaveType::figure(array_sum($ahead[$e->id])));
            $outcome->note('Leave already approved after this date is not taken off again; enter the balance without those days: '.$names->take(10)->implode(', ').($names->count() > 10 ? ' and '.($names->count() - 10).' more' : '').'.', 'warning');
        }
        $years = app(LeaveYear::class);
        if ($years->periodFor($from) !== $years->periodFor($on)) {
            $outcome->note('A new leave year starts on '.$from->format('j M Y').': days above the policy\'s carry-forward limit lapse.', 'warning');
        }

        return $outcome;
    }

    private static function yearStart(): Carbon
    {
        $years = app(LeaveYear::class);

        return $years->start($years->periodFor(today()));
    }

    // --- New hire wizard -------------------------------------------------------------------------------------------------

    /** @return list<Field> the "Leave balance" step: as per policy, or the balance HR gives (the policy credits from the next month) */
    public static function hireFields(): array
    {
        $set = fn (Get $get) => $get('opening_leave_mode') === 'set';

        return [
            Radio::make('opening_leave_mode')->label('Opening leave balance')->live()->default('policy')->columnSpanFull()
                ->options(['policy' => 'As per the leave policy', 'set' => 'Set it here; the policy credits from the next month']),
            ...array_values(array_map(fn (LeaveType $type) => TextInput::make('opening_leave.t'.$type->id)->label(LeaveSheetImports::heading($type))
                ->numeric()->minValue(0)->maxValue(999)->default('0')->visible($set)->required($set), LeaveSheetImports::leaveColumns())),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  the hire wizard's data
     * @return array<int, float> leave type id => balance; nothing when the policy decides
     */
    public static function fromHire(array $data): array
    {
        return ($data['opening_leave_mode'] ?? 'policy') === 'set' ? (self::rows(['all' => (array) ($data['opening_leave'] ?? [])])['all'] ?? []) : [];
    }
}
