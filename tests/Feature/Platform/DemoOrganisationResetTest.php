<?php

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Services\AuditIntegrityVerifier;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Leave\Services\LeaveEntitlements;
use App\Domain\Offboarding\Services\LegalHolds;
use App\Domain\Offboarding\Support\DataInventory;
use App\Domain\Organisation\Models\Department;
use App\Domain\Platform\Actions\ProvisionTenantAction;
use App\Domain\Platform\Enums\TenantStatus;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Platform\Support\DemoOrganisation;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Demo\DemoOrganisation as DemoSeedIdentity;
use Database\Seeders\Demo\DemoOrganisationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/*
| The nightly reset of the demo organisation (humiq:demo:reset): everything inside its tenant is deleted and the demo
| seeders build it again in the same tenant, so what visitors changed is gone by morning. Never another tenant, never an
| unmarked one, never without the demo password, never while a kept record or a legal hold would be affected.
*/

const DEMO_RESET_PASSWORD = 'Demo-Organisation-2026';

/** A marked demo tenant with only what provisioning gives it (fast: the refusals need no demo data). */
function bareDemoTenant(bool $marked = true): Tenant
{
    app(PermissionRegistry::class)->sync();
    $tenant = app(ProvisionTenantAction::class)->handle(
        ['name' => DemoOrganisation::NAME, 'slug' => DemoOrganisation::SLUG],
        ['name' => 'Demo Admin', 'email' => DemoOrganisation::ADMIN_EMAIL, 'password' => DEMO_RESET_PASSWORD],
    );
    if ($marked) {
        DemoSeedIdentity::mark($tenant);
    }

    return $tenant->fresh();
}

function demoDepartment(Tenant $tenant, string $code): Department
{
    return app(TenantContext::class)->runAs($tenant, fn () => Department::factory()->create(['name' => "Department {$code}", 'code' => $code]));
}

function chainValid(?int $tenantId): bool
{
    return app(AuditIntegrityVerifier::class)->verify($tenantId)['valid'];
}

beforeEach(function () {
    config(['humiq.demo.password' => DEMO_RESET_PASSWORD]);
});

it('empties the demo organisation and builds it again in the same tenant, leaving every other tenant alone', function () {
    $disk = DataInventory::disk('documents');
    Storage::fake($disk);
    $this->artisan('db:seed', ['--class' => DemoOrganisationSeeder::class, '--force' => true])->assertSuccessful();
    $demo = DemoOrganisation::tenant();
    $counts = fn () => app(TenantContext::class)->runAs($demo, fn () => [
        'employees' => Employee::query()->count(),
        'departments' => Department::query()->count(),
        'accounts' => User::query()->where('tenant_id', $demo->id)->count(),
    ]);
    $first = $counts();

    // Another organisation, with its own data, file and audit chain.
    $other = provisionTenant('Acme');
    $otherUser = tenantUser($other, ['employee.view']);
    $otherDepartment = demoDepartment($other, 'ACME-OPS');
    Storage::disk($disk)->put("tenants/{$other->id}/employees/1/keep.pdf", 'kept');

    // A visitor's day in the demo: a department, a security setting, an account with a real address, a suspended
    // persona, an uploaded file.
    demoDepartment($demo, 'VISITOR');
    app(TenantContext::class)->runAs($demo, fn () => app(SettingsRepository::class)->set('security.mfa_required', true, 'A visitor tried it'));
    tenantUser($demo, ['employee.view'], ['email' => 'prospect@example.com']);
    User::query()->where('email', 'priya.nair@demo.local')->sole()->forceFill(['status' => UserStatus::Suspended])->save();
    Storage::disk($disk)->put("tenants/{$demo->id}/employees/1/visitor.pdf", 'gone by morning');

    $otherEvents = fn () => AuditEvent::query()->withoutTenancy()->where('tenant_id', $other->id)->count();
    $otherEventsBefore = $otherEvents();

    $this->artisan('humiq:demo:reset', ['--force' => true])->assertSuccessful();

    $after = DemoOrganisation::tenant();
    $entitled = app(TenantContext::class)->runAs($after, fn () => array_keys(app(LeaveEntitlements::class)->for(Employee::query()->where('employee_code', 'EMP00003')->firstOrFail())));
    $reset = AuditEvent::query()->withoutTenancy()->whereNull('tenant_id')->where('action', AuditAction::DemoOrganisationReset->value)->sole();
    expect($after->id)->toBe($demo->id)
        ->and(DemoOrganisation::isMarked($after))->toBeTrue()
        ->and($counts())->toBe($first)
        ->and(app(TenantContext::class)->runAs($after, fn () => Department::query()->where('code', 'VISITOR')->exists()))->toBeFalse()
        ->and(app(TenantContext::class)->runAs($after, fn () => (bool) app(SettingsRepository::class)->get('security.mfa_required', false)))->toBeFalse()
        ->and(User::query()->where('email', 'prospect@example.com')->exists())->toBeFalse()
        ->and(User::query()->where('email', 'priya.nair@demo.local')->sole()->status)->toBe(UserStatus::Active)
        ->and(User::query()->where('tenant_id', $demo->id)->where('email', 'like', '%@demo.local')->get()->every(fn (User $u) => Hash::check(DEMO_RESET_PASSWORD, $u->password)))->toBeTrue()
        ->and($entitled)->toContain('CL', 'EL', 'SL')
        ->and(Storage::disk($disk)->exists("tenants/{$demo->id}/employees/1/visitor.pdf"))->toBeFalse()
        // The other organisation is untouched.
        ->and(Storage::disk($disk)->exists("tenants/{$other->id}/employees/1/keep.pdf"))->toBeTrue()
        ->and(User::query()->whereKey($otherUser->id)->exists())->toBeTrue()
        ->and(app(TenantContext::class)->runAs($other, fn () => Department::query()->whereKey($otherDepartment->id)->exists()))->toBeTrue()
        // Not even an event in its chain: the rebuild works on the demo's own companies only.
        ->and($otherEvents())->toBe($otherEventsBefore)
        // Every chain still verifies: the demo's starts again, the others never lost a link.
        ->and(chainValid($demo->id))->toBeTrue()
        ->and(chainValid($other->id))->toBeTrue()
        ->and(chainValid(null))->toBeTrue()
        ->and($reset->metadata['subject_tenant_id'])->toBe($demo->id)
        ->and($reset->metadata['rows_deleted'])->toBeGreaterThan(100);
});

it('does nothing on a server without a demo organisation', function () {
    $this->artisan('humiq:demo:reset', ['--force' => true])
        ->expectsOutputToContain('nothing to reset')
        ->assertSuccessful();
});

it('refuses without HUMIQ_DEMO_PASSWORD, and deletes nothing', function () {
    $demo = bareDemoTenant();
    demoDepartment($demo, 'KEEP');
    config(['humiq.demo.password' => null]);

    $this->artisan('humiq:demo:reset', ['--force' => true])->expectsOutputToContain('HUMIQ_DEMO_PASSWORD')->assertFailed();

    expect(app(TenantContext::class)->runAs($demo, fn () => Department::query()->where('code', 'KEEP')->exists()))->toBeTrue();
});

it('never resets a tenant at the demo address that no demo seeder marked, a closed one, or one under a legal hold', function () {
    $demo = bareDemoTenant(marked: false);
    demoDepartment($demo, 'KEEP');
    $this->artisan('humiq:demo:reset', ['--force' => true])->expectsOutputToContain('not created by the demo seeders')->assertFailed();

    DemoSeedIdentity::mark($demo);
    Tenant::query()->whereKey($demo->id)->update(['status' => TenantStatus::Closed->value]);
    $this->artisan('humiq:demo:reset', ['--force' => true])->expectsOutputToContain('is closed')->assertFailed();

    Tenant::query()->whereKey($demo->id)->update(['status' => TenantStatus::Active->value]);
    $hold = app(LegalHolds::class)->place($demo, null, 'A matter that covers the demo, for the test', 'MATTER-1', null, platformAdmin());
    $this->artisan('humiq:demo:reset', ['--force' => true])->expectsOutputToContain($hold->reference)->assertFailed();

    expect(app(TenantContext::class)->runAs($demo, fn () => Department::query()->where('code', 'KEEP')->exists()))->toBeTrue();
});

it('stops before deleting anything while a kept record still references the demo', function () {
    $demo = bareDemoTenant();
    demoDepartment($demo, 'KEEP');
    $admin = User::query()->where('email', DemoOrganisation::ADMIN_EMAIL)->sole();
    // An event on the platform's chain naming a demo account: deleting the account would rewrite that chain.
    app(AuditRecorder::class)->record(action: AuditAction::TenantProfileChanged, module: 'platform', reason: 'Test', entityLabel: 'Tenant Demo Group', actor: $admin, platform: true);

    $this->artisan('humiq:demo:reset', ['--force' => true])->expectsOutputToContain('audit_events.actor_id')->assertFailed();

    expect(User::query()->whereKey($admin->id)->exists())->toBeTrue()
        ->and(app(TenantContext::class)->runAs($demo, fn () => Department::query()->where('code', 'KEEP')->exists()))->toBeTrue()
        ->and(chainValid(null))->toBeTrue();
});

it('asks first when run by hand, and runs every night at 03:00 India time while the nightly reset is on', function () {
    $demo = bareDemoTenant();
    demoDepartment($demo, 'KEEP');
    $this->artisan('humiq:demo:reset')->expectsConfirmation('Delete everything in "Demo Group" and build it again from the starting data?', 'no')->assertFailed();
    expect(app(TenantContext::class)->runAs($demo, fn () => Department::query()->where('code', 'KEEP')->exists()))->toBeTrue();

    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'humiq:demo:reset --force'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 3 * * *')
        ->and($event->timezone)->toBe('Asia/Kolkata')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
    config(['humiq.demo.nightly_reset' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
    config(['humiq.demo.nightly_reset' => false]);
    expect($event->filtersPass(app()))->toBeFalse();
});
