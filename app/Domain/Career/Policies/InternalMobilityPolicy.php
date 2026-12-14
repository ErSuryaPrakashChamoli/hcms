<?php

namespace App\Domain\Career\Policies;

use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Career\Services\InternalMobilityAccess;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Internal openings and applications (capability matrix row J). Openings are run by career.openings within organisation
 * scope or by their hiring manager (career.openings_hire); applications are seen only as InternalMobilityAccess allows.
 * Writes go through InternalOpenings / InternalApplications, which re-check the same rules. Nothing is ever deleted.
 */
class InternalMobilityPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('career.openings') || $user->hasPermission('career.openings_hire') || $user->hasPermission('career.self') || $user->hasPermission('career.team');
    }

    public function view(User $user, Model $model): bool
    {
        $access = app(InternalMobilityAccess::class);

        return match (true) {
            $model instanceof InternalOpening => $access->mayManage($user, $model),
            $model instanceof InternalApplication => $access->mayView($user, $model),
            default => false,
        };
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('career.openings') || $user->hasPermission('career.openings_hire');
    }

    public function update(User $user, Model $model): bool
    {
        $access = app(InternalMobilityAccess::class);

        return match (true) {
            $model instanceof InternalOpening => $access->mayManage($user, $model),
            $model instanceof InternalApplication => $access->mayDecide($user, $model),
            default => false,
        };
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
