<?php

namespace App\Domain\Identity\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Enums\UserKind;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\MultiFactor;
use App\Domain\Identity\Services\PasswordHistory;
use App\Domain\Identity\Services\RoleGrants;
use App\Domain\Lifecycle\Enums\LifecycleState;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Services\SettingsRepository;
use App\Domain\Platform\Support\DemoOrganisation;
use App\Domain\Website\Support\WebsiteAccess;
use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\Notifications\VerifyEmail as VerifyEmailNotification;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Identity is platform-level: users are looked up before a tenant is known (login), so this model
 * is deliberately NOT globally tenant-scoped. Tenant-facing listings must use forCurrentTenant().
 */
#[UseFactory(UserFactory::class)]
#[Fillable(['tenant_id', 'name', 'email', 'password', 'is_platform_admin', 'status', 'timezone', 'locale', 'external_id', 'sso_subject', 'sso_connection_id', 'password_changed_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, MustVerifyEmailContract
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, MustVerifyEmail, Notifiable;

    /** @var Collection<int, string>|null */
    private ?Collection $permissionKeyCache = null;

    private ?bool $preJoinerCache = null;

    /** Set while saving when the password changed, so the saved hook can keep its hash for the reuse rule. */
    private bool $passwordSaved = false;

    /** Set by giveTemporaryPassword() for the next save, so the saving hook keeps the password temporary. */
    private bool $temporaryPasswordGiven = false;

    protected function casts(): array
    {
        return [
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'password_changed_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'temporary_password_until' => 'datetime',
            'mfa_turned_off_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'website_permissions' => 'array',
            'status' => UserStatus::class,
            'disabled_by_rule' => 'boolean',
            // HROne parity WO-15: not fillable; only BusinessPartners::invite makes a partner sign-in.
            'kind' => UserKind::class,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            // The demo organisation's shared sign-ins keep their password, address and authenticator (removing an
            // authenticator, an administrator's recovery path, stays possible; so does the sign-in's re-hash of a password
            // stored under older hashing settings): DemoOrganisation.
            $rehash = $user->isDirty('password') && Hash::needsRehash((string) $user->getRawOriginal('password'));
            if ($user->exists && (($user->isDirty('password') && ! $rehash) || $user->isDirty('email')
                || ($user->isDirty('app_authentication_secret') && filled($user->getAttributes()['app_authentication_secret'] ?? null))
                || ($user->isDirty('app_authentication_recovery_codes') && filled($user->getAttributes()['app_authentication_recovery_codes'] ?? null)))) {
                DemoOrganisation::assertAccountChangeAllowed($user);
            }
            $user->passwordSaved = $user->isDirty('password');
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
                // A password the person chose (reset link, profile, invitation) ends a temporary one.
                if (! $user->temporaryPasswordGiven) {
                    $user->temporary_password_until = null;
                    $user->temporary_password_via = null;
                }
                $user->temporaryPasswordGiven = false;
            }
            // SaaS.2: a changed address is unproven until its owner verifies it (unless the change itself proved it).
            if ($user->exists && $user->isDirty('email') && ! $user->isDirty('email_verified_at')) {
                $user->email_verified_at = null;
            }
            // HROne setup parity (Disable login): the mark belongs to the status the rule set. Any other change of status
            // (an administrator, an exit, an alumni portal) takes it over, so leaving the state never undoes that change.
            if ($user->exists && $user->isDirty('status') && ! $user->isDirty('disabled_by_rule') && ($user->getAttributes()['disabled_by_rule'] ?? false)) {
                $user->disabled_by_rule = false;
            }
        });
        static::deleting(fn (self $user) => DemoOrganisation::assertAccountChangeAllowed($user));
        static::saved(function (self $user): void {
            if ($user->passwordSaved) {
                $user->passwordSaved = false;
                app(PasswordHistory::class)->record($user);
            }
        });
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    /**
     * SaaS.2: setting up an authenticator is first-writer-wins (a second set-up from another tab or a replayed
     * request cannot silently replace one already in use), and every change is audited without the secret.
     */
    public function saveAppAuthenticationSecret(?string $secret): void
    {
        if ($secret !== null) {
            DemoOrganisation::assertAccountChangeAllowed($this);
            $claimed = static::query()->whereKey($this->getKey())->whereNull('app_authentication_secret')
                ->update(['app_authentication_secret' => Crypt::encryptString($secret)]);
            if ($claimed === 0) {
                throw ValidationException::withMessages(['code' => 'An authenticator is already set up for this account. Remove it before setting up another.']);
            }
            $this->forceFill(['app_authentication_secret' => $secret])->syncOriginalAttribute('app_authentication_secret');
            app(MultiFactor::class)->secretChanged($this, enabled: true);

            return;
        }

        $had = static::query()->whereKey($this->getKey())->whereNotNull('app_authentication_secret')->exists();
        $this->forceFill(['app_authentication_secret' => null])->save();
        if ($had) {
            app(MultiFactor::class)->secretChanged($this, enabled: false);
        }
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    public function saveAppAuthenticationRecoveryCodes(?array $codes): void
    {
        $before = $this->app_authentication_recovery_codes;
        $this->forceFill(['app_authentication_recovery_codes' => $codes])->save();
        app(MultiFactor::class)->recoveryCodesChanged($this, $before, $codes);
    }

    /** SaaS.2: the verification link goes through the HumIQ panel's signed route (Filament's notification). */
    public function sendEmailVerificationNotification(): void
    {
        $notification = app(VerifyEmailNotification::class);
        $notification->url = Filament::getPanel('admin')->getVerifyEmailUrl($this);
        $this->notify($notification);
    }

    /** Read from the raw attributes: a freshly created instance may not have loaded the column (strict mode). */
    public function hasMfaEnabled(): bool
    {
        return filled($this->getAttributes()['app_authentication_secret'] ?? null);
    }

    /** An administrator turned multi-factor authentication off for this person (MultiFactor::turnOff). Raw attributes: strict mode. */
    public function mfaTurnedOff(): bool
    {
        return ($this->getAttributes()['mfa_turned_off_at'] ?? null) !== null;
    }

    public function hasVerifiedEmail(): bool
    {
        return ($this->getAttributes()['email_verified_at'] ?? null) !== null;
    }

    public function auditModule(): string
    {
        return 'identity';
    }

    public function auditExcludedAttributes(): array
    {
        return ['app_authentication_secret', 'app_authentication_recovery_codes', ...config('humiq.audit.ignored_attributes', []), 'last_login_at', 'email_verified_at', 'session_epoch', 'mfa_turned_off_at'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function accessScopes(): HasMany
    {
        return $this->hasMany(UserAccessScope::class);
    }

    public function roles(): BelongsToMany
    {
        // HROne parity SV-7: source = manual (the default) or rule (granted by a role membership rule, with the rule).
        return $this->belongsToMany(Role::class)->withPivot('company_id', 'source', 'membership_rule_id')->withTimestamps();
    }

    #[Scope]
    protected function forCurrentTenant(Builder $query): Builder
    {
        $tenantId = app(TenantContext::class)->id();

        return $tenantId === null ? $query->whereRaw('1 = 0') : $query->where('tenant_id', $tenantId);
    }

    public function isPlatformAdmin(): bool
    {
        return $this->is_platform_admin === true && $this->tenant_id === null;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * HROne parity WO-15: a business partner's sign-in (never linked to an employee). Read from the raw attributes: a freshly
     * created instance may not carry the column's default (strict mode).
     */
    public function isPartner(): bool
    {
        return ($this->getAttributes()['kind'] ?? null) === UserKind::Partner->value;
    }

    /** A generated password (TemporaryPasswords) for the next save: it works until $until and must be replaced at sign-in. */
    public function giveTemporaryPassword(#[\SensitiveParameter] string $password, Carbon $until, string $via): static
    {
        $this->temporaryPasswordGiven = true;

        return $this->forceFill(['password' => $password, 'temporary_password_until' => $until, 'temporary_password_via' => $via]);
    }

    /** The password was generated for the person (TemporaryPasswords) and must be replaced at sign-in, expired or not. */
    public function mustReplacePassword(): bool
    {
        return ($this->getAttributes()['temporary_password_until'] ?? null) !== null;
    }

    /**
     * The account may be signed in (and its sessions kept): active, or invited and holding a temporary password, which
     * it uses only to choose its own; never with an expired temporary password.
     */
    public function maySignIn(): bool
    {
        if ($this->mustReplacePassword()) {
            return $this->holdsTemporaryPassword() && in_array($this->status, [UserStatus::Active, UserStatus::Invited], true);
        }

        return $this->isActive();
    }

    /** A temporary password that still works. */
    public function holdsTemporaryPassword(): bool
    {
        $until = $this->getAttributes()['temporary_password_until'] ?? null;

        return $until !== null && Carbon::parse($until)->isFuture();
    }

    /**
     * Exact-key permission check. Wildcards are expanded when roles are provisioned, so the
     * stored graph is always concrete.
     *
     * HROne parity TX-2: a key split out of a broader one (`humiq.permission_splits`, e.g. attendance.roster out of
     * attendance.manage) is also granted by that broader key, so roles holding only the broader key keep their access.
     */
    public function hasPermission(string $key, ?int $companyId = null): bool
    {
        if ($this->isPlatformAdmin()) {
            return true;
        }

        $keys = $this->permissionKeys($companyId);
        if ($keys->contains($key)) {
            return true;
        }
        // Dotted keys are read from the parent array, never through config("a.{$key}").
        $broader = ((array) config('humiq.permission_splits', []))[$key] ?? null;

        return is_string($broader) && $keys->contains($broader);
    }

    /** @return Collection<int, string> */
    public function permissionKeys(?int $companyId = null): Collection
    {
        // SaaS.2: platform keys (tenant.view/create/update/suspend) are never effective for a tenant user, even when a
        // role holds them (the Tenant Super Admin template is `*`); platform power comes only from being an operator.
        // Dropped once here, not on every check.
        // HROne setup parity: an inactive role grants nothing.
        $this->permissionKeyCache ??= $this->roles()
            ->where('roles.status', ActiveStatus::Active->value)
            ->with('permissions:id,key')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->map(fn (Permission $p) => [
                'key' => $p->key,
                'company_id' => $role->pivot->company_id,
            ]))
            ->reject(fn (array $grant) => str_starts_with($grant['key'], 'tenant.'))
            ->values();

        $keys = $this->permissionKeyCache
            ->filter(fn (array $grant) => $grant['company_id'] === null || $companyId === null || (int) $grant['company_id'] === $companyId)
            ->pluck('key')
            ->unique()
            ->values();

        // HCM programme (pre-boarding access): before joining day, at most the pre-boarding permissions, whatever the roles.
        return $this->isPreJoiner() ? $keys->intersect((array) config('humiq.preboarding.permissions', []))->values() : $keys;
    }

    /**
     * HCM programme (pre-boarding access): someone whose employee record has not joined yet (pre-employee, pre-boarding,
     * onboarding) while the organisation limits sign-in before joining (`employee.joining.preboarding_access` = limited,
     * the default). Platform operators and Tenant Super Admins are never limited. Read without access scoping: the scoped
     * employee query itself asks for permissions.
     */
    public function isPreJoiner(): bool
    {
        if ($this->preJoinerCache !== null) {
            return $this->preJoinerCache;
        }
        if ($this->isPlatformAdmin() || $this->tenant_id === null || ! app(TenantContext::class)->has() || app(TenantContext::class)->id() !== (int) $this->tenant_id) {
            return false;
        }
        $state = AccessScope::withoutScoping(fn () => Employee::query()->where('user_id', $this->getKey())->first(['id', 'lifecycle_state'])?->lifecycle_state);
        $limited = $state instanceof LifecycleState && in_array($state, [LifecycleState::PreEmployee, LifecycleState::Preboarding, LifecycleState::Onboarding], true)
            && app(SettingsRepository::class)->get('employee.joining.preboarding_access', 'limited') !== 'full'
            && ! in_array(RoleGrants::SUPER_ADMIN, $this->roleSlugs(), true);

        return $this->preJoinerCache = $limited;
    }

    public function flushPermissionCache(): void
    {
        $this->permissionKeyCache = null;
        $this->preJoinerCache = null;
    }

    /** @return list<string> */
    public function roleSlugs(): array
    {
        if ($this->isPlatformAdmin()) {
            return ['platform-super-admin'];
        }

        // HROne setup parity: an inactive role is as if not held.
        return $this->relationLoaded('roles')
            ? $this->roles->reject(fn (Role $role) => $role->isInactive())->pluck('slug')->values()->all()
            : $this->roles()->where('roles.status', ActiveStatus::Active->value)->pluck('slug')->all();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // The Website studio (/studio): platform operators and website team members only. An invited member may reach its
        // password page (choosing a password from the invitation); signing in still needs an active account
        // (EnsureSessionIsValid signs out anyone who may not sign in).
        if ($panel->getId() === 'studio') {
            if ($this->isPlatformAdmin()) {
                return $this->maySignIn();
            }

            return WebsiteAccess::isMember($this) && in_array($this->status, [UserStatus::Active, UserStatus::Invited], true)
                && WebsiteAccess::clean((array) ($this->website_permissions ?? [])) !== [];
        }

        if (! $this->maySignIn()) {
            return false;
        }

        if ($this->isPlatformAdmin()) {
            return true;
        }

        // A website team member has no organisation and never enters the workspace.
        return $this->tenant !== null && $this->tenant->isAccessible();
    }
}
