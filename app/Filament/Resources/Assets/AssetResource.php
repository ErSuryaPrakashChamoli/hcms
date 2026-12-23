<?php

namespace App\Filament\Resources\Assets;

use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetCategory;
use App\Domain\Assets\Models\AssetModel;
use App\Domain\Assets\Models\AssetSubtype;
use App\Domain\Employment\Models\Employee;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Location;
use App\Domain\People\Services\EmployeePhoto;
use App\Filament\RelationManagers\AuditHistoryRelationManager;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Assets\RelationManagers\AssignmentsRelationManager;
use App\Filament\Resources\Assets\RelationManagers\LiabilitiesRelationManager;
use App\Filament\Resources\Assets\RelationManagers\MovementsRelationManager;
use App\Filament\Resources\Assets\RelationManagers\RepairsRelationManager;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\CustomFieldsSchema;
use App\Filament\Support\TenantUnique;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** The asset register (§38). Employees with only asset.own see what is in their custody. */
class AssetResource extends Resource
{
    protected static ?string $model = Asset::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = 'Assets';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'asset_tag';

    public static function getGloballySearchableAttributes(): array
    {
        return ['asset_tag', 'name', 'serial_number'];
    }

    /** HROne parity XO-1: the register's HR side (the asset register rather than "My assets"). */
    public static function oversees(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->can('asset.view') || $user->can('asset.manage') || $user->can('asset.assign'));
    }

    public static function getNavigationLabel(): string
    {
        return auth()->user()?->can('asset.view') || auth()->user()?->can('asset.manage') || auth()->user()?->can('asset.assign') ? 'Asset register' : 'My assets';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['category', 'subtype', 'model', 'custodian.person', 'location']);
        $user = auth()->user();
        if ($user->can('asset.view') || $user->can('asset.manage') || $user->can('asset.assign')) {
            return $query->with(self::custodianDetails());
        }

        return $query->where('custodian_id', Employee::query()->where('user_id', $user->id)->value('id') ?? 0);
    }

    /**
     * What the register shows about the person holding an asset, to the people who run assets (RMS owner's request,
     * 2026-12-23): their photo (EmployeePhoto), department, designation and manager now, and an exit under way.
     *
     * @return array<int|string, mixed>
     */
    private static function custodianDetails(): array
    {
        return [
            'custodian.photograph', 'custodian.currentPosition.department', 'custodian.currentPosition.designation', 'custodian.currentManager.manager.person',
            'custodian.exitCases' => fn ($cases) => $cases->whereIn('status', ExitCase::OPEN)->orderByDesc('id'),
        ];
    }

    /** The custodian's last working day: of the exit under way, or the day they left. */
    public static function custodianExitDate(Asset $asset): ?CarbonInterface
    {
        $custodian = $asset->custodian;

        return $custodian?->exitCases->first()?->last_working_day ?? $custodian?->exit_date;
    }

    /** "Leaving · resignation" while the exit is under way, "Left" once it is complete. */
    public static function custodianExitNote(Asset $asset): ?string
    {
        $case = $asset->custodian?->exitCases->first();

        return match (true) {
            $case !== null => 'Leaving'.(filled($case->type) ? ' · '.str_replace('_', ' ', (string) $case->type) : ''),
            $asset->custodian?->exit_date !== null => 'Left',
            default => null,
        };
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'in_stock' => 'success', 'assigned' => 'info', 'in_repair', 'in_transit' => 'warning', 'lost' => 'danger', default => 'gray'
        };
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Asset')->columns(3)->schema([
                Select::make('asset_category_id')->label('Category')->required()->live()->options(fn () => AssetCategory::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all()),
                // HROne setup parity AS-A: the sub type (blank: the product's sub type).
                Select::make('asset_subtype_id')->label('Sub type')->placeholder('—')->live()
                    ->options(fn (Get $get) => AssetSubtype::query()->where('asset_category_id', $get('asset_category_id'))->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('asset_model_id')->label('Model')->placeholder('—')->options(fn (Get $get) => AssetModel::query()->where('asset_category_id', $get('asset_category_id'))
                    ->when($get('asset_subtype_id'), fn ($q, $subtype) => $q->where(fn ($w) => $w->where('asset_subtype_id', $subtype)->orWhereNull('asset_subtype_id')))
                    ->get()->mapWithKeys(fn ($m) => [$m->id => $m->auditLabel()])->all()),
                TextInput::make('asset_tag')->label('Asset tag')->required()->maxLength(64)->disabled(fn (string $operation) => $operation === 'edit')->dehydrated()->unique(ignoreRecord: true, modifyRuleUsing: TenantUnique::rule()),
                TextInput::make('name')->required()->maxLength(255)->columnSpan(2),
                TextInput::make('serial_number')->maxLength(128)->required(fn (Get $get) => (bool) AssetCategory::query()->whereKey($get('asset_category_id'))->value('requires_serial')),
                Select::make('condition')->options(config('humiq.assets.conditions'))->default('new')->required(),
                // Closure D52 (revised): a manager limited to some companies or locations names them, or the asset would be
                // out of their own reach once saved.
                Select::make('company_id')->label('Owned by')->placeholder('—')->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->required(fn () => isset(app(AccessScopes::class)->for(auth()->user())['company'])),
                Select::make('location_id')->label('Location')->placeholder('—')->options(fn () => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->required(fn () => isset(app(AccessScopes::class)->for(auth()->user())['location'])),
            ]),
            Section::make('Procurement')->columns(4)->schema([
                DatePicker::make('purchase_date')->native(false),
                TextInput::make('purchase_cost')->numeric()->minValue(0),
                TextInput::make('vendor')->maxLength(255),
                TextInput::make('invoice_number')->maxLength(64),
                DatePicker::make('warranty_until')->native(false),
                Textarea::make('notes')->rows(2)->columnSpan(3),
            ]),
            CustomFieldsSchema::formSection(Asset::class),
            AuditReasonField::make()->visibleOn('edit'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(fn (Asset $record) => "{$record->name} [{$record->asset_tag}]")->columns(4)->schema([
                TextEntry::make('status')->badge()->color(fn (string $state) => self::statusColor($state))->formatStateUsing(fn (string $state) => config("humiq.assets.statuses.{$state}", $state)),
                TextEntry::make('condition')->badge()->color('gray')->formatStateUsing(fn (string $state) => config("humiq.assets.conditions.{$state}", $state)),
                TextEntry::make('category.name')->label('Category'),
                TextEntry::make('subtype.name')->label('Sub type')->placeholder('—'),
                TextEntry::make('model')->label('Model')->state(fn (Asset $record) => $record->model?->auditLabel())->placeholder('—'),
                TextEntry::make('serial_number')->placeholder('—'),
                TextEntry::make('custodian.person.full_name')->label('Custodian')
                    // Closure D52 (revised): a custodian outside the reader's scope is not named.
                    ->placeholder(fn (Asset $record) => $record->custodian_id === null ? 'In stock' : 'Outside your access'),
                ImageEntry::make('custodian_photo')->label('Photo')->circular()->imageSize(64)->placeholder('No photo')
                    ->visible(fn (Asset $record) => static::oversees() && $record->custodian !== null)
                    ->state(fn (Asset $record) => app(EmployeePhoto::class)->url($record->custodian)),
                TextEntry::make('location.name')->label('Location')->placeholder('—'),
                TextEntry::make('company.name')->label('Owned by')->placeholder('—'),
                TextEntry::make('purchase_date')->date()->placeholder('—'),
                TextEntry::make('purchase_cost')->numeric(2)->placeholder('—'),
                TextEntry::make('vendor')->placeholder('—'),
                TextEntry::make('warranty_until')->date()->placeholder('—')->color(fn ($state) => $state && $state->isPast() ? 'danger' : null),
                TextEntry::make('notes')->placeholder('—')->columnSpanFull(),
            ]),
            CustomFieldsSchema::infolistSection(Asset::class),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('asset_tag')->label('Tag')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->description(fn (Asset $record) => $record->model?->auditLabel()),
                TextColumn::make('category.name')->label('Category')->sortable(),
                TextColumn::make('serial_number')->label('Serial')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('status')->badge()->color(fn (string $state) => self::statusColor($state))->formatStateUsing(fn (string $state) => config("humiq.assets.statuses.{$state}", $state)),
                ImageColumn::make('custodian_photo')->label('Photo')->circular()->imageSize(36)->toggleable()->visible(fn () => static::oversees())
                    ->state(fn (Asset $record) => app(EmployeePhoto::class)->url($record->custodian)),
                TextColumn::make('custodian.person.full_name')->label('Custodian')->placeholder(fn (Asset $record) => $record->custodian_id === null ? '—' : 'Outside your access'),
                // The custodian's details for the people who run assets, so that an asset is collected from the right person
                // and before they go (RMS owner's request, 2026-12-23).
                TextColumn::make('custodian.employee_code')->label('Employee ID')->placeholder('—')->searchable()->toggleable()
                    ->visible(fn () => static::oversees()),
                TextColumn::make('custodian_department')->label('Department')->placeholder('—')->toggleable()->visible(fn () => static::oversees())
                    ->state(fn (Asset $record) => $record->custodian?->currentPosition?->department?->name),
                TextColumn::make('custodian_designation')->label('Designation')->placeholder('—')->toggleable()->visible(fn () => static::oversees())
                    ->state(fn (Asset $record) => $record->custodian?->currentPosition?->designation?->name),
                TextColumn::make('custodian_manager')->label('Reporting manager')->placeholder('—')->toggleable()->visible(fn () => static::oversees())
                    ->state(fn (Asset $record) => $record->custodian?->currentManager?->manager?->person?->display_name),
                TextColumn::make('custodian.work_email')->label('Official email')->placeholder('—')->copyable()->toggleable()
                    ->visible(fn () => static::oversees()),
                TextColumn::make('custodian_exit')->label('Exit date')->date('d M Y')->placeholder('—')->toggleable()->visible(fn () => static::oversees())
                    ->state(fn (Asset $record) => static::custodianExitDate($record))
                    ->description(fn (Asset $record) => static::custodianExitNote($record)),
                TextColumn::make('location.name')->label('Location')->placeholder('—')->toggleable(),
                TextColumn::make('condition')->badge()->color('gray')->toggleable(),
                TextColumn::make('warranty_until')->date()->placeholder('—')->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(config('humiq.assets.statuses')),
                SelectFilter::make('asset_category_id')->label('Category')->relationship('category', 'name'),
                SelectFilter::make('asset_subtype_id')->label('Sub type')->relationship('subtype', 'name'),
                // HROne parity XO-1 (matrix 26 §26.1 #2, the Asset acknowledgement entry): assets in use whose custodian has
                // or has not yet acknowledged them (sub types that ask for an acknowledgement) — HR side only.
                SelectFilter::make('acknowledgement')->label('Acknowledgement')
                    ->options(['pending' => 'Waiting for acknowledgement', 'acknowledged' => 'Acknowledged'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'pending' => $query->whereIn($query->getModel()->qualifyColumn('asset_subtype_id'), AssetSubtype::query()->select('id')->where('acknowledgement_required', true))
                            ->whereHas('assignments', fn (Builder $a) => $a->where('status', 'active')->whereNull('acknowledged_at')),
                        'acknowledged' => $query->whereHas('assignments', fn (Builder $a) => $a->where('status', 'active')->whereNotNull('acknowledged_at')),
                        default => $query,
                    })
                    ->visible(fn () => static::oversees()),
                // Assets still with people whose exit is under way or done: to collect.
                SelectFilter::make('custodian_exit')->label('Held by')
                    ->options(['leaving' => 'People leaving or gone'])
                    ->query(fn (Builder $query, array $data): Builder => ($data['value'] ?? null) === 'leaving'
                        ? $query->whereHas('custodian', fn (Builder $employee) => $employee->where(fn (Builder $leaving) => $leaving->whereNotNull('exit_date')
                            ->orWhereHas('exitCases', fn (Builder $case) => $case->whereIn('status', ExitCase::OPEN))))
                        : $query)
                    ->visible(fn () => static::oversees()),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()->visible(fn () => auth()->user()->can('asset.manage'))]);
    }

    public static function getRelations(): array
    {
        return [AssignmentsRelationManager::class, MovementsRelationManager::class, RepairsRelationManager::class, LiabilitiesRelationManager::class, AuditHistoryRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAssets::route('/'),
            'create' => CreateAsset::route('/create'),
            'view' => ViewAsset::route('/{record}'),
            'edit' => EditAsset::route('/{record}/edit'),
        ];
    }
}
