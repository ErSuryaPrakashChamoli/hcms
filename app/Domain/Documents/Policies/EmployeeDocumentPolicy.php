<?php

namespace App\Domain\Documents\Policies;

use App\Domain\Documents\Models\DocumentShareItem;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Letters\Models\Letter;
use Illuminate\Database\Eloquent\Model;

class EmployeeDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('document.view');
    }

    /**
     * Document readers within scope; Phase 12: employees with document.own open their own documents. Documents governance:
     * a document of a restricted type only for readers holding one of its roles (the employee's own path is unchanged:
     * employee_can_view decides it, as for every type).
     */
    public function view(User $user, Model $model): bool
    {
        return ($user->hasPermission('document.view') && app(AccessScopes::class)->allows($user, $model) && self::readerMaySee($user, $model)) || self::isOwn($user, $model);
    }

    /** Documents governance: a document of a restricted type only for the type's roles. */
    public static function readerMaySee(User $user, Model $model): bool
    {
        $typeId = $model->getAttribute('document_type_id');

        return app(DocumentAccess::class)->isReaderAllowed($user, $typeId === null ? null : (int) $typeId);
    }

    public static function isOwn(User $user, Model $model): bool
    {
        return $user->hasPermission('document.own')
            && Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $user->id)->whereKey($model->getAttribute('employee_id'))->exists()
            && self::visibleToEmployee($model)
            && ! self::ofRevokedLetter($model)
            && ! self::ofUnpublishedShare($model);
    }

    /** HROne parity WO-14 (D-WO5): a shared document that was unpublished is kept for HR but hidden from the employee. */
    private static function ofUnpublishedShare(Model $model): bool
    {
        return $model->getAttribute('status') === 'archived'
            && DocumentShareItem::query()->withoutGlobalScope(AccessScope::class)->where('employee_document_id', $model->getKey())->where('status', 'unpublished')->exists();
    }

    /** HROne parity WO-13 (D-WO5): the document of a revoked letter is kept for HR but hidden from the employee. */
    private static function ofRevokedLetter(Model $model): bool
    {
        return $model->getAttribute('status') === 'archived'
            && Letter::query()->withoutGlobalScope(AccessScope::class)->where('document_id', $model->getKey())->where('status', 'revoked')->exists();
    }

    /** HROne setup parity CA-4: a document type may be kept from the employee ("Employee can view" off). */
    private static function visibleToEmployee(Model $model): bool
    {
        $typeId = $model->getAttribute('document_type_id');
        if ($typeId === null) {
            return true;
        }
        $type = $model->relationLoaded('type') ? $model->getRelation('type') : DocumentType::query()->find($typeId);

        return $type === null || (bool) $type->employee_can_view;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('document.upload');
    }

    public function update(User $user, Model $model): bool
    {
        return $user->hasPermission('document.upload') && self::readerMaySee($user, $model);
    }

    public function verify(User $user, Model $model): bool
    {
        return $user->hasPermission('document.verify') && self::readerMaySee($user, $model);
    }

    /** Documents governance: a document on legal hold is never deleted. */
    public function delete(User $user, Model $model): bool
    {
        return $user->hasPermission('document.delete') && self::readerMaySee($user, $model) && $model->getAttribute('legal_hold_at') === null;
    }

    /** Documents governance: place or release a legal hold (document.legal_hold) on a document the person may see. */
    public function legalHold(User $user, Model $model): bool
    {
        return $user->hasPermission('document.legal_hold') && $this->view($user, $model) && self::readerMaySee($user, $model);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasPermission('document.delete');
    }
}
