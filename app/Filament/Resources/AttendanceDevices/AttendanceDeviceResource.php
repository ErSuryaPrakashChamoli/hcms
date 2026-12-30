<?php

namespace App\Filament\Resources\AttendanceDevices;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Services\EasyTimeSync;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Organisation\Models\Location;
use App\Filament\Resources\AttendanceDevices\Pages\ManageAttendanceDevices;
use App\Filament\Support\AuditReasonField;
use App\Support\Money\IndianNumber;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Throwable;
use UnitEnum;

/**
 * Biometric Integration Hub (§24): devices push to /api/v1/attendance/devices/{code}/punches with an attendance.write key.
 * 2026-12-22: an EasyTime Pro device is read by HumIQ itself (EasyTimeSync): offered only to the organisation the server
 * names, one per organisation, with Check and Read now beside the scheduled read.
 */
class AttendanceDeviceResource extends Resource
{
    protected static ?string $model = AttendanceDevice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFingerPrint;

    protected static string|UnitEnum|null $navigationGroup = 'Attendance';

    protected static ?string $navigationLabel = 'Devices';

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('code')->required()->maxLength(32)->alphaDash(),
            Select::make('adapter')->options(fn (?AttendanceDevice $record) => static::adapterOptions($record))->default('generic')->required()->live()
                ->rules([fn (?AttendanceDevice $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record) {
                    if ($value === EasyTimeSync::ADAPTER && AttendanceDevice::query()->where('adapter', EasyTimeSync::ADAPTER)->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists()) {
                        $fail('There is an EasyTime device already.');
                    }
                }]),
            Select::make('location_id')->label('Location')->options(fn () => Location::query()->orderBy('name')->pluck('name', 'id')->all())->searchable(),
            Select::make('status')->options(ActiveStatus::class)->default(ActiveStatus::Active)->required(),
            // HROne setup parity (TO-8): HROne's biometric server — a sync agent on the client's server reads the attendance
            // database and pushes punches here. Its credentials stay with the agent; HumIQ keeps what to read and how often.
            Section::make('EasyTime')->columns(2)->columnSpanFull()->visible(fn (Get $get) => $get('adapter') === EasyTimeSync::ADAPTER)->schema([
                DatePicker::make('settings.sync_from')->label('Read punches from')->native(false)->maxDate(today())->placeholder('First day of this month'),
                TagsInput::make('settings.terminals')->label('Only these EasyTime devices (serial numbers)')->placeholder('All'),
            ]),
            Section::make('Sync server')->columns(2)->columnSpanFull()->collapsible()->visible(fn (Get $get) => $get('adapter') !== EasyTimeSync::ADAPTER)->schema([
                Radio::make('settings.sync_mode')->label('How punches arrive')->options(['push' => 'The device pushes them', 'server' => 'A sync agent reads the attendance server'])->default('push')->inline()->live()->columnSpanFull(),
                Select::make('settings.server_type')->label('Server type')->options(['mssql' => 'Microsoft SQL Server', 'mysql' => 'MySQL', 'postgres' => 'PostgreSQL', 'oracle' => 'Oracle', 'access' => 'MS Access', 'csv' => 'File export'])
                    ->visible(fn (Get $get) => $get('settings.sync_mode') === 'server'),
                TextInput::make('settings.server_name')->label('Server name')->maxLength(120)->visible(fn (Get $get) => $get('settings.sync_mode') === 'server'),
                TextInput::make('settings.table_name')->label('Attendance table or view')->maxLength(120)->visible(fn (Get $get) => $get('settings.sync_mode') === 'server'),
                TextInput::make('settings.connection_reference')->label('Connection reference (the name the agent knows; no passwords)')->maxLength(120)->visible(fn (Get $get) => $get('settings.sync_mode') === 'server'),
                TextInput::make('settings.frequency_hours')->label('Sync every (hours)')->numeric()->minValue(1)->maxValue(24)->visible(fn (Get $get) => $get('settings.sync_mode') === 'server'),
                KeyValue::make('settings.column_map')->label('Column mapping (the server column → HumIQ field)')->keyLabel('Server column')->valueLabel('employee_code, punched_at, direction or device_id')
                    ->columnSpanFull()->visible(fn (Get $get) => $get('settings.sync_mode') === 'server'),
            ]),
            Section::make('Alert when nothing arrives')->columns(2)->columnSpanFull()->collapsible()->schema([
                TextInput::make('settings.alert_after_hours')->label('Alert after (hours without punches; blank = never)')->numeric()->minValue(1)->maxValue(720),
                TagsInput::make('settings.alert_emails')->label('Send the alert to')->placeholder('it@example.com'),
                CheckboxList::make('settings.alert_skip_days')->label('Days without alerts')->options(['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'])->columns(7)->columnSpanFull(),
            ]),
            AuditReasonField::make()->visibleOn('edit'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->searchable(),
                TextColumn::make('adapter')->badge()->color('gray')->formatStateUsing(fn (string $state) => config("humiq.attendance.adapters.{$state}.label", $state)),
                TextColumn::make('location.name')->label('Location')->placeholder('—'),
                TextColumn::make('last_seen_at')->dateTime()->placeholder('Never')->since(),
                TextColumn::make('last_read')->label('Last read')->placeholder('—')
                    ->state(fn (AttendanceDevice $record) => $record->adapter === EasyTimeSync::ADAPTER ? ($record->sync_state['ran_at'] ?? null) : null)->since()
                    ->description(fn (AttendanceDevice $record) => static::lastReadSummary($record))
                    ->color(fn (AttendanceDevice $record) => filled($record->sync_state['error'] ?? null) ? 'danger' : null),
                TextColumn::make('status')->badge(),
            ])
            ->defaultSort('name')
            ->recordActions([
                Action::make('easytimeCheck')->label('Check')->icon(Heroicon::OutlinedMagnifyingGlass)->color('gray')
                    ->visible(fn (AttendanceDevice $record) => $record->adapter === EasyTimeSync::ADAPTER && static::canEdit($record))
                    ->action(fn (AttendanceDevice $record) => static::check($record)),
                Action::make('easytimeRead')->label('Read now')->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (AttendanceDevice $record) => $record->adapter === EasyTimeSync::ADAPTER && static::canEdit($record))
                    ->action(fn (AttendanceDevice $record) => static::read($record)),
                EditAction::make()->using(function (AttendanceDevice $record, array $data) {
                    $record->withAuditReason(AuditReasonField::extract($data))->update($data);

                    return $record;
                }),
            ]);
    }

    /** @return array<string, string> EasyTime only for the organisation this server names (or a device that is one already). */
    public static function adapterOptions(?AttendanceDevice $record): array
    {
        $easyTime = $record?->adapter === EasyTimeSync::ADAPTER || app(EasyTimeSync::class)->allowed();

        return collect(config('humiq.attendance.adapters'))
            ->reject(fn ($a, string $key) => $key === EasyTimeSync::ADAPTER && ! $easyTime)
            ->map(fn ($a) => $a['label'])->all();
    }

    public static function lastReadSummary(AttendanceDevice $record): ?string
    {
        $state = $record->adapter === EasyTimeSync::ADAPTER ? ($record->sync_state ?? []) : [];
        if (! isset($state['ran_at'])) {
            return null;
        }
        if (filled($state['error'] ?? null)) {
            return mb_strimwidth((string) $state['error'], 0, 90, '…');
        }

        return ($state['accepted'] ?? 0).' added'.(($state['failed'] ?? 0) > 0 ? ', '.$state['failed'].' unknown code' : '');
    }

    private static function check(AttendanceDevice $record): void
    {
        try {
            $p = app(EasyTimeSync::class)->preview($record);
        } catch (Throwable $e) {
            Notification::make()->danger()->title('EasyTime did not answer')->body(mb_strimwidth($e->getMessage(), 0, 200, '…'))->send();

            return;
        }
        $unknown = count($p['unknown']);
        Notification::make()->info()->persistent()
            ->title(IndianNumber::format($p['waiting']).' punch(es) to read')
            ->body("Codes: {$p['codes']}, known {$p['matched']}, unknown {$unknown}".($unknown > 0 ? ' — '.implode(', ', array_slice($p['unknown'], 0, 20)).($unknown > 20 ? ', …' : '') : ''))
            ->send();
    }

    private static function read(AttendanceDevice $record): void
    {
        try {
            $r = app(EasyTimeSync::class)->sync($record, (int) config('humiq.attendance.easytime.sync_now_rows', 2000));
        } catch (Throwable $e) {
            Notification::make()->danger()->title('Not read')->body(mb_strimwidth($e->getMessage(), 0, 200, '…'))->send();

            return;
        }
        if ($r['error'] !== null) {
            Notification::make()->danger()->title('EasyTime did not answer')->body(mb_strimwidth($r['error'], 0, 200, '…'))->send();

            return;
        }
        Notification::make()->success()
            ->title(IndianNumber::format($r['accepted']).' punch(es) added')
            ->body(collect([
                $r['matched'] > 0 ? "{$r['matched']} earlier punch(es) matched to their employee" : null,
                $r['duplicates'] > 0 ? "{$r['duplicates']} already there" : null,
                $r['failed'] > 0 ? "{$r['failed']} with an unknown code (".implode(', ', array_slice($r['unknown'], 0, 10)).(count($r['unknown']) > 10 ? ', …' : '').')' : null,
                $r['more'] ? 'More to read' : null,
            ])->filter()->implode(' · ') ?: null)
            ->send();
    }

    public static function getPages(): array
    {
        return ['index' => ManageAttendanceDevices::route('/')];
    }
}
