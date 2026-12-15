<?php

namespace App\Domain\Assets\Support;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessScopes;
use Illuminate\Database\Eloquent\Builder;

/**
 * Closure D52 (revised): which assets a reader limited by organisation scope reaches. Readers with no limits (no scope
 * rows, no Asset or Workforce data-access groups) are organisation-wide: an administrator grants that by giving the
 * asset right without a scope. A limited reader reaches an asset when either
 *  - it is in the custody of an employee they reach (their scope, and the Asset module's data-access groups), or
 *  - its own owner company and location fit their company and location limits. A limit the register cannot express on
 *    the asset itself (department, grade, a people-based group) reaches assets only through their custodian, so an
 *    asset in stock stays hidden from such a reader (fail closed).
 */
final class AssetReach
{
    private const PLACE_DIMENSIONS = ['company', 'location'];

    public static function apply(Builder $query, User $user, AccessScopes $scopes, string $module): void
    {
        $model = $query->getModel();
        $custodian = $model->qualifyColumn('custodian_id');
        $query->where(function (Builder $reach) use ($user, $scopes, $module, $custodian, $model) {
            $reach->whereIn($custodian, $scopes->employeeKeys($user, $module))
                ->orWhere(fn (Builder $place) => self::byPlace($place, $user, $scopes, $module, fn (string $dimension) => $model->qualifyColumn("{$dimension}_id")));
        });
    }

    /** The asset's own company / location against every limit of the reader; any limit it cannot express closes it. */
    private static function byPlace(Builder $query, User $user, AccessScopes $scopes, string $module, callable $column): void
    {
        foreach ($scopes->for($user) ?? [] as $dimension => $ids) {
            if (! in_array($dimension, self::PLACE_DIMENSIONS, true)) {
                $query->whereRaw('1 = 0');

                return;
            }
            $query->whereIn($column($dimension), $ids);
        }
        foreach ($scopes->layers($user, $module) as $layer) {
            if ($layer['closed']) {
                $query->whereRaw('1 = 0');

                return;
            }
            if (array_key_exists('slice', $layer)) {
                foreach ($layer['slice'] as $dimension => $ids) {
                    if (! in_array($dimension, self::PLACE_DIMENSIONS, true)) {
                        $query->whereRaw('1 = 0');

                        return;
                    }
                    $query->whereIn($column($dimension), $ids);
                }

                continue;
            }
            // A layer of groups: one organisation group on company / location alone is enough (groups within a layer
            // add up); people-based groups and groups on other dimensions reach assets only through custody.
            $query->where(function (Builder $any) use ($layer, $column) {
                $any->whereRaw('1 = 0');
                foreach ($layer['groups'] as $group) {
                    $dimensions = (array) ($group['dimensions'] ?? []);
                    if (($group['basis'] ?? null) === 'employees' || array_diff(array_keys($dimensions), self::PLACE_DIMENSIONS) !== []) {
                        continue;
                    }
                    $any->orWhere(function (Builder $one) use ($dimensions, $column) {
                        $one->whereRaw('1 = 1');
                        foreach ($dimensions as $dimension => $ids) {
                            $one->whereIn($column($dimension), $ids);
                        }
                    });
                }
            });
        }
    }
}
