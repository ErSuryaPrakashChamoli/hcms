<?php

namespace App\Filament\Resources\ExitCases\RelationManagers;

use App\Filament\Support\AssetLiabilityActions;
use App\Filament\Support\AssetLiabilityColumns;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Matrix row L: the leaver's asset loss and damage charges on the exit case — those still to assess or recover keep the
 * asset clearance open. Shown once the leaver has one, to HR and asset staff who may see the exit case.
 */
class AssetChargesRelationManager extends RelationManager
{
    protected static string $relationship = 'assetLiabilities';

    protected static ?string $title = 'Asset charges';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can('view', $ownerRecord)
            && ($user->can('asset.liability') || $user->can('exit.view') || $user->can('exit.manage') || $user->can('exit.settle'))
            && $ownerRecord->assetLiabilities()->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['asset', 'employee.person', 'raiser', 'closer']))
            ->columns(AssetLiabilityColumns::columns(withAsset: true))
            ->defaultSort('id', 'desc')
            ->paginated(false)
            ->recordActions(AssetLiabilityActions::forLiability());
    }
}
