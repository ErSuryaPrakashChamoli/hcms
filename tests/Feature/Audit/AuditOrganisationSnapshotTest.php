<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Services\AuditIntegrityVerifier;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Audit\Services\ChangeIntelligence;
use App\Domain\Audit\Support\AuditChainKey;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Employment\Actions\TransferEmployeeAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Location;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Closure (K14 / D48 revised): every audit event keeps the organisation it belonged to when it was written, sealed into
| its hash. Events written before that (no organisation kept) verify exactly as before, and the change history's
| department / company filters read the organisation at the time, falling back to the people there now for older events.
*/

beforeEach(function () {
    $this->travelTo('2026-09-01 09:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);

    $this->alpha = Company::factory()->create(['name' => 'Alpha Ltd']);
    $this->pune = Location::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Pune']);
    $this->ops = Department::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Operations']);
    $this->sales = Department::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Sales']);
    $this->asha = app(HireEmployeeAction::class)->handle(['first_name' => 'Asha', 'last_name' => 'Test'], ['joining_date' => '2025-01-01'],
        ['company_id' => $this->alpha->id, 'location_id' => $this->pune->id, 'department_id' => $this->ops->id]);
});

/** The newest event of an entity, read past the tenant scope. */
function latestEventOf(object $entity): AuditEvent
{
    return app(TenantContext::class)->bypass(fn () => AuditEvent::query()->where('entity_type', $entity::class)->where('entity_id', (string) $entity->getKey())->orderByDesc('id')->firstOrFail());
}

/**
 * An event written the way the recorder wrote them before the organisation was kept: no org_* values, hash over the old
 * payload, chained onto the tenant's head.
 */
function legacyEventOn(Employee $employee, string $reason): AuditEvent
{
    $tenantId = (int) test()->tenant->id;
    $head = DB::table('audit_events')->where('tenant_id', $tenantId)->orderByDesc('id')->first(['id', 'hash']);
    $attributes = ['id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'actor_id' => test()->admin->id, 'action' => AuditAction::Update->value, 'module' => 'employment',
        'entity_type' => Employee::class, 'entity_id' => (string) $employee->id, 'occurred_at' => now()->format('Y-m-d H:i:s.u'), 'source' => 'console', 'request_id' => null,
        'reason' => $reason, 'approval_reference' => null, 'effective_date' => null, 'metadata' => null, 'operation_id' => null];
    $scheme = AuditChainKey::scheme();
    $hash = AuditEvent::computeHash($head?->hash, AuditEvent::canonicalPayload($attributes, []), $scheme);
    DB::table('audit_events')->insert($attributes + ['actor_name' => test()->admin->name, 'entity_label' => 'Asha Test', 'previous_hash' => $head?->hash,
        'hash' => $hash, 'hash_scheme' => $scheme, 'created_at' => now()]);

    return app(TenantContext::class)->bypass(fn () => AuditEvent::query()->findOrFail($attributes['id']));
}

/** @return list<string> the reasons of the employment events the change history lists for these filters */
function changeReasons(array $filters): array
{
    return app(ChangeIntelligence::class)->query(test()->admin, $filters)->where('entity_type', Employee::class)->whereNotNull('reason')
        ->reorder('id')->pluck('reason')->all();
}

it('keeps the organisation of an employee\'s change as it was, sealed into the hash', function () {
    $this->asha->forceFill(['work_phone' => '9000000045'])->withAuditReason('In Operations')->save();
    $event = latestEventOf($this->asha);

    expect($event->org_recorded)->toBeTrue()
        ->and([(int) $event->org_company_id, (int) $event->org_department_id, (int) $event->org_location_id])->toBe([$this->alpha->id, $this->ops->id, $this->pune->id])
        ->and(app(AuditIntegrityVerifier::class)->verify($this->tenant->id)['valid'])->toBeTrue()
        ->and(app(ChangeIntelligence::class)->describe($event, $this->admin)['organisation'])->toBe('Alpha Ltd · Operations · Pune');

    // Moving the event to another department without the key breaks the chain.
    DB::table('audit_events')->where('id', $event->id)->update(['org_department_id' => $this->sales->id]);
    expect(app(AuditIntegrityVerifier::class)->verify($this->tenant->id)['valid'])->toBeFalse();
});

it('records the organisation unit itself, a record\'s own organisation, and none for settings', function () {
    $department = Department::factory()->create(['company_id' => $this->alpha->id, 'name' => 'Finance']);
    $event = latestEventOf($department);
    expect([(int) $event->org_company_id, (int) $event->org_department_id, $event->org_location_id])->toBe([$this->alpha->id, $department->id, null]);

    $position = app(TransferEmployeeAction::class)->handle($this->asha, ['department_id' => $this->sales->id], '2026-09-01', null, 'To Sales');
    $event = latestEventOf($position);
    expect((int) $event->org_department_id)->toBe($this->sales->id);

    $setting = app(AuditRecorder::class)->record(AuditAction::Update, 'settings', null, [], 'A tenant setting');
    expect($setting->org_recorded)->toBeTrue()->and([$setting->org_company_id, $setting->org_department_id, $setting->org_location_id])->toBe([null, null, null])
        ->and(app(AuditIntegrityVerifier::class)->verify($this->tenant->id)['valid'])->toBeTrue();
});

it('verifies a chain where older events have no organisation and newer ones do', function () {
    $legacy = legacyEventOn($this->asha, 'Before the organisation was kept');
    $this->asha->forceFill(['work_phone' => '9000000060'])->withAuditReason('After')->save();

    expect($legacy->org_recorded)->toBeNull()->and(latestEventOf($this->asha)->org_recorded)->toBeTrue()
        ->and(app(AuditIntegrityVerifier::class)->verify($this->tenant->id))->toMatchArray(['valid' => true]);
    expect($legacy->recomputeHash())->toBe($legacy->hash);
});

it('filters the change history by the department at the time, older events by the department now', function () {
    $this->asha->forceFill(['work_phone' => '9000000045'])->withAuditReason('While in Operations')->save();
    $legacy = legacyEventOn($this->asha, 'Older event');

    $this->travelTo('2026-09-10 09:00:00');
    app(TransferEmployeeAction::class)->handle($this->asha, ['department_id' => $this->sales->id], '2026-09-10', null, 'Moved');
    $this->asha->refresh()->forceFill(['work_phone' => '9000000030'])->withAuditReason('While in Sales')->save();

    expect(changeReasons(['department_id' => $this->ops->id]))->toBe(['While in Operations'])
        // The transfer's own event on the employee is written once they are in Sales.
        ->and(changeReasons(['department_id' => $this->sales->id]))->toBe(['Older event', 'Moved', 'While in Sales'])
        ->and(changeReasons(['company_id' => $this->alpha->id]))->toBe(['While in Operations', 'Older event', 'Moved', 'While in Sales'])
        ->and($legacy->refresh()->org_recorded)->toBeNull();
});
