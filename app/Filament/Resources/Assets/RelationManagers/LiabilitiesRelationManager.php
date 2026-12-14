<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\Filament\Support\AssetLiabilityActions;
use App\Filament\Support\AssetLiabilityColumns;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Matrix row L: the asset's loss and damage charges, newest first (closed ones kept), for people who see asset charges. */
class LiabilitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'liabilities';

    protected static ?string $title = 'Charges';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->can('asset.liability') || $user->can('asset.view') || $user->can('asset.manage')) && $ownerRecord->liabilities()->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['asset', 'employee.person', 'raiser', 'closer']))
            ->columns(AssetLiabilityColumns::columns(withAsset: false))
            ->defaultSort('id', 'desc')
            ->paginated(false)
            ->recordActions(AssetLiabilityActions::forLiability());
    }
}
