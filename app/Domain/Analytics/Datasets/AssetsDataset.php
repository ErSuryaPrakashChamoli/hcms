<?php

namespace App\Domain\Analytics\Datasets;

use App\Domain\Assets\Models\Asset;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The asset register as a dataset. Assets carry no access scope of their own (the asset screens show the register to the
 * asset team), so the report applies the reader's organisation scope itself, as records with several organisation
 * dimensions do (ScopedByOrganisationDimensions): a scoped company or location must be the asset's own, and a scoped
 * dimension an asset does not carry (department, grade …) leaves every asset out (fail closed). Unscoped readers,
 * platform admins and runs without a signed-in reader are not narrowed, as AccessScope.
 */
class AssetsDataset extends Dataset
{
    public function key(): string
    {
        return 'assets';
    }

    public function label(): string
    {
        return 'Asset register';
    }

    public function category(): string
    {
        return 'Assets & service desk';
    }

    public function permissions(): array
    {
        return ['asset.view'];
    }

    public function fields(): array
    {
        return [
            'asset_tag' => ['label' => 'Tag', 'type' => 'string', 'value' => fn ($a) => $a->asset_tag],
            'name' => ['label' => 'Asset', 'type' => 'string', 'value' => fn ($a) => $a->name],
            'category' => ['label' => 'Category', 'type' => 'string', 'value' => fn ($a) => $a->category?->name],
            'status' => ['label' => 'Status', 'type' => 'string', 'value' => fn ($a) => $a->status],
            'condition' => ['label' => 'Condition', 'type' => 'string', 'value' => fn ($a) => $a->condition],
            'custodian' => ['label' => 'Custodian', 'type' => 'string', 'value' => fn ($a) => $a->custodian?->person?->full_name],
            'location' => ['label' => 'Location', 'type' => 'string', 'value' => fn ($a) => $a->location?->name],
            'purchase_date' => ['label' => 'Purchased on', 'type' => 'date', 'value' => fn ($a) => $a->purchase_date],
            'purchase_cost' => ['label' => 'Purchase cost', 'type' => 'number', 'value' => fn ($a) => $a->purchase_cost === null ? null : (float) $a->purchase_cost],
            'warranty_until' => ['label' => 'Warranty until', 'type' => 'date', 'value' => fn ($a) => $a->warranty_until],
            'count' => ['label' => 'Assets (1 per row)', 'type' => 'number', 'value' => fn ($a) => 1],
        ];
    }

    public function query(): Builder
    {
        $query = Asset::query()->with(['category', 'custodian.person', 'location'])->orderBy('asset_tag');
        $reader = auth()->user();
        if (! $reader instanceof User || AccessScope::suspended() || app(TenantContext::class)->isBypassed()) {
            return $query;
        }
        foreach (app(AccessScopes::class)->for($reader) ?? [] as $dimension => $ids) {
            in_array($dimension, ['company', 'location'], true)
                ? $query->whereIn($query->qualifyColumn("{$dimension}_id"), $ids)
                : $query->whereRaw('1 = 0');
        }

        return $query;
    }
}
