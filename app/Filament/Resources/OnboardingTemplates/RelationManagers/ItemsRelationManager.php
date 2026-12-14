<?php

namespace App\Filament\Resources\OnboardingTemplates\RelationManagers;

use App\Domain\Configuration\Models\Form;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Feedback\Services\FeedbackTemplates;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Onboarding\Models\OnboardingTemplateItem;
use App\Domain\Onboarding\Support\ItAccess;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Checklist items';

    public function form(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Select::make('phase')->options(collect(config('humiq.onboarding.phases'))->map(fn ($p) => $p['label'])->all())->required(),
            Select::make('type')->options(config('humiq.onboarding.item_types'))->default('task')->required()->live(),
            TextInput::make('sort_order')->numeric()->default(0),
            TextInput::make('title')->required()->maxLength(255)->columnSpan(2),
            TextInput::make('due_offset_days')->label('Due (days from joining)')->numeric()->helperText('Blank uses the phase default.'),
            Textarea::make('description')->rows(2)->columnSpanFull(),
            Select::make('owner_type')->options(config('humiq.onboarding.owner_types'))->default('employee')->required()->live(),
            Select::make('owner_role_id')->label('Role')->options(fn () => Role::query()->orderBy('name')->pluck('name', 'id')->all())->visible(fn (Get $get) => $get('owner_type') === 'role')->required(fn (Get $get) => $get('owner_type') === 'role'),
            Select::make('owner_user_id')->label('User')->options(fn () => User::query()->forCurrentTenant()->orderBy('name')->pluck('name', 'id')->all())->searchable()->visible(fn (Get $get) => $get('owner_type') === 'user')->required(fn (Get $get) => $get('owner_type') === 'user'),
            Select::make('document_type_id')->label('Document type')->options(fn () => DocumentType::grouped(DocumentType::query()->orderBy('name')->get()))->searchable()->visible(fn (Get $get) => $get('type') === 'document'),
            Select::make('form_id')->label('Form')->options(fn () => Form::query()->orderBy('name')->pluck('name', 'id')->all())->visible(fn (Get $get) => $get('type') === 'form'),
            // HROne setup parity P13: a profile section to complete, a feedback template to answer (e.g. the induction
            // evaluation), a declaration the owner confirms.
            Select::make('profile_section')->label('Profile section')->options(config('humiq.onboarding.profile_sections'))->native(false)
                ->visible(fn (Get $get) => $get('type') === 'profile_section')->required(fn (Get $get) => $get('type') === 'profile_section'),
            Select::make('feedback_template_id')->label('Feedback template')->options(fn () => FeedbackTemplates::options())->native(false)
                ->visible(fn (Get $get) => $get('type') === 'feedback')->required(fn (Get $get) => $get('type') === 'feedback'),
            // Onboarding IT access: the systems to set up, from Setup → Workforce → IT access; owner blank = the IT role.
            CheckboxList::make('it_systems')->label('Systems')->columns(2)->columnSpanFull()
                ->options(fn (?OnboardingTemplateItem $record) => ItAccess::options((array) ($record?->it_systems ?? [])))
                ->visible(fn (Get $get) => $get('type') === ItAccess::TYPE)->required(fn (Get $get) => $get('type') === ItAccess::TYPE),
            Toggle::make('is_mandatory')->label('Mandatory')->default(true),
            Textarea::make('declaration_text')->label('Declaration statement')->rows(2)->maxLength(2000)->columnSpanFull()->visible(fn (Get $get) => ! in_array($get('type'), ['feedback', ItAccess::TYPE], true))
                ->placeholder('Write declaration statement here…')->helperText('The owner confirms it, with the time and address recorded.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            // The owner column names the role or user of each item: loaded with the rows, not one query per row.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['ownerRole', 'ownerUser']))
            ->columns([
                TextColumn::make('phase')->badge()->color('gray')->formatStateUsing(fn (string $state) => config("humiq.onboarding.phases.{$state}.label", $state)),
                TextColumn::make('sort_order')->label('#'),
                TextColumn::make('title')->wrap(),
                TextColumn::make('type')->badge()->formatStateUsing(fn (string $state) => config("humiq.onboarding.item_types.{$state}", $state))
                    ->description(fn (OnboardingTemplateItem $record) => $record->type === ItAccess::TYPE ? implode(', ', (array) $record->it_systems) : null),
                TextColumn::make('owner_type')->label('Owner')->formatStateUsing(fn (string $state, OnboardingTemplateItem $record) => match (true) {
                    $state === 'role' => 'Role: '.$record->ownerRole?->name,
                    $state === 'user' => $record->ownerUser?->name,
                    $record->type === ItAccess::TYPE => 'IT role',
                    default => config("humiq.onboarding.owner_types.{$state}", $state),
                }),
                TextColumn::make('due_offset_days')->label('Due +days')->placeholder('phase'),
                IconColumn::make('is_mandatory')->boolean()->label('Mandatory'),
            ])
            ->defaultSort('sort_order')
            ->headerActions([CreateAction::make()->modalWidth('3xl')])
            ->recordActions([EditAction::make()->modalWidth('3xl'), DeleteAction::make()]);
    }
}
