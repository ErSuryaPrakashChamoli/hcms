<?php

namespace App\Filament\Resources\Employees\RelationManagers;

use App\Domain\Onboarding\Models\OnboardingPlan;
use App\Domain\Onboarding\Models\OnboardingTask;
use App\Domain\Onboarding\Support\ItAccess;
use App\Filament\Support\OnboardingTaskActions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/** The employee's current onboarding plan as a checklist grouped by phase. */
class OnboardingRelationManager extends RelationManager
{
    protected static string $relationship = 'onboardingPlans';

    protected static ?string $title = 'Onboarding';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('onboarding.view') || auth()->user()?->can('onboarding.act');
    }

    /**
     * The current plan's tasks. Filament asks the relationship for its query, so this is always a relationship: without a
     * plan, the tasks of an unsaved plan (no rows; a plain query here was a 500 on the Edit page's Employment tab).
     */
    public function getRelationship(): Relation|Builder
    {
        return ($this->getOwnerRecord()->onboardingPlan ?? new OnboardingPlan)->tasks();
    }

    public function table(Table $table): Table
    {
        $plan = $this->getOwnerRecord()->onboardingPlan;

        return $table
            ->heading($plan ? sprintf('%s · %d%% complete · %s', $plan->template?->name ?? 'Onboarding', $plan->progress, OnboardingTask::STATUSES[$plan->status] ?? ucfirst($plan->status)) : 'No onboarding plan yet')
            ->columns([
                TextColumn::make('phase')->badge()->color('gray')->formatStateUsing(fn (string $state) => config("humiq.onboarding.phases.{$state}.label", $state)),
                TextColumn::make('title')->weight('medium')->description(fn (OnboardingTask $record) => $record->description)->wrap(),
                TextColumn::make('type')->badge()->formatStateUsing(fn (string $state) => config("humiq.onboarding.item_types.{$state}", $state))
                    // Onboarding IT access: how many systems are done, and each system's state on hover.
                    ->description(fn (OnboardingTask $record) => $record->type === ItAccess::TYPE ? ItAccess::progress($record->it_access) : null)
                    ->tooltip(fn (OnboardingTask $record) => $record->type === ItAccess::TYPE ? ItAccess::summary($record->it_access) : null),
                TextColumn::make('owner')->label('Owner')->state(fn (OnboardingTask $record) => $record->ownerLabel()),
                TextColumn::make('due_on')->date()->placeholder('—')->color(fn (OnboardingTask $record) => $record->isOverdue() ? 'danger' : null)->sortable(),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    'completed' => 'success', 'skipped' => 'gray', default => 'warning',
                }),
                TextColumn::make('note')->placeholder('—')->wrap()->toggleable(),
                TextColumn::make('completer.name')->label('By')->placeholder('—')->toggleable(),
            ])
            ->filters([SelectFilter::make('status')->options(OnboardingTask::STATUSES)])
            ->defaultSort('sort_order')
            ->recordActions(OnboardingTaskActions::forTable())
            ->emptyStateHeading('No onboarding plan');
    }
}
