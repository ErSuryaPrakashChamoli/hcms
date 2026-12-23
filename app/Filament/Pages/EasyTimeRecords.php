<?php

namespace App\Filament\Pages;

use App\Domain\Attendance\Services\EasyTimeBrowser;
use App\Domain\Attendance\Services\EasyTimeSync;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

/**
 * 2026-12-22: EasyTime Pro's own records, read-only (EasyTimeBrowser): its punches with what HumIQ made of each, its
 * employees with the HumIQ employee each code belongs to, and its devices. Only where EasyTime is switched on, for
 * whoever manages attendance devices.
 */
class EasyTimeRecords extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Attendance';

    protected static ?string $navigationLabel = 'EasyTime';

    protected static ?string $title = 'EasyTime records';

    protected static ?int $navigationSort = 41;

    protected static ?string $slug = 'easytime-records';

    protected string $view = 'filament.pages.easytime-records';

    public const VIEWS = ['punches' => 'Punches', 'employees' => 'Employees'];

    #[Url]
    public string $show = 'punches';

    /** Why EasyTime could not be read just now (shown above the table). */
    public ?string $failure = null;

    public static function canAccess(): bool
    {
        return (auth()->user()?->can('attendance.manage') ?? false) && app(EasyTimeSync::class)->allowed();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (! array_key_exists($this->show, self::VIEWS)) {
            $this->show = 'punches';
        }
    }

    /** @return list<array<string, mixed>> */
    public function easyTimeDevices(): array
    {
        try {
            return app(EasyTimeBrowser::class)->devices();
        } catch (Throwable $e) {
            $this->failure = $this->reason($e);

            return [];
        }
    }

    public function viewUrl(string $view): string
    {
        return static::getUrl(['show' => $view]);
    }

    public function table(Table $table): Table
    {
        return ($this->show === 'employees' ? $this->employees($table) : $this->punches($table))
            ->searchable()
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    private function punches(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, array $filters, int $page, int $recordsPerPage) => $this->read(
                fn (EasyTimeBrowser $b) => $b->punches(['from' => $filters['date']['from'] ?? null, 'until' => $filters['date']['until'] ?? null, 'terminal' => $filters['terminal']['value'] ?? null],
                    $search, $sortColumn, $sortDirection, $page, $recordsPerPage), $page, $recordsPerPage))
            ->defaultSort('punch_time', 'desc')
            ->columns([
                TextColumn::make('punch_time')->label('Punch time')->sortable()->formatStateUsing(fn (?string $state) => $state ? Carbon::parse($state)->format('d M Y, H:i:s') : null),
                TextColumn::make('emp_code')->label('Code')->sortable(),
                TextColumn::make('name')->label('Name')->placeholder('—'),
                TextColumn::make('terminal_alias')->label('Device')->sortable(),
                TextColumn::make('verified_by')->label('Verified by')->placeholder('—'),
                TextColumn::make('state')->label('State')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('in_humiq')->label('In HumIQ')->badge()->color(fn (array $record) => $record['in_humiq_tone'] ?? 'gray')
                    ->description(fn (array $record) => $record['employee'] ?? null),
                TextColumn::make('id')->label('Row')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('date')
                    ->schema([
                        DatePicker::make('from')->label('From')->native(false)->default(today()->toDateString()),
                        DatePicker::make('until')->label('Until')->native(false),
                    ])
                    ->indicateUsing(fn (array $data) => collect([
                        filled($data['from'] ?? null) ? 'From '.Carbon::parse($data['from'])->format('d M Y') : null,
                        filled($data['until'] ?? null) ? 'Until '.Carbon::parse($data['until'])->format('d M Y') : null,
                    ])->filter()->values()->all()),
                SelectFilter::make('terminal')->label('Device')->options(fn () => $this->options(fn (EasyTimeBrowser $b) => $b->deviceOptions())),
            ]);
    }

    private function employees(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, array $filters, int $page, int $recordsPerPage) => $this->read(
                fn (EasyTimeBrowser $b) => $b->employees(['department' => $filters['department']['value'] ?? null], $search, $sortColumn, $sortDirection, $page, $recordsPerPage), $page, $recordsPerPage))
            ->defaultSort('emp_code')
            ->columns([
                TextColumn::make('emp_code')->label('Code')->sortable(),
                TextColumn::make('name')->label('Name')->sortable()->placeholder('—'),
                TextColumn::make('department')->label('Department')->placeholder('—'),
                TextColumn::make('hire_date')->label('Joined')->sortable()->date('d M Y')->placeholder('—'),
                TextColumn::make('last_punch')->label('Last punch')->formatStateUsing(fn (?string $state) => $state ? Carbon::parse($state)->format('d M Y, H:i') : null)->placeholder('Never'),
                IconColumn::make('active')->label('Active')->boolean(),
                TextColumn::make('employee')->label('In HumIQ')->placeholder('Not in HumIQ')->color(fn (array $record) => $record['employee'] ? null : 'warning'),
            ])
            ->filters([
                SelectFilter::make('department')->label('Department')->options(fn () => $this->options(fn (EasyTimeBrowser $b) => $b->departments())),
            ]);
    }

    /** @param callable(EasyTimeBrowser): LengthAwarePaginator<array-key, array<string, mixed>> $work */
    private function read(callable $work, int $page, int $perPage): LengthAwarePaginator
    {
        try {
            $this->failure = null;

            return $work(app(EasyTimeBrowser::class));
        } catch (Throwable $e) {
            report($e);
            $this->failure = $this->reason($e);

            return new LengthAwarePaginator([], 0, $perPage, $page);
        }
    }

    /**
     * @param  callable(EasyTimeBrowser): array<array-key, string>  $work
     * @return array<array-key, string>
     */
    private function options(callable $work): array
    {
        try {
            return $work(app(EasyTimeBrowser::class));
        } catch (Throwable) {
            return [];
        }
    }

    private function reason(Throwable $e): string
    {
        return 'EasyTime did not answer: '.mb_strimwidth($e->getMessage(), 0, 160, '…');
    }
}
