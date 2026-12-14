<?php

namespace App\Domain\Career\Services;

use App\Domain\Career\Events\CareerEvent;
use App\Domain\Career\Models\InternalApplication;
use App\Domain\Career\Models\InternalOpening;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Models\Grade;
use App\Domain\Organisation\Models\Location;
use App\Domain\Organisation\Models\OrganisationNode;
use App\Domain\Organisation\Services\OrganisationTree;
use App\Domain\Workforce\Models\Position;
use App\Domain\Workforce\Models\PositionVersion;
use App\Domain\Workforce\Services\ChecksOrganisationScope;
use App\Domain\Workforce\Services\OrganisationDimensions;
use App\Domain\Workforce\Services\PositionOccupancy;
use App\Domain\Workforce\Services\WorkforceAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Internal openings (capability matrix row J): HR (career.openings, within organisation scope) or a hiring manager
 * (career.openings_hire, for a position under them in Workforce, naming themself) publishes a role to current employees.
 * An opening linked to a position takes the position's role and organisation and needs a free seat; one without a
 * position names the role and unit. Draft → open (published) → closed, or cancelled (live applications are then
 * rejected with the reason). Nothing here creates a position, a recruitment record or an employment change.
 */
final class InternalOpenings
{
    use ChecksOrganisationScope;

    /** Position versions that can still be filled (frozen, on hold, abolished and closed positions cannot). */
    private const FILLABLE_POSITION_STATUSES = ['approved', 'planned', 'open'];

    public function __construct(
        private readonly InternalMobilityAccess $access,
        private readonly OrganisationDimensions $dimensions,
        private readonly OrganisationTree $tree,
        private readonly PositionOccupancy $occupancy,
        private readonly WorkforceAccess $workforce,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor, bool $publish = false): InternalOpening
    {
        $attributes = $this->attributes($data, $actor);

        return DB::transaction(function () use ($attributes, $actor, $publish) {
            $opening = InternalOpening::query()->create([...$attributes, 'status' => 'draft', 'created_by' => $actor->id]);

            return $publish ? $this->publish($opening, $actor) : $opening;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function updateDraft(InternalOpening $opening, array $data, User $actor): InternalOpening
    {
        $this->assertManages($actor, $opening);
        $attributes = $this->attributes($data, $actor);

        return DB::transaction(function () use ($opening, $attributes) {
            $locked = $this->lock($opening);
            if ($locked->status !== 'draft') {
                throw new RuntimeException('Only a draft opening is edited.');
            }
            $locked->update($attributes);

            return $locked;
        });
    }

    public function publish(InternalOpening $opening, User $actor): InternalOpening
    {
        $this->assertManages($actor, $opening);

        return DB::transaction(function () use ($opening, $actor) {
            $locked = $this->lock($opening);
            if ($locked->status !== 'draft') {
                throw new RuntimeException('Only a draft opening is published.');
            }
            if ($locked->closes_on->lt(now()->startOfDay())) {
                throw new RuntimeException('The closing date has passed; choose a later one.');
            }
            if ($locked->position_id !== null) {
                $this->assertFillable(Position::query()->withoutGlobalScope(AccessScope::class)->findOrFail($locked->position_id));
            }
            $locked->update(['status' => 'open', 'published_by' => $actor->id, 'published_at' => now(), 'visibility_rules' => $this->visibilityRules($locked->visible_node_ids ?? [], $locked->visibility)]);
            $hiringManager = $locked->hiring_manager_id;
            if ($hiringManager !== null && (int) $this->access->me($actor)?->id !== (int) $hiringManager) {
                CareerEvent::dispatch('career.opening.published', null, $locked, ['title' => $locked->title], [(int) $hiringManager], []);
            }

            return $locked;
        });
    }

    public function extend(InternalOpening $opening, string $closesOn, User $actor): InternalOpening
    {
        $this->assertManages($actor, $opening);
        $date = Carbon::parse($closesOn)->startOfDay();

        return DB::transaction(function () use ($opening, $date) {
            $locked = $this->lock($opening);
            if ($locked->status !== 'open') {
                throw new RuntimeException('Only an open opening gets a new closing date.');
            }
            if ($date->lt(now()->startOfDay()) || $date->lt($locked->opens_on)) {
                throw new RuntimeException('Choose a closing date from today on.');
            }
            $locked->update(['closes_on' => $date->toDateString()]);

            return $locked;
        });
    }

    /** No new applications; those already in are still decided. */
    public function close(InternalOpening $opening, ?string $reason, User $actor): InternalOpening
    {
        $this->assertManages($actor, $opening);

        return DB::transaction(function () use ($opening, $reason, $actor) {
            $locked = $this->lock($opening);
            if ($locked->status !== 'open') {
                throw new RuntimeException('Only an open opening is closed.');
            }
            $locked->withAuditReason($reason)->update(['status' => 'closed', 'closed_by' => $actor->id, 'closed_at' => now(), 'close_reason' => $reason]);

            return $locked;
        });
    }

    /** Called off: every live application is rejected with the reason, and each applicant is told. */
    public function cancel(InternalOpening $opening, string $reason, User $actor): InternalOpening
    {
        $this->assertManages($actor, $opening);
        if (trim($reason) === '') {
            throw new RuntimeException('Say why the opening is cancelled.');
        }

        return DB::transaction(function () use ($opening, $reason, $actor) {
            $locked = $this->lock($opening);
            if (! in_array($locked->status, ['draft', 'open'], true)) {
                throw new RuntimeException('This opening is already closed.');
            }
            $live = InternalApplication::query()->withoutGlobalScope(AccessScope::class)->where('internal_opening_id', $locked->id)
                ->whereIn('status', InternalApplication::LIVE)->lockForUpdate()->get();
            if ($live->contains(fn (InternalApplication $a) => $a->transfer_request_id !== null)) {
                throw new RuntimeException('A transfer was already started from this opening; close it instead.');
            }
            foreach ($live as $application) {
                $application->withAuditReason($reason)->update(['status' => 'rejected', 'status_changed_by' => $actor->id, 'status_changed_at' => now(), 'status_note' => $reason]);
                CareerEvent::dispatch('career.application.status_changed', null, $application, ['title' => $locked->title, 'status' => InternalApplication::STATUSES['rejected']], [(int) $application->employee_id], []);
            }
            $locked->withAuditReason($reason)->update(['status' => 'cancelled', 'closed_by' => $actor->id, 'closed_at' => now(), 'close_reason' => $reason]);

            return $locked;
        });
    }

    /**
     * Positions the user may open to employees: HR sees the open or planned positions in scope (Workforce's own access
     * scope); a hiring manager those under them in Workforce. Only positions with a free seat.
     *
     * @return array<int, string> id => "CODE · title"
     */
    public function positionOptions(User $user): array
    {
        $query = Position::query()->withoutGlobalScope(AccessScope::class)->whereIn('status', self::FILLABLE_POSITION_STATUSES)->orderBy('code');
        if ($user->hasPermission('career.openings')) {
            (new Position)->applyAccessScope($query, $user, app(AccessScopes::class));
        } elseif ($user->hasPermission('career.openings_hire')) {
            $query->whereIn('id', $this->workforce->teamPositionIds($user)->all() ?: [0]);
        } else {
            return [];
        }
        $positions = $query->limit(500)->get();
        $ids = $positions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $taken = $this->occupancy->occupancyFor($ids);
        $seats = $ids === [] ? collect() : PositionVersion::query()->withoutGlobalScope(AccessScope::class)->whereIn('position_id', $ids)->effectiveOn(now())
            ->orderBy('version')->get()->keyBy('position_id')->map(fn (PositionVersion $v) => (int) $v->headcount);

        return $positions->filter(fn (Position $p) => $p->status !== 'open' || (int) ($seats[$p->id] ?? 0) - (int) ($taken->get($p->id)?->seats ?? 0) > 0)
            ->mapWithKeys(fn (Position $p) => [$p->id => "{$p->code} · {$p->title}"])->all();
    }

    /**
     * Validated attributes of an opening: role and organisation from the position (or the role and unit given),
     * eligibility rules, visibility and dates; and the actor's right to publish them.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, User $actor): array
    {
        $position = filled($data['position_id'] ?? null) ? Position::query()->withoutGlobalScope(AccessScope::class)->find((int) $data['position_id']) : null;
        if (filled($data['position_id'] ?? null) && $position === null) {
            throw new RuntimeException('Choose a position from the list.');
        }
        if ($position !== null) {
            $version = $this->assertFillable($position);
            $dimensions = $version->only(InternalOpening::DIMENSIONS);
            $dimensions['organisation_node_id'] = $version->organisation_node_id;
            $designationId = $version->designation_id ?? throw new RuntimeException('That position has no role.');
        } else {
            $designationId = Designation::query()->whereKey($data['designation_id'] ?? 0)->value('id') ?? throw new RuntimeException('Choose the role.');
            $nodeId = filled($data['organisation_node_id'] ?? null) ? (int) $data['organisation_node_id'] : null;
            if ($nodeId !== null && ! OrganisationNode::query()->whereKey($nodeId)->exists()) {
                throw new RuntimeException('Choose an organisation unit from the list.');
            }
            $dimensions = $this->dimensions->forNode($nodeId) + ['organisation_node_id' => $nodeId];
            $dimensions['company_id'] ??= filled($data['company_id'] ?? null) ? (int) $data['company_id'] : null;
            if ($dimensions['company_id'] === null) {
                throw new RuntimeException('Choose the organisation unit (or company) of the opening.');
            }
            if (filled($data['location_id'] ?? null)) {
                $dimensions['location_id'] = Location::query()->whereKey($data['location_id'])->value('id') ?? throw new RuntimeException('Choose a location from the list.');
            }
            $dimensions['grade_id'] = filled($data['grade_id'] ?? null) ? (Grade::query()->whereKey($data['grade_id'])->value('id') ?? throw new RuntimeException('Choose a grade from the list.')) : null;
            $dimensions['designation_id'] = $designationId;
        }

        $hiringManagerId = filled($data['hiring_manager_id'] ?? null) ? (int) $data['hiring_manager_id'] : null;
        if ($actor->hasPermission('career.openings')) {
            $this->assertDimensionsInScope($actor, $dimensions);
        } elseif ($actor->hasPermission('career.openings_hire')) {
            if ($position === null || ! $this->workforce->teamPositionIds($actor)->contains((int) $position->id)) {
                throw new RuntimeException('Hiring managers open positions under them in Workforce.');
            }
            $hiringManagerId = (int) ($this->access->me($actor)?->id ?? throw new RuntimeException('Only an employee can be the hiring manager.'));
        } else {
            throw new RuntimeException('Internal openings are published with '.PermissionName::phrase('career.openings').'.');
        }
        if ($hiringManagerId !== null && ! Employee::query()->withoutGlobalScope(AccessScope::class)->employed()->whereKey($hiringManagerId)->exists()) {
            throw new RuntimeException('The hiring manager must be a current employee.');
        }

        $title = trim((string) ($data['title'] ?? '')) ?: ($position?->title ?? (string) Designation::query()->whereKey($designationId)->value('name'));
        $opensOn = Carbon::parse(filled($data['opens_on'] ?? null) ? $data['opens_on'] : now())->startOfDay();
        $closesOn = filled($data['closes_on'] ?? null) ? Carbon::parse($data['closes_on'])->startOfDay() : throw new RuntimeException('Choose the closing date.');
        if ($closesOn->lt($opensOn)) {
            throw new RuntimeException('An opening cannot close before it opens.');
        }
        $visibility = (string) ($data['visibility'] ?? 'all');
        $nodes = $visibility === 'units' ? array_values(array_unique(array_map('intval', array_filter((array) ($data['visible_node_ids'] ?? []))))) : [];

        return [
            ...$dimensions,
            'position_id' => $position?->id,
            'designation_id' => $designationId,
            'title' => mb_substr($title, 0, 255),
            'description' => filled($data['description'] ?? null) ? (string) $data['description'] : null,
            'hiring_manager_id' => $hiringManagerId,
            'eligibility' => $this->eligibility($data),
            'visibility' => $visibility,
            'visible_node_ids' => $nodes === [] ? null : $nodes,
            'visibility_rules' => $this->visibilityRules($nodes, $visibility),
            'opens_on' => $opensOn->toDateString(),
            'closes_on' => $closesOn->toDateString(),
        ];
    }

    /** @return array{min_tenure_months: ?int, grade_ids: list<int>, exclude_on_notice: bool, exclude_on_improvement_plan: bool, conditions: list<array<string, mixed>>, match: string} */
    private function eligibility(array $data): array
    {
        $source = (array) ($data['eligibility'] ?? $data);
        $minimum = $source['min_tenure_months'] ?? null;
        if ($minimum !== null && $minimum !== '' && (! is_numeric($minimum) || (int) $minimum < 0 || (int) $minimum > 600)) {
            throw new RuntimeException('Minimum service is a number of months from 0 to 600.');
        }
        $grades = array_values(array_unique(array_map('intval', array_filter((array) ($source['grade_ids'] ?? [])))));
        if ($grades !== [] && Grade::query()->whereKey($grades)->count() !== count($grades)) {
            throw new RuntimeException('Choose grades from the list.');
        }
        $fields = (array) config('humiq.rules.fields', []);
        $operators = (array) config('humiq.rules.operators', []);
        $conditions = [];
        foreach ((array) ($source['conditions'] ?? []) as $condition) {
            if (blank($condition['field'] ?? null)) {
                continue;
            }
            if (! array_key_exists($condition['field'], $fields) || ! array_key_exists($condition['operator'] ?? '', $operators)) {
                throw new RuntimeException('A condition uses an unknown field or comparison.');
            }
            $conditions[] = ['field' => (string) $condition['field'], 'operator' => (string) $condition['operator'], 'value' => $condition['value'] ?? null];
        }

        return [
            'min_tenure_months' => $minimum === null || $minimum === '' ? null : (int) $minimum,
            'grade_ids' => $grades,
            'exclude_on_notice' => (bool) ($source['exclude_on_notice'] ?? true),
            'exclude_on_improvement_plan' => (bool) ($source['exclude_on_improvement_plan'] ?? true),
            'conditions' => $conditions,
            'match' => ($source['match'] ?? 'all') === 'any' ? 'any' : 'all',
        ];
    }

    /**
     * The chosen units as [column, id] pairs of the employee position they match on (a unit's own dimension).
     *
     * @param  list<int>  $nodeIds
     * @return list<array{0: string, 1: int}>|null
     */
    private function visibilityRules(array $nodeIds, string $visibility): ?array
    {
        if ($visibility !== 'units') {
            return null;
        }
        if ($nodeIds === []) {
            throw new RuntimeException('Choose the organisation units that see the opening.');
        }
        $nodes = OrganisationNode::query()->whereKey($nodeIds)->get();
        if ($nodes->count() !== count($nodeIds)) {
            throw new RuntimeException('Choose organisation units from the list.');
        }

        return $nodes->map(function (OrganisationNode $node) {
            try {
                $column = $this->tree->typeKeyForClass((string) $node->nodeable_type).'_id';
            } catch (Throwable) {
                throw new RuntimeException('That organisation unit cannot be matched to employees.');
            }
            if (! array_key_exists($column, EmployeePosition::DIMENSIONS)) {
                throw new RuntimeException('That organisation unit cannot be matched to employees.');
            }

            return [$column, (int) $node->nodeable_id];
        })->values()->all();
    }

    /** The position's version today must be fillable, and an open position must have a free seat. */
    private function assertFillable(Position $position): PositionVersion
    {
        $version = $position->versionOn(now()) ?? PositionVersion::query()->withoutGlobalScope(AccessScope::class)->where('position_id', $position->id)->orderByDesc('version')->first();
        if ($version === null || ! in_array($version->status, self::FILLABLE_POSITION_STATUSES, true)) {
            throw new RuntimeException("Position {$position->code} is not open for filling.");
        }
        if ($version->status === 'open' && $this->occupancy->occupancy($position)['remaining_seats'] < 1) {
            throw new RuntimeException("Position {$position->code} has no free seat.");
        }

        return $version;
    }

    private function assertManages(User $actor, InternalOpening $opening): void
    {
        if (! $this->access->mayManage($actor, $opening)) {
            throw new RuntimeException('You do not run this opening.');
        }
    }

    private function lock(InternalOpening $opening): InternalOpening
    {
        $locked = InternalOpening::query()->withoutGlobalScope(AccessScope::class)->lockForUpdate()->findOrFail($opening->id);
        $opening->setRawAttributes($locked->getAttributes(), true);

        return $locked;
    }
}
