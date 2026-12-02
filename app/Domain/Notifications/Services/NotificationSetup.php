<?php

namespace App\Domain\Notifications\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use Illuminate\Support\Facades\Gate;

/**
 * F18 (2026-12-02): creating, changing and deleting notification rules and templates. Every call checks the person's own
 * permission again (NotificationPolicy), whatever screen or API it comes from, and lands on the audit trail with its
 * reason. What is in use is protected by the models (NotificationUse).
 */
final class NotificationSetup
{
    /**
     * @template T of NotificationRule|NotificationTemplate
     *
     * @param  class-string<T>  $model
     * @param  array<string, mixed>  $data
     * @return T
     */
    public function create(string $model, array $data, User $actor, ?string $reason = null): NotificationRule|NotificationTemplate
    {
        Gate::forUser($actor)->authorize('create', $model);
        $record = new $model($data);
        $record->withAuditReason($reason)->save();

        return $record;
    }

    /** @param  array<string, mixed>  $data */
    public function update(NotificationRule|NotificationTemplate $record, array $data, User $actor, ?string $reason = null): void
    {
        Gate::forUser($actor)->authorize('update', $record);
        $record->withAuditReason($reason)->update($data);
    }

    public function delete(NotificationRule|NotificationTemplate $record, User $actor, string $reason): void
    {
        Gate::forUser($actor)->authorize('delete', $record);
        $record->withAuditReason($reason)->delete();
    }
}
