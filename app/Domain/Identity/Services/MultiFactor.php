<?php

namespace App\Domain\Identity\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Enterprise\Services\SecurityPolicy;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Support\DemoOrganisation;
use App\Domain\Website\Support\WebsiteAccess;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Session\Session;
use RuntimeException;

/**
 * SaaS.2: multi-factor authentication, decided on every request rather than once at route registration.
 *
 * - Who must use it: a tenant user when their tenant's `security.mfa_required` is on; a platform
 *   operator when `humiq.security.platform_mfa_required` is on (default on); a website team member when
 *   `humiq.website.team_mfa_required` is on. An operator inside a tenant follows the platform rule, never
 *   the tenant's. Nobody an administrator turned it off for (turnOff) is asked, whatever the rule.
 * - Whether this session has proved it: a session is verified only after a code (or recovery code) was
 *   accepted in it: at the password login challenge, on the challenge page (remember-me and SSO
 *   sessions) or by setting up an authenticator. Every new login starts unverified.
 * - Every change of MFA state is audited, never with a secret, code or recovery code.
 */
final class MultiFactor
{
    public const SESSION_KEY = 'auth.mfa_verified';

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly SecurityPolicy $policy,
        private readonly AuditRecorder $audit,
        private readonly SessionSecurity $sessions,
    ) {}

    /**
     * The issuer an authenticator app shows for an entry set up here. Outside production it names the environment
     * ("HumIQ (local)"): a local copy and the live service share e-mail addresses, so without it a phone holds two
     * identical "HumIQ · platform@…" entries and the code read from the wrong one is refused as invalid.
     * Production keeps the plain name, so entries already set up there keep their label.
     */
    public static function authenticatorIssuer(string $brand): string
    {
        $environment = (string) app()->environment();

        return $environment === 'production' || $environment === '' ? $brand : $brand.' ('.$environment.')';
    }

    public function requiredFor(User $user): bool
    {
        if ($user->mfaTurnedOff()) {
            return false;
        }
        if ($user->isPlatformAdmin()) {
            return (bool) config('humiq.security.platform_mfa_required', true);
        }
        if (WebsiteAccess::isMember($user)) {
            return (bool) config('humiq.website.team_mfa_required', true);
        }
        // The demo organisation's shared sign-ins cannot set one up (DemoOrganisation): requiring it would lock them out.
        if ($user->tenant_id === null || DemoOrganisation::isSharedAccount($user)) {
            return false;
        }

        return $this->tenants->id() === $user->tenant_id
            ? $this->policy->mfaRequired()
            : (bool) $this->tenants->runAs($user->tenant()->firstOrFail(), fn () => $this->policy->mfaRequired());
    }

    public function isVerified(Session $session, User $user): bool
    {
        return (string) $session->get(self::SESSION_KEY) === (string) $user->getKey();
    }

    public function markVerified(Session $session, User $user): void
    {
        $session->put(self::SESSION_KEY, $user->getKey());
    }

    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /** Called by User when the authenticator secret is saved (set-up) or cleared (removed by its owner). */
    public function secretChanged(User $user, bool $enabled): void
    {
        $this->audit->record(AuditAction::MfaChanged, 'identity', $user, [['field' => 'multi_factor', 'before' => $enabled ? 'off' : 'on', 'after' => $enabled ? 'on' : 'off']], null, tenantId: $user->tenant_id, metadata: ['event' => $enabled ? 'enabled' : 'disabled', 'method' => 'app']);

        // Setting up an authenticator proves possession of it, so the session that did it is verified.
        if ($enabled && request()->hasSession() && auth()->id() === $user->getKey()) {
            $this->markVerified(request()->session(), $user);
        }
    }

    /** Called by User when recovery codes change after set-up: one was used, or the set was regenerated. */
    public function recoveryCodesChanged(User $user, ?array $before, ?array $after): void
    {
        if ($before === null || $after === null) {
            return; // set-up and removal are audited with the secret
        }
        $event = count($after) === count($before) - 1 ? 'recovery_code_used' : 'recovery_codes_regenerated';

        $this->audit->record(AuditAction::MfaChanged, 'identity', $user, [], null, tenantId: $user->tenant_id, metadata: ['event' => $event, 'remaining' => count($after)]);
    }

    /**
     * An administrator removes a user's authenticator (lost device). The user's sessions end everywhere;
     * at the next sign-in they set up a new authenticator if their tenant requires one.
     */
    public function reset(User $user, string $reason, ?User $actor): void
    {
        if ($actor !== null && $actor->is($user)) {
            throw new RuntimeException('Use your profile to change your own authenticator.');
        }
        if ($actor !== null && ! $actor->isPlatformAdmin() && $actor->tenant_id !== $user->tenant_id) {
            throw new RuntimeException('This user belongs to another organisation.');
        }
        if (trim($reason) === '') {
            throw new RuntimeException('A reason is required.');
        }

        $user->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();
        $this->audit->record(AuditAction::MfaChanged, 'identity', $user, [['field' => 'multi_factor', 'before' => 'on', 'after' => 'off']], $reason, tenantId: $user->tenant_id, actor: $actor, metadata: ['event' => 'reset_by_administrator']);
        $this->sessions->revokeUser($user, $reason, $actor, 'mfa_reset');
    }

    /**
     * Owner, 2026-12-11: an administrator turns multi-factor authentication off for one person. Their authenticator and
     * recovery codes are removed and they are never asked to set one up again, whatever their organisation or the platform
     * requires, until turnOn(). They may still set one up themselves from their profile. Nobody turns it off for themselves.
     */
    public function turnOff(User $user, string $reason, ?User $actor): void
    {
        $this->assertMayManage($user, $actor);
        if (trim($reason) === '') {
            throw new RuntimeException('A reason is required.');
        }
        $had = $user->hasMfaEnabled();
        $user->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null, 'mfa_turned_off_at' => now()])->save();
        $this->audit->record(AuditAction::MfaChanged, 'identity', $user, [['field' => 'multi_factor', 'before' => $had ? 'on' : 'off', 'after' => 'turned off']], $reason,
            tenantId: $user->tenant_id, actor: $actor, metadata: ['event' => 'turned_off_by_administrator'], platform: $user->tenant_id === null);
    }

    /** Undo turnOff(): the usual rules apply again, so at their next page the person sets up an authenticator if one is required. */
    public function turnOn(User $user, ?User $actor): void
    {
        $this->assertMayManage($user, $actor);
        if (! $user->mfaTurnedOff()) {
            return;
        }
        $user->forceFill(['mfa_turned_off_at' => null])->save();
        $this->audit->record(AuditAction::MfaChanged, 'identity', $user, [['field' => 'multi_factor', 'before' => 'turned off', 'after' => 'as required']], null,
            tenantId: $user->tenant_id, actor: $actor, metadata: ['event' => 'turned_on_by_administrator'], platform: $user->tenant_id === null);
    }

    /** Another person, in the actor's own organisation; a platform-level account (operator, website team) only by an operator. No actor = the server console. */
    private function assertMayManage(User $user, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }
        if ($actor->is($user)) {
            throw new RuntimeException('Another administrator must change this for you.');
        }
        if (! $actor->isPlatformAdmin() && ($user->tenant_id === null || $actor->tenant_id !== $user->tenant_id)) {
            throw new RuntimeException('This user belongs to another organisation.');
        }
    }
}
