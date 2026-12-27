<?php

namespace App\Domain\People\Models;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Domain\Notifications\Contracts\MailAction;
use App\Domain\Notifications\Contracts\MailEnvelope;
use App\Domain\Notifications\Contracts\MailView;
use App\Domain\Notifications\Models\NotificationDelivery;
use App\Domain\People\Services\Occasions;
use App\Filament\Pages\Birthdays;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's occasion on one day (Occasions). The row is the system's own bookkeeping — what is to be greeted and
 * announced, and when that was done — so it is not audited; the change behind it (promotion, confirmation, pay) is.
 * `greeted_at`: handled by the daily run; colleagues see the occasion from then on, never before the person does.
 */
#[Fillable(['tenant_id', 'employee_id', 'kind', 'occurs_on', 'subject_type', 'subject_id', 'context', 'greeted_at', 'announced_at', 'cheered_at'])]
class Occasion extends Model implements MailAction, MailEnvelope, MailView
{
    use BelongsToTenant, ScopedByEmployee;

    protected function casts(): array
    {
        return ['occurs_on' => 'date', 'context' => 'array', 'greeted_at' => 'datetime', 'announced_at' => 'datetime', 'cheered_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(OccasionReaction::class);
    }

    /** What a wish on this occasion is kept under: 0 for the yearly ones, else the day it fell on. */
    public function occurrence(): int
    {
        return in_array($this->kind, Occasions::EVENTS, true) ? $this->occurs_on->month * 100 + $this->occurs_on->day : 0;
    }

    public function mailAddresses(NotificationDelivery $delivery): array
    {
        return ['to' => [], 'cc' => [], 'bcc' => []];
    }

    public function mailAttachments(NotificationDelivery $delivery): array
    {
        return [];
    }

    public function mailView(NotificationDelivery $delivery): array
    {
        return ['view' => 'mail.occasion', 'data' => ['emoji' => Occasions::KINDS[$this->kind]['emoji'], 'heading' => $delivery->subject]];
    }

    public function mailAction(NotificationDelivery $delivery): ?array
    {
        return in_array($this->kind, Occasions::PRIVATE, true) ? null : ['label' => 'See your wishes', 'url' => Birthdays::getUrl(panel: 'admin')];
    }
}
