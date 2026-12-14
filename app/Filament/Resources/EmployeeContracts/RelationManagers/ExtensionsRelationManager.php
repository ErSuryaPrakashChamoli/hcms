<?php

namespace App\Filament\Resources\EmployeeContracts\RelationManagers;

use App\Domain\Employment\Models\ContractExtension;
use App\Filament\Support\ContractExtensionActions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Fixed-term contracts: every extension of the contract (the history of its end dates), with approve / reject while one waits. */
class ExtensionsRelationManager extends RelationManager
{
    protected static string $relationship = 'extensions';

    protected static ?string $title = 'Extensions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['requester', 'decider', 'letter']))
            ->columns([
                TextColumn::make('reference')->label('Reference')->state(fn (ContractExtension $record) => $record->reference()),
                TextColumn::make('previous_end_date')->label('From')->date(),
                TextColumn::make('new_end_date')->label('To')->date(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => ContractExtension::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'approved' => 'success', 'pending' => 'warning', 'rejected' => 'danger', default => 'gray'
                    }),
                TextColumn::make('reason')->wrap()->limit(80),
                TextColumn::make('requester.name')->label('Asked by')->placeholder('—'),
                TextColumn::make('decider.name')->label('Decided by')->placeholder('—'),
                TextColumn::make('decided_at')->label('Decided')->dateTime()->placeholder('—'),
                TextColumn::make('letter.number')->label('Letter')->placeholder('—'),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions(ContractExtensionActions::decisions())
            ->emptyStateHeading('Not extended');
    }
}
