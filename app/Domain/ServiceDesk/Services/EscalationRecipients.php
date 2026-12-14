<?php

namespace App\Domain\ServiceDesk\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\ReportingRelationship;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Organisation\Enums\ActiveStatus;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * HCM programme K (2026-12-14): the people one escalation level names (EscalationLadder), as active users of the bound
 * tenant. The caller passes who may be told about the case (a confidential grievance: its handlers only; a restricted
 * request: people who can open it); everyone else is left out and counted.
 */
final class EscalationRecipients
{
    /** Upper bound on one level's recipients (a role or permission held by very many people). */
    public const MAX = 200;

    /**
     * @param  array{notify?: list<string>, user_ids?: list<int>, role_ids?: list<int>, permission?: ?string}  $level
     * @param  (Closure(User): bool)|null  $allowed
     * @return array{users: Collection<int, User>, skipped: int}
     */
    public function resolve(array $level, ?int $assigneeId, ?Closure $allowed = null): array
    {
        $notify = (array) ($level['notify'] ?? []);
        $ids = collect([
            in_array('assignee', $notify, true) ? $assigneeId : null,
            in_array('assignee_manager', $notify, true) ? $this->managerOf($assigneeId) : null,
            ...(array) ($level['user_ids'] ?? []),
        ]);
        $roles = (array) ($level['role_ids'] ?? []);
        if ($roles !== []) {
            $ids = $ids->merge($this->active()->whereHas('roles', fn (Builder $q) => $q->whereIn('roles.id', $roles)->where('roles.status', ActiveStatus::Active->value))
                ->limit(self::MAX)->pluck('id'));
        }
        if (filled($permission = $level['permission'] ?? null)) {
            $keys = array_values(array_filter([$permission, ((array) config('humiq.permission_splits', []))[$permission] ?? null]));
            $ids = $ids->merge($this->active()->whereHas('roles', fn (Builder $q) => $q->where('roles.status', ActiveStatus::Active->value)->whereHas('permissions', fn (Builder $p) => $p->whereIn('key', $keys)))
                ->limit(self::MAX)->get()->filter(fn (User $u) => $u->hasPermission($permission))->pluck('id'));
        }
        $ids = $ids->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return ['users' => Collection::make(), 'skipped' => 0];
        }
        $users = $this->active()->whereIn('id', $ids->all())->orderBy('id')->limit(self::MAX)->get();
        $kept = $allowed === null ? $users : $users->filter(fn (User $u) => $allowed($u))->values();

        return ['users' => $kept, 'skipped' => $ids->count() - $kept->count()];
    }

    /** The user of the line manager of the handler's employee record (primary reporting effective today), if any. */
    public function managerOf(?int $userId): ?int
    {
        if ($userId === null) {
            return null;
        }
        $employeeId = Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $userId)->value('id');
        $managerId = $employeeId === null ? null : ReportingRelationship::query()->withoutGlobalScope(AccessScope::class)
            ->where('employee_id', $employeeId)->where('is_primary', true)->effectiveOn()
            ->orderByDesc('effective_from')->orderByDesc('id')->value('manager_id');
        $managerUser = $managerId === null ? null : Employee::query()->withoutGlobalScope(AccessScope::class)->whereKey($managerId)->value('user_id');

        return $managerUser === null ? null : (int) $managerUser;
    }

    /** @return Builder<User> */
    private function active(): Builder
    {
        return User::query()->forCurrentTenant()->where('status', UserStatus::Active->value);
    }
}
