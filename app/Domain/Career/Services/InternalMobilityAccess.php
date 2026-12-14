<?php

namespace App\Domain\Career\Services;

use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Performance\Services\PerformanceRelationships;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may run an internal opening and who may see an application (capability matrix row J). An application is
 * confidential:
 * - the employee who applied;
 * - HR with career.openings, for openings inside their organisation scope;
 * - the opening's hiring manager, with career.openings_hire;
 * - the applicant's manager (configured relationship types, career.team) only while the organisation setting
 *   career.internal_openings.manager_informed is on AND it was on when the employee applied (manager_informed).
 * Nobody else — not the directory, not other managers, not analytics below the suppression threshold. Nobody decides
 * their own application.
 */
final class InternalMobilityAccess
{
    public const SETTING_MANAGER_INFORMED = 'career.internal_openings.manager_informed';

    public function __construct(
        private readonly PerformanceRelationships $relationships,
        private readonly AccessScopes $scopes,
        private readonly SettingsRepository $settings,
    ) {}

    public function me(User $user): ?Employee
    {
        return $this->relationships->forUser($user);
    }

    /** Organisation setting (default on): the applicant's manager is told of an application and may see it. */
    public function managerInformed(): bool
    {
        return in_array($this->settings->get(self::SETTING_MANAGER_INFORMED), [true, 1, '1'], true);
    }

    /** HR: career.openings, the opening inside the organisation scope. */
    public function administers(User $user, InternalOpening $opening): bool
    {
        return $user->hasPermission('career.openings') && $this->scopes->allows($user, $opening);
    }

    /** The hiring manager named on the opening, with career.openings_hire. */
    public function hires(User $user, InternalOpening $opening): bool
    {
        return $user->hasPermission('career.openings_hire') && $opening->hiring_manager_id !== null
            && (int) $this->me($user)?->id === (int) $opening->hiring_manager_id;
    }

    public function mayManage(User $user, InternalOpening $opening): bool
    {
        return $this->administers($user, $opening) || $this->hires($user, $opening);
    }

    /** Openings the user runs (HR within scope, or as the named hiring manager). */
    public function managedOpenings(User $user): Builder
    {
        $query = InternalOpening::query()->withoutGlobalScope(AccessScope::class);
        $me = $this->me($user);

        return $query->where(function (Builder $w) use ($user, $me) {
            $w->whereRaw('1 = 0');
            if ($user->hasPermission('career.openings')) {
                $inScope = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->select('internal_openings.id');
                (new InternalOpening)->applyAccessScope($inScope, $user, $this->scopes);
                $w->orWhereIn('internal_openings.id', $inScope);
            }
            if ($me !== null && $user->hasPermission('career.openings_hire')) {
                $w->orWhere('internal_openings.hiring_manager_id', $me->id);
            }
        });
    }

    /** Every application the user may see, and no other. */
    public function visibleApplications(User $user): Builder
    {
        $me = $this->me($user);
        $managed = $this->managedOpenings($user)->select('internal_openings.id');
        $reports = $me !== null && $user->hasPermission('career.team') && $this->managerInformed() ? $this->relationships->reportIds($me)->all() : [];

        return InternalApplication::query()->withoutGlobalScope(AccessScope::class)->where(function (Builder $w) use ($me, $managed, $reports, $user) {
            $w->whereRaw('1 = 0');
            if ($me !== null) {
                $w->orWhere('internal_applications.employee_id', $me->id);
            }
            if ($user->hasPermission('career.openings') || $user->hasPermission('career.openings_hire')) {
                $w->orWhereIn('internal_applications.internal_opening_id', $managed);
            }
            if ($reports !== []) {
                $w->orWhere(fn (Builder $m) => $m->where('internal_applications.manager_informed', true)->whereIn('internal_applications.employee_id', $reports));
            }
        });
    }

    public function mayView(User $user, InternalApplication $application): bool
    {
        return $this->visibleApplications($user)->whereKey($application->getKey())->exists();
    }

    /** Moves an application on: whoever runs its opening, never the applicant. */
    public function mayDecide(User $user, InternalApplication $application): bool
    {
        $opening = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->find($application->internal_opening_id);

        return $opening !== null && (int) $this->me($user)?->id !== (int) $application->employee_id && $this->mayManage($user, $opening);
    }

    /**
     * The employee's managers today, through the relationship types PerformanceRelationships is configured with (mentors,
     * buddies and project leads only when configured).
     *
     * @return list<int> employee ids
     */
    public function managersOf(int $employeeId): array
    {
        return ReportingRelationship::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employeeId)
            ->whereIn('type', $this->relationships->managerTypes())->currentlyEffective()
            ->pluck('manager_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
