<?php

namespace App\Filament\Resources\ExitCases\RelationManagers;

use App\Domain\Exit\Models\ExitNoticeDecision;
use App\Filament\Support\SeparationActions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Audit finding C7: the exit's notice buy-outs and waivers, newest first (replaced and cancelled ones kept), with approve /
 * reject while one waits and cancel. Shown once the exit has one, to whoever may see the exit case.
 */
class NoticeDecisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'noticeDecisions';

    protected static ?string $title = 'Notice decisions';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (auth()->user()?->can('view', $ownerRecord) ?? false) && $ownerRecord->noticeDecisions()->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['recorder', 'decider', 'exitCase']))
            ->columns([
                TextColumn::make('id')->label('Reference')->formatStateUsing(fn ($state, ExitNoticeDecision $record) => $record->reference()),
                TextColumn::make('kind')->label('Decision')->formatStateUsing(fn (string $state) => ExitNoticeDecision::KINDS[$state] ?? $state),
                TextColumn::make('shortfall_days')->label('Shortfall')->suffix(' day(s)'),
                TextColumn::make('reason')->wrap(),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    'in_force' => 'success', 'rejected' => 'danger', 'pending' => 'warning', default => 'gray'
                })->formatStateUsing(fn (string $state) => ExitNoticeDecision::STATUSES[$state] ?? $state),
                TextColumn::make('recorder.name')->label('Recorded by')->placeholder('—'),
                TextColumn::make('created_at')->label('Recorded on')->dateTime(),
                TextColumn::make('decider.name')->label('Decided by')->placeholder('—'),
                TextColumn::make('cancel_reason')->label('Cancelled')->placeholder('—')->wrap()->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->paginated(false)
            ->recordActions(SeparationActions::forNoticeDecision());
    }
}
