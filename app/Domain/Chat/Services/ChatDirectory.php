<?php

namespace App\Domain\Chat\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Enums\UserKind;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Models\Department;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finding a colleague to message or call. Anyone finds anyone in the organisation, whatever their data access, so this is
 * the one place that looks past the access scope, and it gives away nothing but the name, the employee code and the
 * manager's name: never the e-mail address or phone number (not even by searching for one).
 */
final class ChatDirectory
{
    public const LIMIT = 20;

    public function __construct(private readonly TenantContext $tenants) {}

    /** @return list<array{id: ?int, name: string, code: ?string, manager: ?string}> id is null for someone who cannot sign in yet */
    public function search(User $me, string $term, bool $formerToo = false): array
    {
        $words = array_values(array_filter(preg_split('/\s+/', trim($term)) ?: [], fn (string $w) => $w !== ''));
        if ($words === []) {
            return [];
        }
        $like = fn (string $value): string => addcslashes($value, '%_\\').'%';

        return AccessScope::withoutScoping(fn () => $this->employees($formerToo)
            ->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $me->getKey()))
            ->where(fn (Builder $q) => $q
                ->whereHas('person', function (Builder $person) use ($words, $like) {
                    foreach ($words as $word) {
                        $person->where(fn (Builder $name) => $name->where('first_name', 'like', $like($word))
                            ->orWhere('last_name', 'like', $like($word))->orWhere('preferred_name', 'like', $like($word)));
                    }
                })
                ->orWhere('employee_code', 'like', $like(trim($term))))
            ->orderBy('employee_code')->limit(self::LIMIT)->get()
            ->map(fn (Employee $e) => $this->card($e, $formerToo || $this->canSignIn($e->user) ? ($e->user_id === null ? null : (int) $e->user_id) : null))->values()->all());
    }

    /** @return list<array{id: int, name: string, people: int}> departments with colleagues who can be reached; id 0 is everyone */
    public function teams(User $me): array
    {
        return AccessScope::withoutScoping(function () use ($me) {
            $people = $this->reachableEmployees($me)->setEagerLoads([])->with('currentPosition')->get();
            $counts = $people->countBy(fn (Employee $e) => (int) $e->currentPosition?->department_id)->forget(0);
            $names = Department::query()->whereKey($counts->keys())->orderBy('name')->pluck('name', 'id');

            return [['id' => 0, 'name' => 'Everyone', 'people' => $people->count()],
                ...$names->map(fn ($name, $id) => ['id' => (int) $id, 'name' => (string) $name, 'people' => (int) $counts[$id]])->values()->all()];
        });
    }

    /** @return list<array{id: ?int, name: string, code: ?string, manager: ?string}> */
    public function team(User $me, int $departmentId): array
    {
        return AccessScope::withoutScoping(fn () => $this->reachableEmployees($me)
            ->when($departmentId !== 0, fn (Builder $q) => $q->whereHas('currentPosition', fn (Builder $p) => $p->where('department_id', $departmentId)))
            ->orderBy('employee_code')->limit((int) config('humiq.chat.group_max') - 1)->get()
            ->map(fn (Employee $e) => $this->card($e, (int) $e->user_id))->values()->all());
    }

    /**
     * The people behind these accounts, as conversations and calls name them.
     *
     * @param  iterable<int>  $userIds
     * @return array<int, array{id: ?int, name: string, code: ?string, manager: ?string}>
     */
    public function people(iterable $userIds): array
    {
        $ids = Collection::make($userIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $cards = AccessScope::withoutScoping(fn () => $this->withNames(Employee::query())->whereIn('user_id', $ids)->get())
            ->mapWithKeys(fn (Employee $e) => [(int) $e->user_id => $this->card($e, (int) $e->user_id)])->all();
        $rest = $ids->reject(fn (int $id) => isset($cards[$id]));
        foreach ($rest->isEmpty() ? [] : User::query()->where('tenant_id', $this->tenants->id())->whereKey($rest)->get(['id', 'name']) as $user) {
            $cards[(int) $user->id] = ['id' => (int) $user->id, 'name' => (string) $user->name, 'code' => null, 'manager' => null];
        }

        return $cards;
    }

    /**
     * Those of these accounts who can be messaged and called now.
     *
     * @param  iterable<int>  $userIds
     * @return list<int>
     */
    public function reachable(iterable $userIds): array
    {
        $ids = Collection::make($userIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }
        // Someone with an employee record must work here now; an administrator without one is reachable too.
        $gone = AccessScope::withoutScoping(fn () => Employee::query()->whereIn('user_id', $ids)->whereNotIn('lifecycle_state', self::employedStates())->pluck('user_id'));

        return User::query()->where('tenant_id', $this->tenants->id())->whereKey($ids->diff($gone))->where('status', UserStatus::Active->value)
            ->where('kind', UserKind::Standard->value)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return Builder<Employee> */
    private function employees(bool $formerToo): Builder
    {
        return $this->withNames(Employee::query())->with('user:id,status,tenant_id')
            ->when(! $formerToo, fn (Builder $q) => $q->whereIn('lifecycle_state', self::employedStates()));
    }

    /** @return Builder<Employee> */
    private function reachableEmployees(User $me): Builder
    {
        return $this->employees(false)->where('user_id', '!=', $me->getKey())
            ->whereHas('user', fn (Builder $q) => $q->where('status', UserStatus::Active->value)->where('kind', UserKind::Standard->value));
    }

    /** @return list<string> */
    private static function employedStates(): array
    {
        return array_values(array_map(fn (LifecycleState $s) => $s->value, array_filter(LifecycleState::cases(), fn (LifecycleState $s) => $s->isEmployed())));
    }

    /**
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    private function withNames(Builder $query): Builder
    {
        return $query->with(['person', 'currentManager.manager.person']);
    }

    /** @return array{id: ?int, name: string, code: ?string, manager: ?string} */
    private function card(Employee $employee, ?int $userId): array
    {
        return ['id' => $userId, 'name' => (string) $employee->person?->display_name, 'code' => $employee->employee_code,
            'manager' => $employee->currentManager?->manager?->person?->display_name];
    }

    private function canSignIn(?User $user): bool
    {
        return $user !== null && $user->isActive();
    }
}
