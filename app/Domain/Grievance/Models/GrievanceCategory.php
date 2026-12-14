<?php

namespace App\Domain\Grievance\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Grievance type (§49): confidentiality, anonymity, which roles handle it (e.g. the Internal Committee for PoSH), SLA.
 * HCM programme K: an optional first-response target (hours) and escalation levels (EscalationLadder).
 */
#[Fillable(['tenant_id', 'name', 'code', 'description', 'is_confidential', 'allow_anonymous', 'handler_role_ids', 'sla_days', 'first_response_hours', 'escalation_levels', 'status'])]
class GrievanceCategory extends Model
{
    use Auditable, BelongsToTenant;

    protected $attributes = ['status' => 'active'];

    protected static function booted(): void
    {
        static::saving(function (self $c): void {
            $c->code = strtoupper(trim((string) $c->code));
            $c->first_response_hours = (int) $c->first_response_hours > 0 ? (int) $c->first_response_hours : null;
            if ($c->isDirty('escalation_levels')) {
                $c->escalation_levels = EscalationLadder::normalise($c->escalation_levels);
            }
        });
    }

    protected function casts(): array
    {
        return ['is_confidential' => 'boolean', 'allow_anonymous' => 'boolean', 'handler_role_ids' => 'array', 'sla_days' => 'integer', 'first_response_hours' => 'integer', 'escalation_levels' => 'array', 'status' => ActiveStatus::class];
    }

    /** @return list<array<string, mixed>>|null the escalation levels, or null when none are set (the daily overdue reminder applies) */
    public function escalationLevels(): ?array
    {
        return $this->escalation_levels ?: null;
    }

    public function auditModule(): string
    {
        return 'grievance';
    }

    public function auditLabel(): string
    {
        return "{$this->name} ({$this->code})";
    }
}
