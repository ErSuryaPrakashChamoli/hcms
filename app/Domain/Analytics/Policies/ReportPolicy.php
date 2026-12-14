<?php

namespace App\Domain\Analytics\Policies;

use App\Domain\Analytics\Models\ReportSchedule;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Reports and their schedules (a schedule is judged by its report: schedules carry no owner of their own). Changing a
 * schedule also needs the export right, because a schedule delivers a CSV to its recipients (HCM programme D16).
 */
class ReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('analytics.reports') || $user->hasPermission('analytics.manage') || $user->hasPermission('analytics.view');
    }

    public function view(User $user, Model $model): bool
    {
        $report = $this->report($model);

        return $user->hasPermission('analytics.manage') || ($report !== null && ($report->getAttribute('owner_id') === $user->id || ($report->getAttribute('is_shared') && $this->viewAny($user))));
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('analytics.reports') || $user->hasPermission('analytics.manage');
    }

    public function update(User $user, Model $model): bool
    {
        if ($user->hasPermission('analytics.manage')) {
            return true;
        }
        $owns = $this->report($model)?->getAttribute('owner_id') === $user->id && $user->hasPermission('analytics.reports');

        return $model instanceof ReportSchedule ? $owns && $user->hasPermission('analytics.export') : $owns;
    }

    /** Deleting a schedule only narrows what leaves HumIQ: the report's owner may, even without the export right. */
    public function delete(User $user, Model $model): bool
    {
        return $user->hasPermission('analytics.manage') || ($this->report($model)?->getAttribute('owner_id') === $user->id && $user->hasPermission('analytics.reports'));
    }

    private function report(Model $model): ?Model
    {
        return $model instanceof ReportSchedule ? $model->loadMissing('report')->report : $model;
    }
}
