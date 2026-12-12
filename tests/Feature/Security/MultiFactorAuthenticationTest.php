<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\Documents;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\MultiFactor;
use App\Domain\Identity\Services\SessionSecurity;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Services\PlatformTenantAccess;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Website\Support\WebsiteAccess;
use App\Filament\Auth\ConfirmMultiFactorAuthentication;
use App\Filament\Auth\Login;
use App\Filament\Pages\Home;
use App\Filament\Pages\PlatformWebsitePage;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Support\Tenancy\TenantContext;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/../Workflow/WorkflowTestHelpers.php';
require_once __DIR__.'/../Performance/PerformanceTestHelpers.php';

/*
| SaaS.2 §5.1: a tenant's "MFA required" is enforced on the server at every request and every way in;
| people can enrol, recover and be reset; every change is audited without secrets.
*/

beforeEach(function () {
    $this->tenant = provisionTenant('Alpha');
    $this->other = provisionTenant('Beta');
    $this->user = tenantUser($this->tenant, ['employee.view']);
    $this->otherUser = tenantUser($this->other, ['employee.view']);
    $this->setUpRoute = route('filament.admin.auth.multi-factor-authentication.set-up-required');
    $this->challengeRoute = route('filament.admin.auth.multi-factor-authentication.challenge');
});

function requireMfa(Tenant $tenant, bool $on = true): void
{
    app(TenantContext::class)->runAs($tenant, fn () => app(SettingsRepository::class)->set('security.mfa_required', $on, 'Test policy'));
}

/** Gives the user an authenticator as the set-up flow would, and returns its secret. */
function enrol(User $user): string
{
    $secret = app(AppAuthentication::class)->generateSecret();
    $user->saveAppAuthenticationSecret($secret);
    app(AppAuthentication::class)->saveRecoveryCodes($user, ['recovery-one-111', 'recovery-two-222']);

    return $secret;
}

function currentCode(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/** A sign-in that did not pass the login challenge (remember-me cookie, SSO): the Login event fires, nothing marks MFA. */
function signInWithoutChallenge(User $user): void
{
    Auth::guard('web')->login($user->fresh());
}

it('sends a user without an authenticator to set one up when their tenant requires MFA, on every request', function () {
    requireMfa($this->tenant);
    signInWithoutChallenge($this->user);

    $this->get(Home::getUrl())->assertRedirect($this->setUpRoute);
    $this->get($this->setUpRoute)->assertOk();
});

it('lets the same user in when the tenant does not require MFA, and never applies one tenant\'s policy to another', function () {
    requireMfa($this->tenant);
    signInWithoutChallenge($this->otherUser);
    $this->get(Home::getUrl())->assertOk();

    requireMfa($this->tenant, false);
    signInWithoutChallenge($this->user);
    $this->get(Home::getUrl())->assertOk();
});

it('challenges a session that was opened without the login challenge (remember-me, SSO)', function () {
    $secret = enrol($this->user);
    signInWithoutChallenge($this->user);

    $this->get(Home::getUrl())->assertRedirect($this->challengeRoute);
    actAsTenant($this->tenant);
    Livewire::test(ConfirmMultiFactorAuthentication::class)->set('data.app.code', '000000')->call('confirm')->assertHasErrors();
    expect(app(MultiFactor::class)->isVerified(session()->driver(), $this->user))->toBeFalse();

    Livewire::test(ConfirmMultiFactorAuthentication::class)->set('data.app.code', currentCode($secret))->call('confirm')->assertHasNoErrors();
    $this->get(Home::getUrl())->assertOk();
});

it('accepts a recovery code once, and audits its use without the code', function () {
    enrol($this->user);
    signInWithoutChallenge($this->user);
    actAsTenant($this->tenant);

    Livewire::test(ConfirmMultiFactorAuthentication::class)->set('data.app.useRecoveryCode', true)->set('data.app.recoveryCode', 'recovery-one-111')->call('confirm')->assertHasNoErrors();
    $this->get(Home::getUrl())->assertOk();

    signInWithoutChallenge($this->user);
    Livewire::test(ConfirmMultiFactorAuthentication::class)->set('data.app.useRecoveryCode', true)->set('data.app.recoveryCode', 'recovery-one-111')->call('confirm')->assertHasErrors();

    $used = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->first(fn ($e) => ($e->metadata['event'] ?? null) === 'recovery_code_used');
    expect($used)->not->toBeNull()->and(json_encode($used->metadata))->not->toContain('recovery-one-111');
});

it('challenges at password sign-in and remembers the proof for that session only', function () {
    $secret = enrol($this->user);
    $this->user->forceFill(['password' => 'Correct-Horse-9'])->save();

    $login = Livewire::test(Login::class)->set('data.email', $this->user->email)->set('data.password', 'Correct-Horse-9')->call('authenticate');
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', currentCode($secret))->call('authenticate');
    $this->assertAuthenticatedAs($this->user);
    expect(app(MultiFactor::class)->isVerified(session()->driver(), $this->user))->toBeTrue();
    $this->get(Home::getUrl())->assertOk();
});

it('refuses a second set-up that would replace an authenticator in use, and audits enrolment without the secret', function () {
    $secret = enrol($this->user);

    expect(fn () => $this->user->fresh()->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret()))->toThrow(ValidationException::class);
    expect($this->user->fresh()->getAppAuthenticationSecret())->toBe($secret);

    $enabled = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->where('entity_id', (string) $this->user->id)->get();
    expect($enabled->filter(fn ($e) => ($e->metadata['event'] ?? null) === 'enabled'))->toHaveCount(1)
        ->and($enabled->first()->tenant_id)->toBe($this->tenant->id);
    $stored = AuditEvent::query()->withoutTenancy()->with('fieldChanges')->get()->toJson();
    expect($stored)->not->toContain($secret)->not->toContain('recovery-one-111');
});

it('lets a security administrator reset a lost authenticator, with a reason, ending the person\'s sessions', function () {
    enrol($this->user);
    $session = [SessionSecurity::SESSION_KEY => app(SessionSecurity::class)->fingerprint($this->user->fresh()), MultiFactor::SESSION_KEY => $this->user->id];
    $admin = tenantUser($this->tenant, ['user.view', 'user.update', 'security.manage']);
    $clerk = tenantUser($this->tenant, ['user.view', 'user.update']);
    actAsTenant($this->tenant);

    $this->actingAs($clerk);
    Livewire::test(EditUser::class, ['record' => $this->user->id])->assertActionHidden('resetMfa');

    $this->actingAs($admin);
    Livewire::test(EditUser::class, ['record' => $this->user->id])->callAction('resetMfa', data: ['reason' => 'Phone lost, ticket HR-77']);

    expect($this->user->fresh()->hasMfaEnabled())->toBeFalse();
    $reset = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->first(fn ($e) => ($e->metadata['event'] ?? null) === 'reset_by_administrator');
    expect($reset->actor_id)->toBe($admin->id)->and($reset->reason)->toBe('Phone lost, ticket HR-77');

    $this->withSession($session)->actingAs($this->user->fresh())->get(Home::getUrl())->assertRedirect(filament()->getPanel('admin')->getLoginUrl());
});

it('never lets an administrator reset their own authenticator or another tenant\'s', function () {
    $admin = tenantUser($this->tenant, ['user.view', 'user.update', 'security.manage']);
    enrol($admin);
    enrol($this->otherUser);

    expect(fn () => app(MultiFactor::class)->reset($admin, 'self', $admin))->toThrow(RuntimeException::class)
        ->and(fn () => app(MultiFactor::class)->reset($this->otherUser, 'cross tenant', $admin))->toThrow(RuntimeException::class);
    expect($admin->fresh()->hasMfaEnabled())->toBeTrue()->and($this->otherUser->fresh()->hasMfaEnabled())->toBeTrue();
});

it('requires platform operators to use an authenticator under the platform policy, not the tenant\'s', function () {
    config(['humiq.security.platform_mfa_required' => true]);
    $operator = platformAdmin();
    signInWithoutChallenge($operator);
    $this->get(Home::getUrl())->assertRedirect($this->setUpRoute);

    config(['humiq.security.platform_mfa_required' => false]);
    requireMfa($this->tenant);
    app(PlatformTenantAccess::class)->enter($operator, $this->tenant, 'Support access for testing', null, session()->driver());
    $this->get(Home::getUrl())->assertOk();
});

it('enforces MFA on protected downloads too', function () {
    Storage::fake('local');
    config(['humiq.documents.disk' => 'local']);
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    $employee = activeEmployee(null, ['document.own', 'task.view']);
    $url = app(Documents::class)->downloadUrl(app(Documents::class)->store($employee, UploadedFile::fake()->create('pan.pdf', 10, 'application/pdf'), DocumentType::query()->where('code', 'PAN')->first()));
    enrol($employee->user);
    actAsTenant(null);

    signInWithoutChallenge($employee->user);
    $this->get($url)->assertRedirect($this->challengeRoute);
});

it('keeps a suspended account out at the password step, before any challenge', function () {
    enrol($this->user);
    $this->user->forceFill(['password' => 'Correct-Horse-9', 'status' => 'suspended'])->save();

    Livewire::test(Login::class)->set('data.email', $this->user->email)->set('data.password', 'Correct-Horse-9')->call('authenticate')
        ->assertHasErrors(['data.email'])->assertSet('userUndertakingMultiFactorAuthentication', null);
    $this->assertGuest();
});

it('lets someone with server access remove an operator\'s lost authenticator, with a reason, audited', function () {
    $operator = platformAdmin();
    enrol($operator);

    $this->artisan('humiq:mfa:reset', ['email' => $operator->email])->assertFailed();
    expect($operator->fresh()->hasMfaEnabled())->toBeTrue();

    $this->artisan('humiq:mfa:reset', ['email' => $operator->email, '--reason' => 'Lost phone, identity confirmed by video call'])->assertSuccessful();
    expect($operator->fresh()->hasMfaEnabled())->toBeFalse();
    $reset = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->last();
    expect($reset->tenant_id)->toBeNull()->and($reset->actor_id)->toBeNull()->and($reset->reason)->toBe('Lost phone, identity confirmed by video call');
});

it('names the environment on an authenticator entry set up outside production, so it is never mistaken for the live one', function () {
    $issuer = fn (string $panel): string => Filament\Facades\Filament::getPanel($panel)->getMultiFactorAuthenticationProviders()['app']->getBrandName();

    // A local copy and the live service share e-mail addresses: the phone must show two different entries.
    expect($issuer('admin'))->toBe('HumIQ (testing)')
        ->and($issuer('studio'))->toBe('HumIQ Website studio (testing)');

    $testing = app()->environment();
    app()->detectEnvironment(fn () => 'production');
    try {
        // Production keeps the plain name, so entries already set up there keep matching.
        expect(MultiFactor::authenticatorIssuer('HumIQ'))->toBe('HumIQ');
    } finally {
        app()->detectEnvironment(fn () => $testing);
    }
    expect(MultiFactor::authenticatorIssuer('HumIQ'))->toBe('HumIQ (testing)');
});

/*
| Owner, 2026-12-11: an administrator can turn multi-factor authentication off for any one person (password only),
| whatever the security policy says, and back on. Audited with who and why; never for oneself or another organisation.
*/

it('lets a security administrator turn multi-factor authentication off for one person, and back on', function () {
    requireMfa($this->tenant);
    enrol($this->user);
    $admin = tenantUser($this->tenant, ['user.view', 'user.update', 'security.manage']);
    $clerk = tenantUser($this->tenant, ['user.view', 'user.update']);
    actAsTenant($this->tenant);

    $this->actingAs($clerk);
    Livewire::test(EditUser::class, ['record' => $this->user->id])->assertActionHidden('turnOffMfa');

    $this->actingAs($admin);
    Livewire::test(EditUser::class, ['record' => $this->user->id])
        ->callAction('turnOffMfa', data: ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    expect($this->user->fresh()->mfaTurnedOff())->toBeFalse();
    Livewire::test(EditUser::class, ['record' => $this->user->id])
        ->callAction('turnOffMfa', data: ['reason' => 'Shared kiosk, ticket HR-91'])->assertNotified('Multi-factor authentication turned off.')
        ->assertActionHidden('turnOffMfa')->assertActionVisible('turnOnMfa');

    $user = $this->user->fresh();
    expect($user->hasMfaEnabled())->toBeFalse()->and($user->getAppAuthenticationRecoveryCodes())->toBeNull()
        ->and($user->mfaTurnedOff())->toBeTrue()->and(app(MultiFactor::class)->requiredFor($user))->toBeFalse();
    $off = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->first(fn ($e) => ($e->metadata['event'] ?? null) === 'turned_off_by_administrator');
    expect($off->actor_id)->toBe($admin->id)->and($off->reason)->toBe('Shared kiosk, ticket HR-91')->and($off->tenant_id)->toBe($this->tenant->id);

    // The tenant still requires MFA, but this person goes straight in with their password.
    actAsTenant(null);
    signInWithoutChallenge($user);
    $this->get(Home::getUrl())->assertOk();

    actAsTenant($this->tenant);
    $this->actingAs($admin);
    Livewire::test(EditUser::class, ['record' => $this->user->id])->callAction('turnOnMfa')->assertNotified('Multi-factor authentication turned on.');
    expect($this->user->fresh()->mfaTurnedOff())->toBeFalse();
    expect(AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->contains(fn ($e) => ($e->metadata['event'] ?? null) === 'turned_on_by_administrator'))->toBeTrue();

    actAsTenant(null);
    signInWithoutChallenge($this->user);
    $this->get(Home::getUrl())->assertRedirect($this->setUpRoute);
});

it('never lets an administrator turn multi-factor authentication off for themselves, another organisation or a platform account', function () {
    $admin = tenantUser($this->tenant, ['user.view', 'user.update', 'security.manage']);
    $mfa = app(MultiFactor::class);

    expect(fn () => $mfa->turnOff($admin, 'self', $admin))->toThrow(RuntimeException::class)
        ->and(fn () => $mfa->turnOff($this->otherUser, 'cross tenant', $admin))->toThrow(RuntimeException::class)
        ->and(fn () => $mfa->turnOff(platformAdmin(), 'operator', $admin))->toThrow(RuntimeException::class)
        ->and(fn () => $mfa->turnOff($this->user, '  ', $admin))->toThrow(RuntimeException::class, 'reason');
    expect($admin->fresh()->mfaTurnedOff())->toBeFalse()->and($this->otherUser->fresh()->mfaTurnedOff())->toBeFalse()->and($this->user->fresh()->mfaTurnedOff())->toBeFalse();
});

it('lets a platform operator turn multi-factor authentication off for a website team member, who then enters the studio without it', function () {
    $member = new User;
    $member->forceFill([
        'tenant_id' => null, 'is_platform_admin' => false, 'name' => 'Ravi SEO', 'email' => 'ravi'.uniqid().'@agency.example',
        'password' => 'Correct-horse-battery-9', 'status' => 'active', 'email_verified_at' => now(),
        'website_role' => 'editor', 'website_permissions' => WebsiteAccess::ROLES['editor'][2],
    ])->save();
    $setUp = Filament\Facades\Filament::getPanel('studio')->getSetUpRequiredMultiFactorAuthenticationUrl();
    expect(app(MultiFactor::class)->requiredFor($member))->toBeTrue();

    $this->actingAs($member)->get('/studio/website')->assertRedirect($setUp);

    $operator = platformAdmin();
    $this->actingAs($operator);
    Livewire::test(PlatformWebsitePage::class, ['area' => 'team'])
        ->callAction('memberMfa', ['reason' => 'Agency laptop, no phone allowed'], ['member' => $member->id])
        ->assertNotified('Multi-factor authentication turned off')
        ->assertSee('MFA off');
    $off = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->last();
    expect($off->tenant_id)->toBeNull()->and($off->actor_id)->toBe($operator->id)->and($off->metadata['event'])->toBe('turned_off_by_administrator');

    $this->actingAs($member->fresh())->get('/studio/website')->assertOk();

    $this->actingAs($operator);
    Livewire::test(PlatformWebsitePage::class, ['area' => 'team'])
        ->callAction('memberMfa', [], ['member' => $member->id])->assertNotified('Multi-factor authentication turned on');
    $this->actingAs($member->fresh())->get('/studio/website')->assertRedirect($setUp);
});

it('lets someone with server access turn multi-factor authentication off for any account, and back on', function () {
    config(['humiq.security.platform_mfa_required' => true]);
    $operator = platformAdmin();
    enrol($operator);

    $this->artisan('humiq:mfa:off', ['email' => 'nobody@example.test', '--reason' => 'Not a person'])->assertFailed();
    $this->artisan('humiq:mfa:off', ['email' => $operator->email])->assertFailed();
    expect($operator->fresh()->hasMfaEnabled())->toBeTrue();

    $this->artisan('humiq:mfa:off', ['email' => $operator->email, '--reason' => 'Break-glass account'])->assertSuccessful();
    $operator = $operator->fresh();
    expect($operator->hasMfaEnabled())->toBeFalse()->and(app(MultiFactor::class)->requiredFor($operator))->toBeFalse();
    $off = AuditEvent::query()->withoutTenancy()->where('action', 'MFA_CHANGED')->get()->last();
    expect($off->tenant_id)->toBeNull()->and($off->actor_id)->toBeNull()->and($off->reason)->toBe('Break-glass account');
    signInWithoutChallenge($operator);
    $this->get(Home::getUrl())->assertOk();

    $this->artisan('humiq:mfa:off', ['email' => $operator->email, '--on' => true])->assertSuccessful();
    expect(app(MultiFactor::class)->requiredFor($operator->fresh()))->toBeTrue();
});
