<?php

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\MultiFactor;
use App\Domain\Identity\Services\PermissionRegistry;
use App\Domain\Platform\Actions\ProvisionTenantAction;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Platform\Support\DemoAccountLocked;
use App\Domain\Platform\Support\DemoOrganisation;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Http\Middleware\EnforceAccountSecurity;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Demo\DemoOrganisation as DemoSeedIdentity;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Component;
use Livewire\Livewire;

/*
| The demo organisation's demo.local accounts are shared sign-ins (a business developer hands them to prospects): their
| password, e-mail address and authenticator cannot be changed and they cannot be deleted, so one visitor never locks the
| others out. Only the demo seeders and the nightly reset change them. Every other account is left alone.
*/

const DEMO_TEST_PASSWORD = 'Demo-Organisation-2026';

function demoOrganisationTenant(bool $marked = true): Tenant
{
    app(PermissionRegistry::class)->sync();
    $tenant = app(ProvisionTenantAction::class)->handle(
        ['name' => DemoOrganisation::NAME, 'slug' => DemoOrganisation::SLUG],
        ['name' => 'Demo Admin', 'email' => DemoOrganisation::ADMIN_EMAIL, 'password' => DEMO_TEST_PASSWORD],
    );
    if ($marked) {
        DemoSeedIdentity::mark($tenant);
    }

    return $tenant->fresh();
}

function demoAdmin(): User
{
    return User::query()->where('email', DemoOrganisation::ADMIN_EMAIL)->sole();
}

it('keeps a shared demo sign-in\'s password, address and authenticator, and the account itself', function () {
    demoOrganisationTenant();
    $admin = demoAdmin();

    expect(DemoOrganisation::isSharedAccount($admin))->toBeTrue()
        ->and(fn () => demoAdmin()->forceFill(['password' => 'A-Visitor-Password-1'])->save())->toThrow(DemoAccountLocked::class)
        ->and(fn () => demoAdmin()->forceFill(['email' => 'prospect@example.com'])->save())->toThrow(DemoAccountLocked::class)
        ->and(fn () => demoAdmin()->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP'))->toThrow(DemoAccountLocked::class)
        ->and(fn () => demoAdmin()->saveAppAuthenticationRecoveryCodes(['recovery-one-111']))->toThrow(DemoAccountLocked::class)
        ->and(fn () => demoAdmin()->delete())->toThrow(DemoAccountLocked::class);

    $admin = demoAdmin();
    expect(Hash::check(DEMO_TEST_PASSWORD, $admin->password))->toBeTrue()
        ->and($admin->email)->toBe(DemoOrganisation::ADMIN_EMAIL)
        ->and($admin->hasMfaEnabled())->toBeFalse();

    // Still possible: its status (exits and login rules are part of the demo) and the sign-in's own bookkeeping.
    $admin->forceFill(['status' => UserStatus::Suspended, 'last_login_at' => now()])->save();
    expect(demoAdmin()->status)->toBe(UserStatus::Suspended);

    // The demo seeders and the reset change it; removing an authenticator (the administrator's recovery path) stays open.
    DemoOrganisation::allowingAccountChanges(function () {
        demoAdmin()->forceFill(['password' => 'Rotated-Demo-Pass-77'])->save();
        demoAdmin()->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    });
    expect(Hash::check('Rotated-Demo-Pass-77', demoAdmin()->password))->toBeTrue()
        ->and(demoAdmin()->hasMfaEnabled())->toBeTrue();
    demoAdmin()->saveAppAuthenticationSecret(null);
    expect(demoAdmin()->hasMfaEnabled())->toBeFalse();
});

it('leaves every other account alone', function () {
    $tenant = demoOrganisationTenant();
    $visitor = tenantUser($tenant, [], ['email' => 'visitor@example.com']);
    $elsewhere = tenantUser(provisionTenant('Acme'), [], ['email' => 'someone@demo.local']);

    // An account a visitor made in the demo, and a demo.local address in another organisation, are ordinary accounts.
    $visitor->forceFill(['password' => 'A-Visitor-Password-1'])->save();
    $elsewhere->forceFill(['password' => 'A-Visitor-Password-1', 'email' => 'someone.else@demo.local'])->save();
    $visitor->delete();

    // And with the lock switched off, the demo's own accounts are ordinary too.
    config(['humiq.demo.lock_accounts' => false]);
    demoAdmin()->forceFill(['password' => 'A-Visitor-Password-1'])->save();

    expect(User::query()->whereKey($visitor->id)->exists())->toBeFalse()
        ->and(Hash::check('A-Visitor-Password-1', $elsewhere->fresh()->password))->toBeTrue()
        ->and(Hash::check('A-Visitor-Password-1', demoAdmin()->password))->toBeTrue();
});

it('never treats a tenant at the demo address that no demo seeder marked as the demo organisation', function () {
    demoOrganisationTenant(marked: false);

    demoAdmin()->forceFill(['password' => 'A-Customer-Password-1'])->save();

    expect(DemoOrganisation::isSharedAccount(demoAdmin()))->toBeFalse()
        ->and(Hash::check('A-Customer-Password-1', demoAdmin()->password))->toBeTrue();
});

it('never sends a shared demo sign-in to set up an authenticator or replace an expired password', function () {
    $tenant = demoOrganisationTenant();
    app(TenantContext::class)->runAs($tenant, function () {
        app(SettingsRepository::class)->set('security.mfa_required', true, 'Test policy');
        app(SettingsRepository::class)->set('security.password_expiry_days', 30, 'Test policy');
    });
    demoAdmin()->forceFill(['password_changed_at' => now()->subDays(90)])->save();
    $colleague = tenantUser($tenant, ['employee.view']);
    User::query()->whereKey($colleague->id)->update(['password_changed_at' => now()->subDays(90)]);
    $colleague = $colleague->fresh();
    $session = app('session')->driver();

    expect(app(MultiFactor::class)->requiredFor(demoAdmin()))->toBeFalse()
        ->and(EnforceAccountSecurity::passwordExpiredFor(demoAdmin(), $session))->toBeFalse()
        ->and(app(MultiFactor::class)->requiredFor($colleague))->toBeTrue()
        ->and(EnforceAccountSecurity::passwordExpiredFor($colleague, $session))->toBeTrue();

    // Account security says why there is nothing to change, instead of the password and authenticator settings.
    $panel = Filament::getPanel('admin');
    $this->actingAs(demoAdmin())->get($panel->getProfileUrl())->assertOk()
        ->assertSee('Shared demo sign-in')->assertDontSee('New password');
    $this->flushSession();
    $this->actingAs($colleague)->get($panel->getProfileUrl())
        ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
});

it('offers no password, address or delete change for a shared demo sign-in in Admin › Users', function () {
    $tenant = demoOrganisationTenant();
    actAsTenant($tenant);
    $priya = User::create(['tenant_id' => $tenant->id, 'name' => 'Priya Nair', 'email' => 'priya.nair@demo.local', 'password' => DEMO_TEST_PASSWORD, 'status' => 'active']);
    $priya->forceFill(['email_verified_at' => now()])->save();
    $visitor = tenantUser($tenant, [], ['email' => 'visitor@example.com', 'email_verified_at' => now()]);
    $this->actingAs(tenantUser($tenant, ['user.view', 'user.update', 'user.delete', 'security.manage'], ['email' => 'hr@example.com']));

    Livewire::test(EditUser::class, ['record' => $priya->id])
        ->assertActionHidden('emailTemporaryPassword')
        ->assertActionHidden('generateTemporaryPassword')
        ->assertActionHidden('sendPasswordReset')
        ->assertActionHidden('delete')
        ->assertFormFieldDisabled('email');

    // The rest of the account still saves; the address stays as it is.
    Livewire::test(EditUser::class, ['record' => $priya->id])
        ->fillForm(['name' => 'Priya N.', 'audit_reason' => 'Shorter name for the demo'])->call('save')->assertHasNoFormErrors();
    expect($priya->fresh())->name->toBe('Priya N.')->email->toBe('priya.nair@demo.local');

    Livewire::test(EditUser::class, ['record' => $visitor->id])
        ->assertActionVisible('emailTemporaryPassword')
        ->assertActionVisible('sendPasswordReset')
        ->assertFormFieldEnabled('email');
});

it('shows a refused change as a notice on the page, never the server-error page', function () {
    $component = new class extends Component
    {
        public function change(): void
        {
            throw new DemoAccountLocked;
        }

        public function render(): string
        {
            return '<div></div>';
        }
    };

    Livewire::test($component)->call('change')->assertNotified('Shared demo sign-in');
});
