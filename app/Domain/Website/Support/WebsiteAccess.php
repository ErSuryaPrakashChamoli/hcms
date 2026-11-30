<?php

namespace App\Domain\Website\Support;

use App\Domain\Identity\Models\User;

/**
 * Who may do what with the public website.
 *
 * - Platform operators may do everything, and they alone may change the workspace sign-in page and the website team.
 * - Website team members (users.website_role set, no tenant, not an operator) sign in only to the Website studio
 *   (/studio) and may do only what their permissions list. They never reach the workspace or any organisation's data:
 *   the admin panel refuses them (User::canAccessPanel) and the studio panel holds nothing but the website editor.
 *
 * Roles are presets: picking one fills the permissions, which an operator can then adjust per person ("custom").
 */
final class WebsiteAccess
{
    /** Permission => [label, what it allows]. */
    public const CAPABILITIES = [
        'content' => ['Pages and layout', 'Add, edit, copy and remove pages and their sections; header menus, announcement bar and footer; upload pictures.'],
        'blog' => ['Write blog posts', 'Write and edit draft blog posts (published posts stay as they are).'],
        'blog_publish' => ['Publish blog posts', 'Publish, schedule, take down and delete blog posts, and edit published ones.'],
        'seo' => ['SEO', 'Search titles and descriptions, share images, indexing, site verification, redirects and the SEO of every page and post.'],
        'marketing' => ['Tracking and consent', 'Google Analytics, Tag Manager, Google Ads, Meta, LinkedIn and Clarity identifiers, and the cookie banner.'],
        'publish' => ['Publish the website', 'Put the draft live, discard it, or restore an earlier version.'],
        'leads' => ['Enquiries (leads)', 'See, update and export the contact form enquiries: names, work e-mails and phone numbers.'],
        'settings' => ['Site settings', 'Site name, logo, favicon, contact details, 404 page, blog settings, and switching the website on or off.'],
    ];

    /** Role => [label, description, permissions]. */
    public const ROLES = [
        'manager' => ['Website manager', 'Runs the website: everything, including publishing and enquiries.', ['content', 'blog', 'blog_publish', 'seo', 'marketing', 'publish', 'leads', 'settings']],
        'marketing' => ['Digital marketer', 'Campaign landing pages, tracking and consent, SEO, the blog and the leads it brings in.', ['content', 'blog', 'blog_publish', 'seo', 'marketing', 'leads']],
        'seo' => ['SEO specialist', 'Search settings, redirects and on-page SEO; edits page copy and blog posts.', ['content', 'blog', 'seo']],
        'editor' => ['Content writer', 'Writes and edits pages and draft blog posts; a manager reviews and publishes.', ['content', 'blog']],
    ];

    public static function isPlatformAdmin(?User $user): bool
    {
        return $user?->isPlatformAdmin() ?? false;
    }

    /** A website team member (not an operator, no tenant, with a website role). */
    public static function isMember(?User $user): bool
    {
        return $user !== null && ! $user->isPlatformAdmin() && $user->tenant_id === null && filled($user->getAttributes()['website_role'] ?? null);
    }

    /** @return list<string> the permissions a person holds */
    public static function capabilities(?User $user): array
    {
        if (self::isPlatformAdmin($user)) {
            return array_keys(self::CAPABILITIES);
        }
        if (! self::isMember($user) || ! $user->maySignIn()) {
            return [];
        }

        return self::clean((array) ($user->website_permissions ?? []));
    }

    public static function allows(?User $user, string $capability): bool
    {
        return in_array($capability, self::capabilities($user), true);
    }

    /** @param list<string> $capabilities */
    public static function allowsAny(?User $user, array $capabilities): bool
    {
        return array_intersect($capabilities, self::capabilities($user)) !== [];
    }

    /** Whether the person may open the website editor at all. */
    public static function canEnter(?User $user): bool
    {
        return self::capabilities($user) !== [];
    }

    /**
     * Known permissions only, in their fixed order.
     *
     * @param  array<mixed>  $capabilities
     * @return list<string>
     */
    public static function clean(array $capabilities): array
    {
        return array_values(array_filter(array_keys(self::CAPABILITIES), fn (string $c) => in_array($c, $capabilities, true)));
    }

    /** The role whose preset matches these permissions exactly, else "custom". */
    public static function roleFor(array $capabilities): string
    {
        $capabilities = self::clean($capabilities);
        foreach (self::ROLES as $role => [, , $preset]) {
            if (self::clean($preset) === $capabilities) {
                return $role;
            }
        }

        return 'custom';
    }

    public static function roleLabel(?string $role): string
    {
        return self::ROLES[$role][0] ?? ($role === 'custom' ? 'Custom permissions' : '—');
    }

    /** Where the person edits the website: operators in Platform → Public website, members in the studio. */
    public static function editorUrl(?User $user): string
    {
        return self::isMember($user) ? url('/studio') : url('/admin/platform-website');
    }
}
