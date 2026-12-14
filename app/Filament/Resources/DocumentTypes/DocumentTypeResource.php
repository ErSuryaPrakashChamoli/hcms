<?php

namespace App\Filament\Resources\DocumentTypes;

use App\Domain\Configuration\Services\OptionLists;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Identity\Models\Role;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Filament\Resources\DocumentTypes\Pages\ManageDocumentTypes;
use App\Filament\Support\AuditReasonField;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use UnitEnum;

class DocumentTypeResource extends Resource
{
    protected static ?string $model = DocumentType::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static string|UnitEnum|null $navigationGroup = 'People Setup';

    protected static ?string $navigationLabel = 'Document types';

    protected static ?int $navigationSort = 90;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('code')->required()->maxLength(32)->alphaDash(),
            // HROne setup parity CA-4: categories are the organisation's list (Option lists → Document categories).
            Select::make('category')->options(fn () => app(OptionLists::class)->options('document_categories'))->required(),
            Select::make('status')->options(ActiveStatus::class)->default(ActiveStatus::Active)->required(),
            Toggle::make('requires_expiry')->label('Has an expiry date')->live(),
            TextInput::make('expiry_alert_days')->label('Expiry alert (days before)')->numeric()->minValue(0)->maxValue(365)
                ->placeholder('Organisation setting')->visible(fn (Get $get) => (bool) $get('requires_expiry')),
            Section::make('Employee')->columns(2)->compact()->columnSpanFull()->schema([
                Toggle::make('employee_can_view')->label('Employee can view')->default(true),
                Toggle::make('employee_can_upload')->label('Employee can upload'),
                Toggle::make('mandatory_for_employee')->label('Mandatory for every employee'),
                Toggle::make('mandatory_for_onboarding')->label('Mandatory for onboarding')->helperText('Enforced only when Setup → Core HR asks for it.'),
            ]),
            Section::make('Sample and profile field')->columns(2)->compact()->columnSpanFull()->schema([
                FileUpload::make('sample_path')->label('Sample file')->disk(fn () => config('humiq.documents.disk'))->directory(fn () => DocumentType::sampleDirectory())->visibility('private')
                    ->maxSize(5120)->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png']),
                Textarea::make('sample_instructions')->label('Instructions')->rows(3)->maxLength(1000),
                Select::make('linked_field')->label('Profile field')->options(fn () => DocumentType::linkedFields())->searchable()->placeholder('None')->live(),
                Toggle::make('required_with_field')->label('Required when the field is entered or changed')->visible(fn (Get $get) => filled($get('linked_field'))),
            ]),
            // Documents governance: only the chosen roles see the type's documents (the employee follows "Employee can view").
            Section::make('Access')->columns(2)->compact()->columnSpanFull()->schema([
                Toggle::make('access_restricted')->label('Restricted')->live(),
                self::accessRoles(),
            ]),
            // Documents governance: keep the documents N months after their expiry, a newer version or upload, then act.
            Section::make('Retention')->columns(3)->compact()->columnSpanFull()->schema(self::retentionFields()),
            AuditReasonField::make()->visibleOn('edit'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code'),
                TextColumn::make('category')->badge()->color('gray')->formatStateUsing(fn (string $state) => app(OptionLists::class)->label('document_categories', $state)),
                IconColumn::make('requires_expiry')->boolean()->label('Expiry'),
                IconColumn::make('mandatory_for_onboarding')->boolean()->label('Onboarding'),
                IconColumn::make('mandatory_for_employee')->boolean()->label('Every employee')->toggleable(),
                IconColumn::make('employee_can_upload')->boolean()->label('Employee uploads')->toggleable(),
                TextColumn::make('linked_field')->label('Profile field')->placeholder('—')->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn (?string $state) => DocumentType::linkedFields()[$state] ?? $state),
                IconColumn::make('access_restricted')->boolean()->label('Restricted')->toggleable(),
                TextColumn::make('retention')->label('Retention')->state(fn (DocumentType $record) => $record->retentionSummary())->placeholder('Keep')->toggleable(),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                SelectFilter::make('category')->options(fn () => app(OptionLists::class)->options('document_categories')),
                TernaryFilter::make('access_restricted')->label('Restricted'),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()->using(function (DocumentType $record, array $data) {
                    $record->withAuditReason(AuditReasonField::extract($data))->update($data);

                    return $record;
                }),
            ])
            ->toolbarActions([
                // Documents governance: restrict (or open) every selected type at once, e.g. a whole category.
                BulkAction::make('restrictAccess')->label('Access')->icon(Heroicon::OutlinedLockClosed)->color('gray')
                    ->visible(fn () => auth()->user()?->can('document.types') ?? false)
                    ->schema([Toggle::make('access_restricted')->label('Restricted')->default(true)->live(), self::accessRoles(), AuditReasonField::make()])
                    ->action(function (Collection $records, array $data) {
                        $reason = AuditReasonField::extract($data);
                        $restricted = (bool) ($data['access_restricted'] ?? false);
                        $records->each(fn (DocumentType $type) => $type->withAuditReason($reason)->update(['access_restricted' => $restricted, 'access_role_ids' => $restricted ? ($data['access_role_ids'] ?? []) : null]));
                        Notification::make()->success()->title($records->count().' document type(s) '.($restricted ? 'restricted' : 'open to document readers'))->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function accessRoles(): Select
    {
        return Select::make('access_role_ids')->label('Roles that see these documents')->multiple()->searchable()
            ->options(fn () => Role::query()->orderBy('name')->pluck('name', 'id')->all())
            ->visible(fn (Get $get) => (bool) $get('access_restricted'))->required(fn (Get $get) => (bool) $get('access_restricted'));
    }

    /** @return list<Component> */
    public static function retentionFields(): array
    {
        $ruled = fn (Get $get) => filled($get('retention_basis'));

        return [
            Select::make('retention_basis')->label('Counted from')->options(DocumentType::RETENTION_BASES)->placeholder('No rule (keep)')->live()
                ->afterStateUpdated(fn (Set $set, ?string $state) => $state === 'superseded' ? $set('retention_action', 'delete_file') : null),
            TextInput::make('retention_months')->label('Months')->integer()->minValue(1)->maxValue(DocumentType::RETENTION_MAX_MONTHS)
                ->visible($ruled)->required($ruled),
            Select::make('retention_action')->label('Then')->visible($ruled)->required($ruled)
                ->options(fn (Get $get) => $get('retention_basis') === 'superseded' ? array_intersect_key(DocumentType::RETENTION_ACTIONS, ['delete_file' => true]) : DocumentType::RETENTION_ACTIONS),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ManageDocumentTypes::route('/')];
    }
}
