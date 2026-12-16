<?php

namespace App\Filament\Pages;

use App\Domain\Attendance\Imports\AttendanceSheetImports;
use App\Domain\Attendance\Imports\PunchImports;
use App\Domain\Compensation\Imports\SalaryImports;
use App\Domain\Employment\Enums\ImportMode;
use App\Domain\Employment\Imports\BankAccountImports;
use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\ImportCatalogue;
use App\Domain\Employment\Imports\ImportGovernance;
use App\Domain\Employment\Imports\ImportTypes;
use App\Domain\Employment\Imports\RowImportTypes;
use App\Domain\Employment\Imports\UploadStanding;
use App\Domain\Employment\Imports\Workbooks\CheckProgress;
use App\Domain\Employment\Imports\Workbooks\WorkbookCatalogue;
use App\Domain\Employment\Imports\Workbooks\WorkbookImports;
use App\Filament\Resources\AttendanceSheetImports\AttendanceSheetImportResource;
use App\Filament\Resources\BankAccountImports\BankAccountImportResource;
use App\Filament\Resources\DataUploads\DataUploadResource;
use App\Filament\Resources\EmployeeImports\EmployeeImportResource;
use App\Filament\Resources\PayrollUploads\PayrollUploadResource;
use App\Filament\Resources\PunchImports\PunchImportResource;
use App\Filament\Resources\SalaryImports\SalaryImportResource;
use App\Filament\Resources\TimeOfficeImports\TimeOfficeImportResource;
use App\Filament\Resources\WorkforceUploads\WorkforceUploadResource;
use App\Filament\Support\ImportActions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;
use UnitEnum;

/**
 * HROne setup parity P2 (Data import → Recent imports): every upload of the last twelve months across modules —
 * employees, bank details, punches, monthly attendance, salaries and the time-office and payroll uploads — in one list,
 * month by month: type and mode, file, uploader, upload / run start / run end times, counts, status and message,
 * who approved it and how (uploader, maker-checker, workflow), the workflow's status, where it came from and its module.
 * Each person sees the upload types they may work on (bank and salary uploads: their own and those they check), opens
 * an upload on its own screen and downloads its file and result file (audited).
 */
class RecentUploads extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Audit';

    protected static ?string $navigationLabel = 'Recent uploads';

    protected static ?string $title = 'Recent uploads';

    protected static ?string $slug = 'recent-uploads';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.recent-uploads';

    public static function canAccess(): bool
    {
        return ImportTypes::allowedTypes(auth()->user()) !== [];
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return array<string, string> Y-m => "October 2026", this month and the eleven before it */
    public static function months(): array
    {
        $months = [];
        $month = Carbon::now()->startOfMonth();
        for ($i = 0; $i < 12; $i++) {
            $months[$month->format('Y-m')] = $month->format('F Y');
            $month = $month->subMonth();
        }

        return $months;
    }

    /** The uploads the signed-in person may see, from the last twelve months. */
    public static function visibleUploads(): Builder
    {
        $user = auth()->user();
        $types = ImportTypes::allowedTypes($user);

        return EmployeeImport::query()->with(['uploader', 'approver'])
            ->where('created_at', '>=', Carbon::now()->startOfMonth()->subMonths(11))
            // Master uploads: a workbook is listed once; its worksheets are opened from the workbook's page.
            ->whereNull('parent_id')
            ->where(function (Builder $query) use ($types, $user) {
                $query->whereRaw('1 = 0');
                foreach ($types as $type) {
                    if (WorkbookCatalogue::isType($type)) {
                        // A workbook can hold bank details or pay: its uploader sees it, and a checker once it may see all of it.
                        $checked = EmployeeImport::query()->where('type', $type)->whereIn('status', ImportGovernance::checkerStates())
                            ->where('uploaded_by', '!=', $user?->getKey() ?? 0)->whereNull('parent_id')->limit(200)->get()
                            ->filter(fn (EmployeeImport $i) => $user !== null && WorkbookImports::maySee($user, $i))->modelKeys();
                        $query->orWhere(fn (Builder $q) => $q->where('type', $type)->where(fn (Builder $w) => $w->where('uploaded_by', $user?->getKey() ?? 0)->orWhereIn('id', $checked)));

                        continue;
                    }
                    $query->orWhere(fn (Builder $q) => in_array($type, [BankAccountImports::TYPE, SalaryImports::TYPE], true) || RowImportTypes::uploaderOnly($type)
                        ? ImportGovernance::ownOrChecked($q->where('type', $type), $type, $user)
                        : $q->where('type', $type));
                }
            });
    }

    /** The screen an upload is worked on. */
    public static function urlFor(EmployeeImport $import): ?string
    {
        if ($import->isWorkbook()) {
            return MasterImport::canAccess() ? MasterImport::getUrl(['upload' => $import->getKey()]) : null;
        }
        $resource = match ($import->type) {
            'employees' => EmployeeImportResource::class,
            BankAccountImports::TYPE => BankAccountImportResource::class,
            SalaryImports::TYPE => SalaryImportResource::class,
            PunchImports::TYPE => PunchImportResource::class,
            AttendanceSheetImports::TYPE => AttendanceSheetImportResource::class,
            default => match (RowImportTypes::TYPES[$import->type][3] ?? null) {
                'payroll' => PayrollUploadResource::class,
                // HROne parity MS-5: workforce uploads (health insurance).
                'workforce' => WorkforceUploadResource::class,
                'time_office' => TimeOfficeImportResource::class,
                // Data import: the heads without an upload screen of their own.
                default => DataUploadResource::class,
            },
        };
        try {
            return $resource::canAccess() ? $resource::getUrl('view', ['record' => $import]) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** What each upload status is called on screen. */
    public const STATUS_LABELS = [
        'uploaded' => 'Uploaded', 'inspected' => 'Read', 'mapped' => 'Columns matched', 'validated' => 'Checked', 'approved' => 'Approved',
        'importing' => 'Importing', 'imported' => 'Imported', 'failed' => 'Failed', 'discarded' => 'Discarded', 'undone' => 'Undone',
    ];

    /** An upload's status in words: a master upload being checked says so, not "uploaded". */
    public static function statusLabel(EmployeeImport $import): string
    {
        if ($import->isWorkbook() && WorkbookImports::checking($import)) {
            return match (CheckProgress::view($import)['state']) {
                'waiting' => 'Waiting for worker',
                'stopped' => 'Check stopped',
                default => 'Checking',
            };
        }

        return self::STATUS_LABELS[$import->status] ?? ucfirst((string) $import->status);
    }

    /** The line under the status: where a check or run stands right now, else the upload's message. */
    public static function statusDetail(EmployeeImport $import): ?string
    {
        if ($import->isWorkbook() && WorkbookImports::checking($import)) {
            return CheckProgress::line($import);
        }
        if ($import->isWorkbook() && $import->status === 'importing') {
            $sheet = $import->options['progress']['sheet'] ?? null;

            return $sheet ? "Running worksheet: {$sheet}" : 'Running';
        }

        // Owner, 2026-12-16: where it stands, with whom (pay changes: their cycle; Owner, 2026-12-10), or what became of it.
        return UploadStanding::line($import, auth()->user());
    }

    /** Whether an upload shown here is being checked or run, so the list refreshes itself. */
    public function inProgress(): bool
    {
        return self::visibleUploads()->where('created_at', '>=', Carbon::now()->subDays(2))
            ->where(fn (Builder $q) => $q->where('status', 'importing')
                ->orWhere(fn (Builder $w) => $w->where('type', 'like', WorkbookCatalogue::TYPE_PREFIX.'%')->whereIn('status', ['uploaded', 'inspected'])))
            ->exists();
    }

    public function table(Table $table): Table
    {
        $run = fn (EmployeeImport $r) => in_array($r->status, ['imported', 'failed', 'undone'], true);

        return $table
            ->query(fn (): Builder => self::visibleUploads())
            ->columns([
                TextColumn::make('created_at')->label('Uploaded')->dateTime()->timezone(fn () => CheckProgress::zone())->sortable(),
                // Data import: the process the file was uploaded for (Opening leave balance, New hire …), else the upload type.
                TextColumn::make('type')->label('Upload')
                    ->formatStateUsing(fn (string $state, EmployeeImport $record) => ImportCatalogue::find($record->options['process'] ?? null)['label'] ?? ImportTypes::label($state))
                    ->description(fn (EmployeeImport $record) => ImportTypes::modes((string) $record->type)[ImportMode::of($record)->value][0] ?? null),
                TextColumn::make('module')->label('Module')->state(fn (EmployeeImport $record) => ImportTypes::moduleLabel((string) $record->type))->toggleable(),
                TextColumn::make('original_name')->label('File')->searchable()->wrap(),
                // Next to the file, so where an upload stands is seen without scrolling; a check in progress says its stage.
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (EmployeeImport $record) => self::statusLabel($record))
                    ->icon(fn (EmployeeImport $record) => in_array(self::statusLabel($record), ['Checking', 'Importing'], true) ? 'heroicon-m-arrow-path' : null)
                    ->color(fn (string $state, EmployeeImport $record) => match (true) {
                        self::statusLabel($record) === 'Check stopped' => 'danger',
                        self::statusLabel($record) === 'Waiting for worker' => 'warning',
                        in_array(self::statusLabel($record), ['Checking', 'Importing'], true) => 'info',
                        default => match ($state) {
                            'imported' => 'success', 'approved', 'validated' => 'warning', 'failed', 'discarded' => 'danger', default => 'gray',
                        },
                    })
                    ->wrap(),
                // Owner, 2026-12-16: whom it is with and what happens next, in its own column.
                TextColumn::make('standing')->label('Where it stands')->state(fn (EmployeeImport $record) => self::statusDetail($record))->placeholder('—')->wrap(),
                TextColumn::make('uploader.name')->label('Uploaded by')->searchable(),
                TextColumn::make('run_started_at')->label('Run started')->dateTime()->timezone(fn () => CheckProgress::zone())->placeholder('—')->toggleable(),
                TextColumn::make('imported_at')->label('Run finished')->dateTime()->timezone(fn () => CheckProgress::zone())->placeholder('—')->toggleable(),
                TextColumn::make('row_count')->label('Rows')->numeric(),
                TextColumn::make('processed')->label('Processed')->state(fn (EmployeeImport $r) => $run($r) ? $r->create_count + $r->update_count + $r->skip_count + $r->failure_count : null)->placeholder('—'),
                TextColumn::make('succeeded')->label('Succeeded')->state(fn (EmployeeImport $r) => $run($r) ? $r->create_count + $r->update_count : null)->placeholder('—'),
                TextColumn::make('failure_count')->label('Failed')->state(fn (EmployeeImport $r) => $run($r) ? $r->failure_count : null)->placeholder('—'),
                TextColumn::make('error_count')->label('Errors')->toggleable(),
                TextColumn::make('approver.name')->label('Approved by')->placeholder('—')
                    ->description(fn (EmployeeImport $record) => ImportGovernance::approvalLabel($record)),
                TextColumn::make('workflow')->label('Workflow')->state(fn (EmployeeImport $record) => ImportGovernance::workflowStatus($record))->placeholder('—')->toggleable(),
                TextColumn::make('source')->label('Uploaded through')->formatStateUsing(fn (?string $state) => EmployeeImport::SOURCES[$state] ?? $state)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('month')->label('Month')->options(self::months())->default(Carbon::now()->format('Y-m'))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereBetween('created_at', [Carbon::parse($data['value'].'-01')->startOfMonth(), Carbon::parse($data['value'].'-01')->endOfMonth()])
                        : $query),
                SelectFilter::make('type')->label('Upload')->options(fn () => collect(ImportTypes::allowedTypes(auth()->user()))->mapWithKeys(fn (string $t) => [$t => ImportTypes::label($t)])->all()),
                SelectFilter::make('module')->label('Module')->options(ImportTypes::MODULES)
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereIn('type', array_values(array_filter(array_keys(ImportTypes::labels()), fn (string $t) => ImportTypes::module($t) === $data['value'])))
                        : $query),
                SelectFilter::make('status')->options(array_intersect_key(self::STATUS_LABELS, array_flip(EmployeeImport::STATUSES))),
            ])
            ->defaultSort('created_at', 'desc')
            // While a check or run is in progress the list follows it by itself; Refresh reads it again at once.
            ->poll(fn () => $this->inProgress() ? '5s' : null)
            ->headerActions([
                Action::make('refresh')->label('Refresh')->icon('heroicon-m-arrow-path')->color('gray')->action(fn () => null),
            ])
            ->recordActions([
                Action::make('open')->label('Open')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                    ->url(fn (EmployeeImport $record) => self::urlFor($record))->visible(fn (EmployeeImport $record) => self::urlFor($record) !== null),
                ImportActions::sendForApproval(),
                ImportActions::approveUpload(approverOnly: true),
                ImportActions::rejectUpload(),
                ImportActions::undoUpload(),
                ImportActions::closeUpload(),
                ImportActions::recalculateDays(),
                ImportActions::downloadOriginal(),
                ImportActions::downloadResults(),
            ])
            ->emptyStateHeading('No uploads this month');
    }
}
