<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Services\AuditRecorder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Schema;

/*
| Acceptance closure (MariaDB staging rollback rehearsal): `migrate:rollback --step=21` after the release had written
| events dropped hash_scheme and the org_* columns, and the chain then read as broken at the first event the release
| wrote. Those two migrations now refuse to roll back once events depend on their columns; nothing is dropped.
*/

beforeEach(function () {
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
});

function auditMigration(string $name): object
{
    return require database_path("migrations/{$name}.php");
}

it('refuses to drop the hash scheme or the sealed organisation once events depend on them', function () {
    $event = app(AuditRecorder::class)->record(AuditAction::Update, 'settings', null, [], 'Rollback guard');
    $stored = app(TenantContext::class)->bypass(fn () => AuditEvent::query()->findOrFail($event->id));
    expect($stored->hash_scheme)->not->toBeNull()->and($stored->org_recorded)->toBeTrue();

    expect(fn () => auditMigration('2027_03_05_100001_add_organisation_to_audit_events')->down())
        ->toThrow(RuntimeException::class, 'organisation sealed into the hash');
    expect(fn () => auditMigration('2027_02_21_100004_key_the_audit_chain')->down())
        ->toThrow(RuntimeException::class, 'are keyed (hash_scheme)');

    expect(Schema::hasColumns('audit_events', ['hash_scheme', 'org_recorded', 'org_company_id', 'org_department_id', 'org_location_id']))->toBeTrue();
});
