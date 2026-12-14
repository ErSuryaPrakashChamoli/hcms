<?php

namespace App\Filament\Resources\GrievanceCategories;

use App\Domain\Grievance\Models\GrievanceCategory;
use App\Domain\Identity\Models\Role;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use App\Filament\Resources\GrievanceCategories\Pages\ManageGrievanceCategories;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\EscalationLevelsField;
use App\Filament\Support\ServiceDeskActions;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use RuntimeException;
use UnitEnum;

class GrievanceCategoryResource extends Resource
{
    protected static ?string $model = GrievanceCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Grievances';

    protected static ?string $navigationLabel = 'Categories & handlers';

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Category')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('code')->required()->maxLength(32)->alphaDash()->disabled(fn (string $operation) => $operation === 'edit')->dehydrated(),
                Select::make('status')->options(ActiveStatus::class)->default(ActiveStatus::Active)->required(),
                Textarea::make('description')->rows(2)->columnSpanFull(),
            ]),
            Section::make('Handling and privacy')->columns(2)->schema([
                TextInput::make('sla_days')->label('Resolve within')->numeric()->minValue(1)->default(30)->suffix('days')->required(),
                TextInput::make('first_response_hours')->label('First response within')->numeric()->integer()->minValue(1)->maxValue(EscalationLadder::MAX_HOURS)->suffix('hours'),
                Toggle::make('is_confidential')->label('Confidential (handlers only)')->default(true),
                Toggle::make('allow_anonymous')->label('Allow anonymous cases'),
                Select::make('handler_role_ids')->label('Handled by roles')->multiple()->options(fn () => Role::query()->orderBy('name')->pluck('name', 'id')->all())->helperText('e.g. the Internal Committee role for PoSH')->columnSpan(2),
            ]),
            // HCM programme K: who is told when a first response or the resolution is overdue (none = a daily reminder to the handler).
            Section::make('Escalation')->columnSpanFull()->schema([EscalationLevelsField::make(['grievance'])]),
            AuditReasonField::make()->visibleOn('edit'),
        ]);
    }

    /** The model checks the escalation levels again; a refusal is shown, not thrown. */
    public static function save(?GrievanceCategory $record, array $data): GrievanceCategory
    {
        try {
            if ($record === null) {
                return GrievanceCategory::query()->create($data);
            }
            $record->withAuditReason(AuditReasonField::extract($data))->update($data);

            return $record;
        } catch (RuntimeException $e) {
            ServiceDeskActions::refuse($e->getMessage());

            throw new Halt;
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('code'),
                IconColumn::make('is_confidential')->label('Confidential')->boolean(),
                IconColumn::make('allow_anonymous')->label('Anonymous')->boolean(),
                TextColumn::make('handlers')->label('Handlers')->state(fn (GrievanceCategory $record) => Role::query()->whereIn('id', $record->handler_role_ids ?? [])->pluck('name')->implode(', '))->placeholder('Not set — assign manually'),
                TextColumn::make('sla_days')->label('SLA')->suffix(' d'),
                TextColumn::make('escalation')->label('Escalation')->state(fn (GrievanceCategory $record) => ($n = count($record->escalationLevels() ?? [])) > 0 ? $n.' '.($n === 1 ? 'level' : 'levels') : null)->placeholder('Daily reminder'),
                TextColumn::make('status')->badge(),
            ])
            ->recordActions([
                EditAction::make()->using(fn (GrievanceCategory $record, array $data) => self::save($record, $data)),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageGrievanceCategories::route('/')];
    }
}
