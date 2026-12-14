<?php

namespace App\Filament\Resources\InternalOpenings;

use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Career\Services\InternalMobilityAccess;
use App\Domain\Career\Services\InternalOpenings;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use App\Filament\Resources\InternalApplications\InternalApplicationResource;
use App\Filament\Resources\InternalOpenings\Pages\ManageInternalOpenings;
use App\Filament\Support\RuleConditionsSchema;
use App\Filament\Support\TalentActions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Capability matrix row J: internal openings, run by HR (career.openings, in scope) or a hiring manager
 * (career.openings_hire, positions under them). Every write goes through InternalOpenings.
 */
class InternalOpeningResource extends Resource
{
    protected static ?string $model = InternalOpening::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|UnitEnum|null $navigationGroup = 'Talent';

    protected static ?string $navigationLabel = 'Internal openings';

    protected static ?string $modelLabel = 'internal opening';

    protected static ?int $navigationSort = 70;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->hasPermission('career.openings') || $user->hasPermission('career.openings_hire'));
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** Only the openings the user runs (InternalMobilityAccess), never every opening in the tenant. */
    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return $user === null ? InternalOpening::query()->whereRaw('1 = 0') : app(InternalMobilityAccess::class)->managedOpenings($user);
    }

    /** @return list<Section> */
    public static function openingSchema(): array
    {
        $hr = fn () => (bool) auth()->user()?->hasPermission('career.openings');
        $noPosition = fn (Get $get) => blank($get('position_id'));

        return [
            Section::make('Role')->columns(2)->schema([
                Select::make('position_id')->label('Position')->options(fn () => app(InternalOpenings::class)->positionOptions(auth()->user()))
                    ->searchable()->live()->placeholder('No position')->required(fn () => ! $hr())->columnSpanFull(),
                Select::make('designation_id')->label('Role')->options(fn () => TalentActions::designationOptions())->searchable()
                    ->visible($noPosition)->required($noPosition),
                Select::make('organisation_node_id')->label('Organisation unit')->options(fn () => TalentActions::nodeOptions())->searchable()->visible($noPosition),
                Select::make('company_id')->label('Company')->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')->all())->visible($noPosition),
                Select::make('location_id')->label('Location')->options(fn () => Location::query()->orderBy('name')->pluck('name', 'id')->all())->searchable()->visible($noPosition),
                Select::make('grade_id')->label('Grade')->options(fn () => Grade::query()->orderBy('name')->pluck('name', 'id')->all())->visible($noPosition),
                TextInput::make('title')->maxLength(255)->placeholder('Role name'),
                Select::make('hiring_manager_id')->label('Hiring manager')->searchable()->visible($hr)
                    ->getSearchResultsUsing(fn (?string $search) => RuleConditionsSchema::employees(null, $search))
                    ->getOptionLabelUsing(fn ($value) => RuleConditionsSchema::employees([(int) $value])[(int) $value] ?? null),
                Textarea::make('description')->rows(4)->maxLength(5000)->columnSpanFull(),
            ]),
            Section::make('Who can apply')->columns(2)->schema([
                TextInput::make('min_tenure_months')->label('Minimum service (months)')->numeric()->minValue(0)->maxValue(600),
                Select::make('grade_ids')->label('Grades')->multiple()->options(fn () => Grade::query()->orderBy('name')->pluck('name', 'id')->all()),
                Toggle::make('exclude_on_notice')->label('Not on notice')->default(true),
                Toggle::make('exclude_on_improvement_plan')->label('Not on an improvement plan')->default(true),
                Radio::make('match')->label('Conditions')->options(['all' => 'All must match', 'any' => 'Any may match'])->default('all')->inline(),
                RuleConditionsSchema::repeater()->minItems(0)->defaultItems(0),
            ]),
            Section::make('Visibility')->schema([
                Radio::make('visibility')->label('Who sees it')->options(InternalOpening::VISIBILITY)->default('all')->live()->required(),
                Select::make('visible_node_ids')->label('Organisation units')->multiple()->options(fn () => TalentActions::nodeOptions())->searchable()
                    ->visible(fn (Get $get) => $get('visibility') === 'units')->required(fn (Get $get) => $get('visibility') === 'units'),
            ]),
            Section::make('Dates')->columns(2)->schema([
                DatePicker::make('opens_on')->label('Opens on')->default(fn () => now()->toDateString())->required(),
                DatePicker::make('closes_on')->label('Closes on')->default(fn () => now()->addDays(14)->toDateString())->afterOrEqual('opens_on')->required(),
            ]),
        ];
    }

    /** @return array<string, mixed> the draft's values in the form's shape */
    public static function formValues(InternalOpening $record): array
    {
        $rules = (array) ($record->eligibility ?? []);

        return [
            'position_id' => $record->position_id, 'designation_id' => $record->designation_id, 'organisation_node_id' => $record->organisation_node_id,
            'company_id' => $record->company_id, 'location_id' => $record->location_id, 'grade_id' => $record->grade_id, 'title' => $record->title,
            'hiring_manager_id' => $record->hiring_manager_id, 'description' => $record->description,
            'min_tenure_months' => $rules['min_tenure_months'] ?? null, 'grade_ids' => $rules['grade_ids'] ?? [],
            'exclude_on_notice' => (bool) ($rules['exclude_on_notice'] ?? true), 'exclude_on_improvement_plan' => (bool) ($rules['exclude_on_improvement_plan'] ?? true),
            'match' => $rules['match'] ?? 'all', 'conditions' => $rules['conditions'] ?? [],
            'visibility' => $record->visibility, 'visible_node_ids' => $record->visible_node_ids ?? [],
            'opens_on' => $record->opens_on?->toDateString(), 'closes_on' => $record->closes_on?->toDateString(),
        ];
    }

    public static function headerActions(): array
    {
        return [
            Action::make('newOpening')->label('New opening')->icon(Heroicon::OutlinedPlus)
                ->visible(fn () => self::canViewAny())
                ->schema([...self::openingSchema(), Section::make('Publish')->schema([Toggle::make('publish')->label('Publish now')->default(true)])])
                ->action(fn (array $data) => TalentActions::run(fn () => app(InternalOpenings::class)->create($data, auth()->user(), (bool) ($data['publish'] ?? false)),
                    fn (InternalOpening $o) => $o->status === 'open' ? 'Opening published' : 'Draft saved')),
        ];
    }

    public static function table(Table $table): Table
    {
        $manages = fn (InternalOpening $record) => app(InternalMobilityAccess::class)->mayManage(auth()->user(), $record);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['designation', 'position', 'hiringManager.person'])
                ->withCount(['applications as live_applications' => fn ($q) => $q->withoutGlobalScope(AccessScope::class)->whereIn('status', InternalApplication::LIVE)]))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('title')->searchable()->wrap(),
                TextColumn::make('designation.name')->label('Role'),
                TextColumn::make('position.code')->label('Position')->placeholder('—'),
                TextColumn::make('hiring_manager')->label('Hiring manager')
                    ->state(fn (InternalOpening $record) => $record->hiringManager ? $record->hiringManager->employee_code.' · '.$record->hiringManager->person?->full_name : '—'),
                TextColumn::make('opens_on')->label('Opens')->date(),
                TextColumn::make('closes_on')->label('Closes')->date(),
                TextColumn::make('live_applications')->label('Applications'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => InternalOpening::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'open' => 'success', 'draft' => 'warning', default => 'gray'
                    }),
            ])
            ->filters([SelectFilter::make('status')->options(InternalOpening::STATUSES)])
            ->recordActions([
                Action::make('applications')->label('Applications')->icon(Heroicon::OutlinedInboxStack)->color('gray')
                    ->url(fn (InternalOpening $record) => InternalApplicationResource::getUrl('index', ['opening' => $record->id])),
                Action::make('publish')->label('Publish')->icon(Heroicon::OutlinedMegaphone)->requiresConfirmation()
                    ->visible(fn (InternalOpening $record) => $record->status === 'draft' && $manages($record))
                    ->action(fn (InternalOpening $record) => TalentActions::run(fn () => app(InternalOpenings::class)->publish($record, auth()->user()), 'Opening published')),
                Action::make('editDraft')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                    ->visible(fn (InternalOpening $record) => $record->status === 'draft' && $manages($record))
                    ->fillForm(fn (InternalOpening $record) => self::formValues($record))
                    ->schema(self::openingSchema())
                    ->action(fn (InternalOpening $record, array $data) => TalentActions::run(fn () => app(InternalOpenings::class)->updateDraft($record, $data, auth()->user()), 'Draft saved')),
                Action::make('extend')->label('New closing date')->icon(Heroicon::OutlinedCalendarDays)->color('gray')
                    ->visible(fn (InternalOpening $record) => $record->status === 'open' && $manages($record))
                    ->fillForm(fn (InternalOpening $record) => ['closes_on' => $record->closes_on?->toDateString()])
                    ->schema([DatePicker::make('closes_on')->label('Closes on')->required()])
                    ->action(fn (InternalOpening $record, array $data) => TalentActions::run(fn () => app(InternalOpenings::class)->extend($record, (string) $data['closes_on'], auth()->user()), 'Closing date changed')),
                Action::make('close')->label('Close')->icon(Heroicon::OutlinedLockClosed)->color('gray')
                    ->visible(fn (InternalOpening $record) => $record->status === 'open' && $manages($record))
                    ->schema([Textarea::make('reason')->maxLength(500)])
                    ->action(fn (InternalOpening $record, array $data) => TalentActions::run(fn () => app(InternalOpenings::class)->close($record, $data['reason'] ?? null, auth()->user()), 'Opening closed')),
                Action::make('cancel')->label('Cancel')->icon(Heroicon::OutlinedXCircle)->color('danger')
                    ->visible(fn (InternalOpening $record) => in_array($record->status, ['draft', 'open'], true) && $manages($record))
                    ->schema([Textarea::make('reason')->required()->maxLength(500)])
                    ->action(fn (InternalOpening $record, array $data) => TalentActions::run(fn () => app(InternalOpenings::class)->cancel($record, (string) $data['reason'], auth()->user()), 'Opening cancelled')),
            ])
            ->emptyStateHeading('No internal openings');
    }

    public static function getPages(): array
    {
        return ['index' => ManageInternalOpenings::route('/')];
    }
}
