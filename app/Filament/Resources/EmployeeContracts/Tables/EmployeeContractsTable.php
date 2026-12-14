<?php

namespace App\Filament\Resources\EmployeeContracts\Tables;

use App\Domain\Employment\Models\EmployeeContract;
use App\Domain\Employment\Services\ContractExpiryAlerts;
use App\Domain\Partners\Models\Vendor;
use App\Filament\Support\ContractExtensionActions;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EmployeeContractsTable
{
    public static function configure(Table $table): Table
    {
        $today = fn () => now()->toDateString();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['employee.person', 'vendor'])->withCount(['extensions as pending_extensions' => fn (Builder $q) => $q->where('status', 'pending')]))
            ->columns([
                TextColumn::make('employee.employee_code')->label('Code')->searchable(),
                TextColumn::make('employee')->label('Employee')->state(fn (EmployeeContract $record) => $record->employee?->person?->full_name),
                TextColumn::make('vendor.name')->label('Agency')->placeholder('Direct'),
                TextColumn::make('contract_number')->label('Contract')->searchable(),
                TextColumn::make('start_date')->label('Starts')->date()->sortable(),
                TextColumn::make('end_date')->label('Ends')->date()->placeholder('Open')->sortable(),
                TextColumn::make('current')->label('Status')->badge()
                    ->state(fn (EmployeeContract $record) => $record->isCurrent() ? 'Current' : ($record->start_date->isFuture() ? 'Upcoming' : 'Ended'))
                    ->color(fn (string $state) => match ($state) {
                        'Current' => 'success', 'Upcoming' => 'info', default => 'gray'
                    }),
                TextColumn::make('pending_extensions')->label('Extension')->badge()->color('warning')
                    ->formatStateUsing(fn ($state) => (int) $state > 0 ? 'Waiting for approval' : null)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('vendor_id')->label('Agency')->options(fn () => Vendor::query()->orderBy('name')->pluck('name', 'id')->all()),
                // Fixed-term contracts: those ending within the expiry alert window (30 days when the alerts are off).
                Filter::make('ending_soon')->label('Ending soon')
                    ->query(fn (Builder $q) => $q->whereDate('end_date', '>=', $today())
                        ->whereDate('end_date', '<=', now()->addDays(app(ContractExpiryAlerts::class)->days() ?: 30)->toDateString())),
                TernaryFilter::make('current')->label('Current')
                    ->queries(
                        true: fn (Builder $q) => $q->where('start_date', '<=', $today())->where(fn (Builder $w) => $w->whereNull('end_date')->orWhere('end_date', '>=', $today())),
                        false: fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('start_date', '>', $today())->orWhere('end_date', '<', $today())),
                    ),
            ])
            ->defaultSort('start_date', 'desc')
            ->recordActions([ContractExtensionActions::extend(), EditAction::make()])
            ->emptyStateHeading('No contracts yet');
    }
}
