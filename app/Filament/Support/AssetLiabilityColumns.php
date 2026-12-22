<?php

namespace App\Filament\Support;

use App\Domain\Assets\Models\AssetLiability;
use App\Support\Tenancy\ViewerClock;
use Filament\Tables\Columns\TextColumn;

/** Matrix row L: the columns of an asset charge list (the asset page and the exit case). */
final class AssetLiabilityColumns
{
    /** @return list<TextColumn> */
    public static function columns(bool $withAsset): array
    {
        return array_values(array_filter([
            TextColumn::make('id')->label('Reference')->formatStateUsing(fn ($state, AssetLiability $record) => $record->reference()),
            $withAsset ? TextColumn::make('asset.name')->label('Asset')->description(fn (AssetLiability $record) => $record->asset?->asset_tag) : null,
            $withAsset ? null : TextColumn::make('employee.person.full_name')->label('Employee')->description(fn (AssetLiability $record) => $record->employee?->employee_code)->placeholder('—'),
            TextColumn::make('kind')->badge()->color('gray')->formatStateUsing(fn (string $state) => AssetLiability::KINDS[$state] ?? $state),
            TextColumn::make('amount')->label('Amount')->numeric(2)->placeholder('To assess'),
            TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                'pending' => 'warning', 'open' => 'danger', 'recovered' => 'success', default => 'gray'
            })->formatStateUsing(fn (string $state) => AssetLiability::STATUSES[$state] ?? $state),
            TextColumn::make('reason')->wrap()->placeholder('—'),
            TextColumn::make('created_at')->label('Raised on')->date(timezone: fn () => ViewerClock::zone()),
            TextColumn::make('raiser.name')->label('Raised by')->placeholder('—')->toggleable(),
            TextColumn::make('closer.name')->label('Closed by')->placeholder('—')->toggleable(),
            TextColumn::make('closed_note')->label('Closing note')->placeholder('—')->wrap()->toggleable(),
            TextColumn::make('evidence_name')->label('Evidence')->placeholder('—')->toggleable(),
        ]));
    }
}
