<?php

namespace App\Domain\Notifications\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Notifications\Support\NotificationUse;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Event -> Rule -> Audience -> Channel -> Template (§47). */
#[Fillable(['tenant_id', 'name', 'event', 'audience', 'channels', 'notification_template_id', 'conditions', 'status'])]
class NotificationRule extends Model
{
    use Auditable, BelongsToTenant;

    /** A rule a live workflow depends on is protected on every path (NotificationUse). */
    protected static function booted(): void
    {
        static::updating(fn (self $rule) => app(NotificationUse::class)->assertRuleChange($rule, $rule->auditReason));
        static::deleting(fn (self $rule) => app(NotificationUse::class)->assertRuleDeletable($rule));
    }

    protected function casts(): array
    {
        return [
            'audience' => 'array',
            'channels' => 'array',
            'conditions' => 'array',
            'status' => ActiveStatus::class,
        ];
    }

    public function auditModule(): string
    {
        return 'notifications';
    }

    public function auditLabel(): string
    {
        return $this->name;
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NotificationTemplate::class, 'notification_template_id');
    }
}
