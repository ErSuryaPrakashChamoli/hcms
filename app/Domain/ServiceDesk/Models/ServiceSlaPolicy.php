<?php

namespace App\Domain\ServiceDesk\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Identity\Models\Role;
use App\Domain\ServiceDesk\Support\EscalationLadder;
use App\Support\EffectiveDating\HasEffectiveDates;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Phase 12: an effective-dated SLA policy — per-priority first-response and resolution targets
 * (hours), business or calendar hours, the approaching-SLA warning threshold, escalation role /
 * repeat / maximum level, and optional overrides of the pause statuses and service hours.
 *
 * A request snapshots its due times when it is raised; a policy in use by an approved service version
 * is not edited (a change is a new policy row from a later date), so no open case is rewritten.
 */
#[Fillable(['tenant_id', 'code', 'name', 'calendar', 'targets', 'warn_percent', 'escalation_role_id', 'escalation_repeat_hours', 'max_escalation_level', 'escalation_levels', 'pause_statuses', 'business_hours', 'effective_from', 'effective_to', 'status'])]
class ServiceSlaPolicy extends Model
{
    use Auditable, BelongsToTenant, HasEffectiveDates;

    public const CONTENT = ['code', 'calendar', 'targets', 'warn_percent', 'escalation_role_id', 'escalation_repeat_hours', 'max_escalation_level', 'escalation_levels', 'pause_statuses', 'business_hours', 'effective_from'];

    protected $attributes = ['calendar' => 'business', 'warn_percent' => 75, 'escalation_repeat_hours' => 24, 'max_escalation_level' => 3, 'status' => 'active'];

    protected static function booted(): void
    {
        static::saving(function (self $policy): void {
            $policy->code = strtoupper(trim((string) $policy->code));
            if (! in_array($policy->calendar, ['business', 'calendar'], true)) {
                throw new RuntimeException('An SLA policy counts business or calendar hours.');
            }
            foreach ((array) $policy->targets as $priority => $target) {
                if (! array_key_exists($priority, config('humiq.servicedesk.priorities')) || (float) ($target['resolution_hours'] ?? 0) <= 0) {
                    throw new RuntimeException("SLA target for [{$priority}] needs a known priority and positive resolution hours.");
                }
            }
            // HCM programme K: escalation levels (EscalationLadder); blank keeps the role / repeat / maximum escalation.
            if ($policy->isDirty('escalation_levels')) {
                $policy->escalation_levels = EscalationLadder::normalise($policy->escalation_levels);
            }
            $hours = self::serviceHours($policy->business_hours);
            if ($hours !== $policy->business_hours) {
                $policy->business_hours = $hours;
            }
        });
        static::updating(function (self $policy): void {
            $content = array_intersect(array_keys($policy->getDirty()), self::CONTENT);
            if ($content !== [] && ServiceDefinitionVersion::query()->where('sla_policy_id', $policy->id)->whereIn('status', [...ServiceDefinitionVersion::APPROVED, 'pending_approval'])->exists()) {
                throw new RuntimeException('This SLA policy is used by an approved service version; create a new policy from a later date ('.implode(', ', $content).').');
            }
        });
    }

    protected function casts(): array
    {
        return ['targets' => 'array', 'escalation_levels' => 'array', 'pause_statuses' => 'array', 'business_hours' => 'array', 'warn_percent' => 'integer', 'escalation_repeat_hours' => 'integer', 'max_escalation_level' => 'integer', 'effective_from' => 'date', 'effective_to' => 'date'];
    }

    public function auditModule(): string
    {
        return 'servicedesk';
    }

    public function auditLabel(): string
    {
        return "SLA {$this->name} ({$this->code})";
    }

    public function escalationRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'escalation_role_id');
    }

    /** @return list<array<string, mixed>>|null HCM programme K: the escalation levels, or null (role / repeat / maximum escalation) */
    public function escalationLevels(): ?array
    {
        return $this->escalation_levels ?: null;
    }

    /** @return array{first_response_hours: float, resolution_hours: float} */
    public function targetFor(string $priority): array
    {
        $targets = (array) $this->targets;
        $target = $targets[$priority] ?? $targets['normal'] ?? reset($targets) ?: ['first_response_hours' => 8, 'resolution_hours' => 24];

        return ['first_response_hours' => (float) ($target['first_response_hours'] ?? 0), 'resolution_hours' => (float) $target['resolution_hours']];
    }

    /**
     * HROne setup parity HD-B: the policy's own service days and working hours (the resolver's weekly offs and hours).
     * Blank means the organisation default (humiq.servicedesk.business_hours); otherwise at least one ISO weekday
     * (1 = Monday … 7 = Sunday) and an end after the start, kept as {days, start, end}.
     *
     * @return array{days: list<int>, start: string, end: string}|null
     */
    public static function serviceHours(mixed $hours): ?array
    {
        $hours = (array) ($hours ?? []);
        $days = array_values(array_unique(array_map('intval', array_filter((array) ($hours['days'] ?? []), fn ($d) => $d !== null && $d !== ''))));
        $start = filled($hours['start'] ?? null) ? substr((string) $hours['start'], 0, 5) : null;
        $end = filled($hours['end'] ?? null) ? substr((string) $hours['end'], 0, 5) : null;
        if ($days === [] && $start === null && $end === null) {
            return null;
        }
        sort($days);
        $default = (array) config('humiq.servicedesk.business_hours');
        $start ??= (string) ($default['start'] ?? '09:00');
        $end ??= (string) ($default['end'] ?? '18:00');
        if ($days === [] || array_diff($days, [1, 2, 3, 4, 5, 6, 7]) !== []) {
            throw new RuntimeException('Service hours need at least one working day (Monday to Sunday).');
        }
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) || $end <= $start) {
            throw new RuntimeException('Service hours need a start and an end time (HH:MM), the end after the start.');
        }

        return ['days' => $days, 'start' => $start, 'end' => $end];
    }

    /** @return list<string> */
    public function pauseStatuses(): array
    {
        return $this->pause_statuses ?: config('humiq.servicedesk.sla_pause_statuses', []);
    }
}
