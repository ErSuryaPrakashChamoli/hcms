<?php

namespace App\Domain\Career\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use App\Domain\Organisation\Models\OrganisationNode;
use App\Domain\Workforce\Concerns\ScopedByOrganisationDimensions;
use App\Domain\Workforce\Models\Position;
use App\Support\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Capability matrix row J: an internal opening — a role, ideally a free seat of a Workforce position, offered to current
 * employees only (never a recruitment record). Eligibility rules, visibility and the open / close dates are set while it
 * is a draft; once published only its closing date and status change. Organisation columns are copied from the position
 * (or the unit chosen) for organisation scoping. Written only by InternalOpenings; never deleted.
 */
#[Fillable(['tenant_id', 'position_id', 'designation_id', 'title', 'description', 'company_id', 'organisation_node_id', 'business_unit_id', 'division_id', 'department_id', 'team_id', 'location_id', 'grade_id', 'employment_type_id', 'cost_centre_id', 'hiring_manager_id', 'eligibility', 'visibility', 'visible_node_ids', 'visibility_rules', 'opens_on', 'closes_on', 'status', 'created_by', 'published_by', 'published_at', 'closed_by', 'closed_at', 'close_reason', 'lock_version'])]
class InternalOpening extends Model
{
    use Auditable, BelongsToTenant, ScopedByOrganisationDimensions;

    public const STATUSES = ['draft' => 'Draft', 'open' => 'Open', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

    public const TRANSITIONS = ['draft' => ['open', 'cancelled'], 'open' => ['closed', 'cancelled'], 'closed' => [], 'cancelled' => []];

    public const VISIBILITY = ['all' => 'All employees', 'units' => 'Chosen organisation units'];

    /** The organisation columns copied from the position or unit (also what a selection's transfer request may change). */
    public const DIMENSIONS = ['company_id', 'business_unit_id', 'division_id', 'department_id', 'team_id', 'location_id', 'designation_id', 'grade_id', 'employment_type_id', 'cost_centre_id'];

    /** What may still change once an opening has left draft. */
    private const LIVE_CHANGES = ['status', 'closes_on', 'published_by', 'published_at', 'closed_by', 'closed_at', 'close_reason', 'visibility_rules', 'lock_version', 'updated_at'];

    protected $attributes = ['status' => 'draft', 'visibility' => 'all'];

    protected static function booted(): void
    {
        static::saving(function (self $o) {
            if (! array_key_exists((string) $o->visibility, self::VISIBILITY)) {
                throw new \RuntimeException('Choose who sees the opening.');
            }
            if ($o->visibility === 'units' && empty($o->visible_node_ids)) {
                throw new \RuntimeException('Choose the organisation units that see the opening.');
            }
            if ($o->opens_on && $o->closes_on && $o->closes_on->lt($o->opens_on)) {
                throw new \RuntimeException('An opening cannot close before it opens.');
            }
        });
        static::updating(function (self $o) {
            $from = (string) $o->getRawOriginal('status');
            if ($o->isDirty('status') && ! in_array($o->status, self::TRANSITIONS[$from] ?? [], true)) {
                throw new \RuntimeException("An internal opening cannot move from {$from} to {$o->status}.");
            }
            if ($from !== 'draft' && array_diff(array_keys($o->getDirty()), self::LIVE_CHANGES) !== []) {
                throw new \RuntimeException('A published opening keeps its role, rules and visibility; cancel it and publish another.');
            }
            if (in_array($from, ['closed', 'cancelled'], true)) {
                throw new \RuntimeException('This opening is closed and read-only.');
            }
            if (! $o->isDirty('lock_version')) {
                $o->lock_version = (int) $o->getRawOriginal('lock_version') + 1;
            }
        });
        static::deleting(fn () => throw new \RuntimeException('Internal openings are closed or cancelled, never deleted.'));
    }

    protected function casts(): array
    {
        return [
            'eligibility' => 'array', 'visible_node_ids' => 'array', 'visibility_rules' => 'array',
            'opens_on' => 'date', 'closes_on' => 'date', 'published_at' => 'datetime', 'closed_at' => 'datetime', 'lock_version' => 'integer',
        ];
    }

    public function auditModule(): string
    {
        return 'career';
    }

    public function auditLabel(): string
    {
        return 'Internal opening: '.$this->title;
    }

    /** Open, and today (or $on) within its dates. */
    public function takesApplicationsOn(CarbonInterface|string|null $on = null): bool
    {
        $day = Carbon::parse($on ?? now())->startOfDay();

        return $this->status === 'open' && $this->opens_on !== null && $this->closes_on !== null
            && $this->opens_on->lte($day) && $this->closes_on->gte($day);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function organisationNode(): BelongsTo
    {
        return $this->belongsTo(OrganisationNode::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    public function hiringManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'hiring_manager_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(InternalApplication::class);
    }
}
