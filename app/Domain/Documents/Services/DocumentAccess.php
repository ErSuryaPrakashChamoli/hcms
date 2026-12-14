<?php

namespace App\Domain\Documents\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Restricted document types (documents governance). A document type may be marked restricted with the roles allowed to see
 * its documents (medical, disciplinary, background check). Restriction is decided per document type, the level where every
 * other document rule already lives (employee may view / upload, mandatory, expiry alert, applicability) and that every
 * document points to; a category is only the type's grouping label.
 *
 * Who sees a document of a restricted type:
 * - a reader (document.view, within their access scope) who holds one of the type's roles;
 * - the employee it belongs to (document.own) when the type lets employees view it (employee_can_view, on by default);
 * - nobody else: not other readers, not a platform operator who entered the organisation, not an API key.
 *
 * Enforced twice: RestrictedDocumentScope leaves the other documents out of every EmployeeDocument query a signed-in person
 * or an API key makes (lists, the Employee 360, My profile, search, reports, zips, counts), and EmployeeDocumentPolicy
 * (and the download route, which also covers platform operators) refuses them one by one. Console and queue work without a
 * signed-in person (retention, reminders, imports) is not limited, like the access scope.
 *
 * Answers are kept for the request or job (#[Scoped]); saving a document type forgets them.
 */
#[Scoped]
final class DocumentAccess
{
    /** @var array<int, array<int, array{roles: list<int>, employee: bool}>> tenant id => restricted type id => rule */
    private array $types = [];

    /** @var array<int, list<int>> user id => active role ids */
    private array $roles = [];

    /** @var array<int, list<int>> user id => own employee ids */
    private array $own = [];

    public function __construct(private readonly TenantContext $tenants, private readonly AuditRecorder $audit) {}

    public function forget(): void
    {
        $this->types = $this->roles = $this->own = [];
    }

    /** @return array<int, array{roles: list<int>, employee: bool}> the bound organisation's restricted types */
    public function restrictedTypes(): array
    {
        $tenantId = $this->tenants->id();
        if ($tenantId === null) {
            return [];
        }

        return $this->types[$tenantId] ??= DocumentType::query()->where('access_restricted', true)->get(['id', 'access_role_ids', 'employee_can_view'])
            ->mapWithKeys(fn (DocumentType $type) => [(int) $type->id => [
                'roles' => array_values(array_map('intval', (array) ($type->access_role_ids ?? []))),
                'employee' => (bool) $type->employee_can_view,
            ]])->all();
    }

    public function isRestricted(?int $typeId): bool
    {
        return $typeId !== null && isset($this->restrictedTypes()[$typeId]);
    }

    /** @return list<int> restricted types whose documents $user does not see as a reader (none of the type's roles) */
    public function deniedTypeIds(?User $user): array
    {
        $restricted = $this->restrictedTypes();
        if ($restricted === []) {
            return [];
        }
        $held = $user === null || $user->isPlatformAdmin() ? [] : $this->roleIds($user);

        return array_keys(array_filter($restricted, fn (array $rule) => array_intersect($rule['roles'], $held) === []));
    }

    /** Whether $user is in the type's allowed set (holds one of its roles); true for a type that is not restricted. */
    public function isReaderAllowed(?User $user, ?int $typeId): bool
    {
        return ! $this->isRestricted($typeId) || ! in_array($typeId, $this->deniedTypeIds($user), true);
    }

    /**
     * Whether $user may see this document as far as restriction goes: not restricted, one of its roles, or their own document
     * of a type employees may view. The access scope and the permissions are checked by the policy as before.
     */
    public function allows(?User $user, Model $document): bool
    {
        $typeId = $document->getAttribute('document_type_id');
        $typeId = $typeId === null ? null : (int) $typeId;
        if ($this->isReaderAllowed($user, $typeId)) {
            return true;
        }

        return $user !== null && ($this->restrictedTypes()[$typeId]['employee'] ?? false) && $user->hasPermission('document.own')
            && in_array((int) $document->getAttribute('employee_id'), $this->ownEmployeeIds($user), true);
    }

    /**
     * The recipient filter for a notification about $document (NotificationEngine::fire's $allowed): null when its type
     * is not restricted (everyone a rule names is told, as before); otherwise only people who may open it, so a
     * notification never names a restricted document to someone it is closed to.
     *
     * @return (Closure(User): bool)|null
     */
    public function notificationFilter(Model $document): ?Closure
    {
        $typeId = $document->getAttribute('document_type_id');

        return $this->isRestricted($typeId === null ? null : (int) $typeId) ? fn (User $user): bool => $this->allows($user, $document) : null;
    }

    /** The query form of allows(), applied by RestrictedDocumentScope to every EmployeeDocument query of a signed-in person. */
    public function constrain(Builder $builder, User $user): void
    {
        $denied = $this->deniedTypeIds($user);
        if ($denied === []) {
            return;
        }
        $column = $builder->getModel()->qualifyColumn('document_type_id');
        $restricted = $this->restrictedTypes();
        $ownTypes = $user->hasPermission('document.own') ? array_values(array_filter($denied, fn (int $id) => $restricted[$id]['employee'])) : [];
        $ownEmployees = $ownTypes === [] ? [] : $this->ownEmployeeIds($user);

        $builder->where(function (Builder $q) use ($column, $denied, $ownTypes, $ownEmployees, $builder) {
            $q->whereNull($column)->orWhereNotIn($column, $denied);
            if ($ownTypes !== [] && $ownEmployees !== []) {
                $q->orWhere(fn (Builder $own) => $own->whereIn($column, $ownTypes)->whereIn($builder->getModel()->qualifyColumn('employee_id'), $ownEmployees));
            }
        });
    }

    /** An API key holds no role: it never reads a document of a restricted type. */
    public function constrainForIntegration(Builder $builder): void
    {
        $restricted = array_keys($this->restrictedTypes());
        if ($restricted !== []) {
            $column = $builder->getModel()->qualifyColumn('document_type_id');
            $builder->where(fn (Builder $q) => $q->whereNull($column)->orWhereNotIn($column, $restricted));
        }
    }

    /**
     * An attempt to open a document of a restricted type from outside its allowed set (a signed link someone else made, a
     * zip asked for by id), audited like every document access (module documents, the employee, the purpose).
     */
    public function recordDenied(?User $user, Model $document, string $purpose): void
    {
        $this->audit->record(AuditAction::DocumentAccessDenied, 'documents', $document, reason: 'Restricted document type',
            metadata: ['purpose' => $purpose, 'employee_id' => $document->getAttribute('employee_id'), 'document_type_id' => $document->getAttribute('document_type_id'), 'restricted' => true],
            actor: $user);
    }

    /**
     * Document types that are hidden from $user on $employee's record (Employee 360 folder, type pickers that list documents):
     * the restricted types they are not allowed to read, except on their own record when employees may view the type.
     *
     * @return list<int>
     */
    public function hiddenTypeIdsOn(User $user, Employee $employee): array
    {
        $denied = $this->deniedTypeIds($user);
        if ($denied === [] || ! $user->hasPermission('document.own') || ! in_array((int) $employee->getKey(), $this->ownEmployeeIds($user), true)) {
            return $denied;
        }
        $restricted = $this->restrictedTypes();

        return array_values(array_filter($denied, fn (int $id) => ! $restricted[$id]['employee']));
    }

    /** @return list<int> */
    private function roleIds(User $user): array
    {
        return $this->roles[(int) $user->getKey()] ??= $user->roles()->where('roles.status', ActiveStatus::Active->value)
            ->pluck('roles.id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return list<int> */
    private function ownEmployeeIds(User $user): array
    {
        return $this->own[(int) $user->getKey()] ??= Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $user->getKey())
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
