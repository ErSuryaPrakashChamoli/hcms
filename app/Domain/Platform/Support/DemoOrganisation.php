<?php

namespace App\Domain\Platform\Support;

use App\Domain\Identity\Models\User;
use App\Domain\Platform\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * The demo organisation: one fictional tenant, "Demo Group" at the address "demo", every sign-in on the reserved
 * demo.local domain (database/seeders/Demo, deploy.sh --demo). It carries metadata.demo_organisation once a demo seeder
 * has claimed it; nothing here ever applies to a tenant without that mark.
 *
 * Its demo.local accounts are shared sign-ins (a business developer hands them to prospects), so while
 * humiq.demo.lock_accounts is on (the default) their password, e-mail address and authenticator cannot be changed and
 * they cannot be deleted: one visitor can never lock everyone else out. Only the demo seeders and the nightly reset
 * change them, inside allowingAccountChanges(). Their status is not locked: exits and login rules are part of the demo,
 * and the nightly reset (humiq:demo:reset) brings every account back.
 */
final class DemoOrganisation
{
    public const SLUG = 'demo';

    public const NAME = 'Demo Group';

    public const ACCOUNT_DOMAIN = 'demo.local';

    public const ADMIN_EMAIL = 'admin@'.self::ACCOUNT_DOMAIN;

    public const MARKER = 'demo_organisation';

    private static int $allowing = 0;

    public static function tenant(): ?Tenant
    {
        return app(TenantContext::class)->bypass(fn () => Tenant::query()->where('slug', self::SLUG)->first());
    }

    public static function isMarked(Tenant $tenant): bool
    {
        return (bool) data_get($tenant->metadata, self::MARKER, false);
    }

    /**
     * Whether the account is one of the demo organisation's shared sign-ins: its saved address is on demo.local and its
     * tenant is the marked demo organisation (read from the raw attributes: strict mode, fresh instances).
     */
    public static function isSharedAccount(User $user): bool
    {
        if (! config('humiq.demo.lock_accounts', true)) {
            return false;
        }
        $tenantId = $user->getAttributes()['tenant_id'] ?? null;
        $email = (string) ($user->getRawOriginal('email') ?? $user->getAttributes()['email'] ?? '');
        if ($tenantId === null || ! Str::endsWith(Str::lower($email), '@'.self::ACCOUNT_DOMAIN)) {
            return false;
        }
        $tenant = app(TenantContext::class)->bypass(fn () => Tenant::query()->whereKey($tenantId)->first(['id', 'slug', 'metadata']));

        return $tenant !== null && $tenant->slug === self::SLUG && self::isMarked($tenant);
    }

    /** Refuses a change to a shared demo sign-in unless a demo seeder or the reset is making it. */
    public static function assertAccountChangeAllowed(User $user): void
    {
        if (self::$allowing === 0 && self::isSharedAccount($user)) {
            throw new DemoAccountLocked;
        }
    }

    /**
     * Runs the work with the shared demo sign-ins open to change (the demo seeders setting the demo password, the reset).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function allowingAccountChanges(callable $work): mixed
    {
        self::$allowing++;
        try {
            return $work();
        } finally {
            self::$allowing--;
        }
    }
}
