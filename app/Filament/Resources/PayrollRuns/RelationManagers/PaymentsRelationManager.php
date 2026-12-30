<?php

namespace App\Filament\Resources\PayrollRuns\RelationManagers;

use App\Domain\Payroll\Models\EmployeePaymentMode;
use App\Domain\Payroll\Models\PayrollPaymentLine;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\BankFile;
use App\Domain\Payroll\Services\PayrollPayments;
use App\Filament\Support\EmployeeFilters;
use App\Support\Money\IndianNumber;
use App\Support\Storage\StagedUpload;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Salary payment reconciliation: the run's payments, one per employee (in the reader's scope), with what the bank said;
 * outcomes recorded one by one, in bulk or from the bank's response file (checked, then applied on confirmation), and
 * failed or returned payments re-issued in a bank file of their own (PayrollPayments).
 */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentLines';

    protected static ?string $title = 'Payments';

    /** @var array<string, array<string, mixed>> this request's checks of stashed response files, by token */
    private array $checks = [];

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof PayrollRun && $ownerRecord->isLocked() && (auth()->user()?->hasPermission('payroll.view') ?? false);
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        $s = $ownerRecord instanceof PayrollRun ? app(PayrollPayments::class)->summary($ownerRecord) : ['total' => 0];

        return $s['total'] > 0 ? "{$s['paid']}/{$s['total']}" : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        $s = app(PayrollPayments::class)->summary($ownerRecord);

        return match (true) {
            $s['failed'] + $s['returned'] > 0 => 'danger',
            $s['total'] > 0 && $s['paid'] === $s['total'] => 'success',
            default => 'warning',
        };
    }

    public function mount(): void
    {
        parent::mount();
        // Runs finalized before payment lines existed get theirs on first open.
        app(PayrollPayments::class)->ensureLines($this->payrollRun());
    }

    public function table(Table $table): Table
    {
        // Fresh fields for every action (a field belongs to one form).
        $reason = fn () => [Textarea::make('reason')->label('Reason')->required()->maxLength(255)->rows(2)];
        $paid = fn () => [
            DatePicker::make('paid_on')->label('Paid on')->native(false)->default(fn () => today())->maxDate(fn () => today())->required(),
            TextInput::make('bank_reference')->label('UTR')->maxLength(100),
        ];

        return $table
            ->heading(fn () => app(PayrollPayments::class)->label($this->payrollRun()))
            ->modifyQueryUsing(fn ($query) => $query->with(['employee.person']))
            ->columns([
                TextColumn::make('employee.employee_code')->label('Code')->searchable(),
                TextColumn::make('employee.person.full_name')->label('Employee')->searchable(['first_name', 'last_name']),
                TextColumn::make('amount')->label('Net pay')->numeric(2),
                TextColumn::make('pay_mode')->label('Pay mode')->formatStateUsing(fn (?string $state) => EmployeePaymentMode::MODES[$state] ?? $state)->toggleable(),
                TextColumn::make('account_reference')->label('Account')->placeholder('—'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => PayrollPaymentLine::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'paid' => 'success', 'failed', 'returned' => 'danger', 'on_hold' => 'warning', default => 'gray',
                    }),
                TextColumn::make('attempt')->label('Attempt'),
                TextColumn::make('bank_reference')->label('UTR')->placeholder('—')->searchable(),
                TextColumn::make('paid_on')->label('Paid on')->date()->placeholder('—'),
                TextColumn::make('failure_reason')->label('Reason')->placeholder('—')->wrap()->toggleable(),
            ])
            ->defaultSort('id')
            ->filters([
                SelectFilter::make('status')->options(PayrollPaymentLine::STATUSES),
                SelectFilter::make('pay_mode')->label('Pay mode')->options(EmployeePaymentMode::MODES),
                EmployeeFilters::codes('employee'),
            ])
            ->headerActions([
                Action::make('uploadResponse')->label('Upload bank response')->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn () => $this->mayRecord())->disabled(fn () => $this->refusal() !== null)->tooltip(fn () => $this->refusal())
                    ->schema([
                        FileUpload::make('file')->label('Bank response file (CSV or Excel)')->required()->disk(StagedUpload::disk())->directory(StagedUpload::DIRECTORY)->visibility('private')
                            ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->maxSize(10240)->storeFileNamesIn('file_name'),
                    ])
                    ->modalSubmitActionLabel('Check')
                    ->action(fn (array $data) => $this->readResponseFile($data)),
                Action::make('reissue')->label('Re-issue failed')->icon('heroicon-o-arrow-path')->color('gray')
                    ->visible(fn () => $this->mayRecord() && $this->payrollRun()->paymentLines()->whereIn('status', ['failed', 'returned'])->exists())
                    ->disabled(fn () => $this->refusal() !== null)->tooltip(fn () => $this->refusal())
                    ->schema(fn () => $this->accountField(null))
                    ->modalSubmitActionLabel('Download file')
                    ->action(fn (array $data) => $this->reissueFile(null, $data)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('paySelected')->label('Mark paid')->icon('heroicon-o-check-circle')->visible(fn () => $this->mayRecord())
                        ->schema($paid())->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records, array $data) => $this->recordOutcome($records->modelKeys(), 'paid', $data)),
                    BulkAction::make('failSelected')->label('Mark failed')->icon('heroicon-o-x-circle')->color('danger')->visible(fn () => $this->mayRecord())
                        ->schema($reason())->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records, array $data) => $this->recordOutcome($records->modelKeys(), 'failed', $data)),
                    BulkAction::make('holdSelected')->label('Put on hold')->icon('heroicon-o-pause-circle')->color('warning')->visible(fn () => $this->mayRecord())
                        ->schema($reason())->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records, array $data) => $this->recordOutcome($records->modelKeys(), 'on_hold', $data)),
                    BulkAction::make('releaseSelected')->label('Release hold')->icon('heroicon-o-play-circle')->color('gray')->visible(fn () => $this->mayRecord())
                        ->requiresConfirmation()->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => $this->recordOutcome($records->modelKeys(), 'pending', [])),
                    BulkAction::make('reissueSelected')->label('Re-issue')->icon('heroicon-o-arrow-path')->color('gray')->visible(fn () => $this->mayRecord())
                        ->schema(fn (Collection $records) => $this->accountField($records->modelKeys()))->modalSubmitActionLabel('Download file')
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records, array $data) => $this->reissueFile($records->modelKeys(), $data)),
                ])->label('Selected'),
            ])
            ->recordActions([
                ActionGroup::make([
                    $this->lineAction('pay', 'Mark paid', 'paid', $paid(), 'heroicon-m-check-circle', 'success'),
                    $this->lineAction('fail', 'Mark failed', 'failed', $reason(), 'heroicon-m-x-circle', 'danger'),
                    $this->lineAction('return', 'Mark returned', 'returned', $reason(), 'heroicon-m-arrow-uturn-left', 'danger'),
                    $this->lineAction('hold', 'Put on hold', 'on_hold', $reason(), 'heroicon-m-pause-circle', 'warning'),
                    $this->lineAction('release', 'Release hold', 'pending', [], 'heroicon-m-play-circle', 'gray')->requiresConfirmation(),
                ]),
            ]);
    }

    /** The check of an uploaded bank response file; "Record" applies it. */
    public function applyResponseAction(): Action
    {
        return Action::make('applyResponse')
            ->modalHeading('Bank response')
            ->modalWidth('5xl')
            ->modalContent(fn (array $arguments) => view('filament.payroll.payment-response-check', ['check' => $this->checkOf($arguments), 'file' => $this->stash($arguments)['file'] ?? null]))
            ->modalSubmitActionLabel(fn (array $arguments) => 'Record '.count($this->checkOf($arguments)['apply']))
            ->action(function (array $arguments) {
                $stash = $this->stash($arguments);
                if ($stash === null) {
                    Notification::make()->warning()->title('The check has expired. Upload the file again.')->send();

                    return;
                }
                try {
                    $result = app(PayrollPayments::class)->applyResponse($this->payrollRun(), $stash['rows'], auth()->user(), $stash['file'] ?? null);
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not recorded')->body($e->getMessage())->send();

                    return;
                }
                Cache::forget($this->stashKey((string) ($arguments['token'] ?? '')));
                Notification::make()->success()->title('Recorded: '.$result['applied'])->send();
            });
    }

    private function payrollRun(): PayrollRun
    {
        /** @var PayrollRun $run */
        $run = $this->getOwnerRecord();

        return $run;
    }

    private function mayRecord(): bool
    {
        return $this->payrollRun()->isLocked() && (auth()->user()?->hasPermission('payroll.payments') ?? false);
    }

    private function refusal(): ?string
    {
        return app(PayrollPayments::class)->refusal($this->payrollRun(), auth()->user());
    }

    /** @param  list<Component>  $schema */
    private function lineAction(string $name, string $label, string $status, array $schema, string $icon, string $color): Action
    {
        return Action::make($name)->label($label)->icon($icon)->color($color)
            ->visible(fn (PayrollPaymentLine $record) => $this->mayRecord() && $this->refusal() === null && $record->canMoveTo($status) && ($status !== 'pending' || $record->status === 'on_hold'))
            ->schema($schema)
            ->action(fn (PayrollPaymentLine $record, array $data) => $this->recordOutcome([$record->getKey()], $status, $data));
    }

    /** @param  list<int|string>  $lineIds */
    private function recordOutcome(array $lineIds, string $status, array $data): void
    {
        try {
            $result = app(PayrollPayments::class)->record($this->payrollRun(), $lineIds, $status, auth()->user(), $data['paid_on'] ?? null, $data['bank_reference'] ?? null, $data['reason'] ?? null);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not recorded')->body($e->getMessage())->send();

            return;
        }
        $notification = Notification::make()->title('Recorded: '.$result['done'])->{$result['skipped'] === [] ? 'success' : 'warning'}();
        if ($result['skipped'] !== []) {
            $notification->body(count($result['skipped']).' not changed: '.implode(' ', array_slice($result['skipped'], 0, 5)));
        }
        $notification->send();
    }

    /**
     * @param  list<int|string>|null  $lineIds
     * @return list<Select>
     */
    private function accountField(?array $lineIds): array
    {
        $employees = $this->payrollRun()->paymentLines()->whereIn('status', ['failed', 'returned'])->when($lineIds !== null, fn ($q) => $q->whereKey($lineIds))
            ->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $groups = $employees === [] ? [] : app(BankFile::class)->groups($this->payrollRun(), $employees);

        return $groups === [] ? [] : [
            Select::make('account_id')->label('Paying account')->required()->default((string) array_key_first($groups))
                ->options(collect($groups)->mapWithKeys(fn (array $g, int $id) => [(string) $id => $g['account']->label().' · '.$g['count'].' transfer(s), '.IndianNumber::format($g['total'], 2)])->all() + ['all' => 'Every transfer (plain file)']),
        ];
    }

    /** @param  list<int|string>|null  $lineIds */
    private function reissueFile(?array $lineIds, array $data): ?StreamedResponse
    {
        $account = filled($data['account_id'] ?? null) && $data['account_id'] !== 'all' ? (int) $data['account_id'] : null;
        try {
            $file = app(PayrollPayments::class)->reissue($this->payrollRun(), auth()->user(), $lineIds, $account);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not re-issued')->body($e->getMessage())->send();

            return null;
        }
        Notification::make()->success()->title('Re-issued: '.$file['count'])->send();

        return response()->streamDownload(fn () => print ($file['csv']), $file['name'], ['Content-Type' => str_ends_with($file['name'], '.txt') ? 'text/plain' : 'text/csv']);
    }

    private function readResponseFile(array $data): void
    {
        $path = $data['file'] ?? null;
        $path = (string) (is_array($path) ? reset($path) : $path);
        $name = $data['file_name'] ?? null;
        $name = is_array($name) ? (string) reset($name) : $name;
        $copy = null;
        try {
            $copy = StagedUpload::toUploadedFile($path, $name);
            $rows = app(PayrollPayments::class)->readResponse($copy->getPathname(), $copy->getClientOriginalName());
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('File not read')->body($e->getMessage())->send();

            return;
        } finally {
            if ($path !== '') {
                try {
                    StagedUpload::discard($path, $copy);
                } catch (RuntimeException) {
                    // already gone
                }
            }
        }
        $token = Str::random(32);
        Cache::put($this->stashKey($token), ['run' => $this->payrollRun()->getKey(), 'rows' => $rows, 'file' => $name ? basename($name) : null], now()->addMinutes(30));
        $this->replaceMountedAction('applyResponse', ['token' => $token]);
    }

    private function stashKey(string $token): string
    {
        return 'payroll-payments:response:'.$this->payrollRun()->tenant_id.':'.auth()->id().':'.$token;
    }

    /** @return array{run: int, rows: list<array<string, mixed>>, file: ?string}|null */
    private function stash(array $arguments): ?array
    {
        $token = (string) ($arguments['token'] ?? '');
        $stash = $token === '' ? null : Cache::get($this->stashKey($token));

        return is_array($stash) && (int) ($stash['run'] ?? 0) === (int) $this->payrollRun()->getKey() ? $stash : null;
    }

    /** @return array{rows: list<array<string, mixed>>, counts: array<string, int>, apply: array<int, array<string, mixed>>} */
    private function checkOf(array $arguments): array
    {
        $token = (string) ($arguments['token'] ?? '');

        return $this->checks[$token] ??= app(PayrollPayments::class)->check($this->payrollRun(), $this->stash($arguments)['rows'] ?? []);
    }
}
