<?php

namespace App\Domain\Website\Support;

use App\Support\Branding\Themes;

/**
 * A read view of one website document (a revision's content, or the defaults). Sections a stored document lacks, and
 * keys missing inside a section, come from SiteDefaults, so fields added later always have a value. Lists (menus,
 * pages, columns, blocks) are taken as stored: an operator who removed a menu keeps it removed.
 */
final class SiteContent
{
    /** @var array<string, mixed> */
    private array $content;

    /** @param array<string, mixed> $content */
    public function __construct(array $content)
    {
        $this->content = self::normalise($content);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    public static function normalise(array $content): array
    {
        $defaults = SiteDefaults::content();
        foreach (['site', 'announcement', 'sign_in', 'seo', 'footer', 'header', 'marketing', 'blog', 'legal'] as $section) {
            $stored = is_array($content[$section] ?? null) ? $content[$section] : [];
            $content[$section] = $stored + $defaults[$section];
        }
        if (! is_array($content['pages'] ?? null)) {
            $content['pages'] = $defaults['pages'];
        }
        $content['pages'] = array_values(array_filter($content['pages'], 'is_array'));
        $content['redirects'] = array_values(array_filter(is_array($content['redirects'] ?? null) ? $content['redirects'] : [], fn ($r) => is_array($r) && filled($r['from'] ?? null) && filled($r['to'] ?? null)));
        $content['header']['menus'] = array_values(array_filter((array) $content['header']['menus'], 'is_array'));

        return $content;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->content;
    }

    /** @return array<string, mixed> */
    public function section(string $name): array
    {
        return (array) ($this->content[$name] ?? []);
    }

    public function enabled(): bool
    {
        return (bool) ($this->content['site']['enabled'] ?? false);
    }

    public function name(): string
    {
        return (string) ($this->content['site']['name'] ?: 'HumIQ');
    }

    /** @return list<array<string, mixed>> */
    public function menus(): array
    {
        return array_values(array_filter($this->content['header']['menus'], fn (array $m) => filled($m['label'] ?? null)));
    }

    /** @return list<array<string, mixed>> */
    public function pages(): array
    {
        return $this->content['pages'];
    }

    /** A published page by its slug ('' = home), or null. Hidden pages are only returned when $includeHidden. */
    public function page(string $slug, bool $includeHidden = false): ?array
    {
        $slug = trim($slug, '/');
        foreach ($this->content['pages'] as $page) {
            if (trim((string) ($page['slug'] ?? ''), '/') === $slug && ($includeHidden || ($page['status'] ?? 'published') === 'published')) {
                return $page;
            }
        }

        return null;
    }

    /** @return list<string> slugs of published pages */
    public function publishedSlugs(): array
    {
        return array_values(array_map(fn (array $p) => trim((string) ($p['slug'] ?? ''), '/'),
            array_filter($this->content['pages'], fn (array $p) => ($p['status'] ?? 'published') === 'published')));
    }

    /**
     * The contact form block on a page (or the first one on the site), for the enquiry's rules.
     *
     * @return array<string, mixed>|null
     */
    public function contactBlock(?string $slug = null): ?array
    {
        $pages = $slug !== null && ($page = $this->page($slug)) !== null ? [$page, ...$this->content['pages']] : $this->content['pages'];
        foreach ($pages as $page) {
            foreach ((array) ($page['blocks'] ?? []) as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'contact') {
                    return (array) ($block['data'] ?? []);
                }
            }
        }

        return null;
    }

    /** How a contact form asks for the mobile number: verify (required, checked by an SMS code), optional or hidden. */
    public static function phoneMode(?array $contact): string
    {
        $mode = (string) ($contact['phone'] ?? 'verify');

        return in_array($mode, ['verify', 'optional', 'hidden'], true) ? $mode : 'verify';
    }

    /** @return array<string, mixed> */
    public function signIn(): array
    {
        return $this->content['sign_in'];
    }

    public function allowsIndexing(): bool
    {
        return (bool) ($this->content['seo']['allow_indexing'] ?? false);
    }

    // ------------------------------------------------------------------ CMS pass (2026-11-29): SEO, marketing, blog, redirects

    /** Tracking tools and the pattern each identifier must match (only identifiers are stored; the site writes the code). */
    public const TRACKERS = [
        'ga4_id' => ['label' => 'Google Analytics 4', 'pattern' => '/^G-[A-Z0-9]{4,16}$/', 'example' => 'G-AB12CD34EF'],
        'gtm_id' => ['label' => 'Google Tag Manager', 'pattern' => '/^GTM-[A-Z0-9]{4,12}$/', 'example' => 'GTM-AB12CD3'],
        'google_ads_id' => ['label' => 'Google Ads', 'pattern' => '/^AW-[0-9]{6,15}$/', 'example' => 'AW-123456789'],
        'meta_pixel_id' => ['label' => 'Meta (Facebook) Pixel', 'pattern' => '/^[0-9]{6,20}$/', 'example' => '1234567890123456'],
        'linkedin_partner_id' => ['label' => 'LinkedIn Insight Tag', 'pattern' => '/^[0-9]{3,12}$/', 'example' => '1234567'],
        'clarity_id' => ['label' => 'Microsoft Clarity', 'pattern' => '/^[a-z0-9]{6,20}$/', 'example' => 'abcd1234ef'],
    ];

    /** Site-ownership meta tags: field => meta name. */
    public const VERIFICATIONS = [
        'verify_google' => 'google-site-verification',
        'verify_bing' => 'msvalidate.01',
        'verify_yandex' => 'yandex-verification',
        'verify_pinterest' => 'p:domain_verify',
        'verify_facebook' => 'facebook-domain-verification',
    ];

    /**
     * The tracking identifiers that are set and valid (key => id).
     *
     * @return array<string, string>
     */
    public function trackers(): array
    {
        $out = [];
        foreach (self::TRACKERS as $key => $meta) {
            $value = trim((string) ($this->content['marketing'][$key] ?? ''));
            if ($value !== '' && preg_match($meta['pattern'], $value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** How the cookie banner works: ask (nothing loads before Accept), notice (loads, banner informs) or off. */
    public function consentMode(): string
    {
        $mode = (string) ($this->content['marketing']['consent'] ?? 'ask');

        return in_array($mode, ['ask', 'notice', 'off'], true) ? $mode : 'ask';
    }

    /**
     * Ownership tokens that are set and safe to print (meta name => token).
     *
     * @return array<string, string>
     */
    public function verifications(): array
    {
        $out = [];
        foreach (self::VERIFICATIONS as $key => $name) {
            $token = self::verificationToken((string) ($this->content['seo'][$key] ?? ''));
            if ($token !== '') {
                $out[$name] = $token;
            }
        }

        return $out;
    }

    /** A verification token from what an operator pasted: the token itself, or the whole <meta …content="…"> tag. */
    public static function verificationToken(string $value): string
    {
        $value = trim($value);
        if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $value, $m)) {
            $value = trim($m[1]);
        }

        return preg_match('/^[A-Za-z0-9_\-=.:]{4,160}$/', $value) ? $value : '';
    }

    /** The colour theme (Themes): the website's, and HumIQ's own screens' (sign-in, platform pages, the studio). */
    public function theme(): string
    {
        return Themes::valid($this->content['site']['theme'] ?? null) ?? Themes::DEFAULT;
    }

    /** The page language for <html lang> (e.g. en, en-IN, hi). */
    public function lang(): string
    {
        $lang = trim((string) ($this->content['seo']['lang'] ?? 'en'));

        return preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $lang) ? $lang : 'en';
    }

    /** @return array<string, mixed> blog settings */
    public function blog(): array
    {
        return $this->content['blog'];
    }

    public function blogEnabled(): bool
    {
        return (bool) ($this->content['blog']['enabled'] ?? false);
    }

    /** The blog's address (one path part, e.g. "blog"). */
    public function blogBase(): string
    {
        $base = trim(mb_strtolower((string) ($this->content['blog']['base'] ?? 'blog')), '/');

        return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $base) ? $base : 'blog';
    }

    /** @return list<array{from: string, to: string, code: int|string, note?: string}> */
    public function redirects(): array
    {
        return $this->content['redirects'];
    }

    /** The redirect for a requested path ("/old-page"), matched without case or a trailing slash. */
    public function redirectFor(string $path): ?array
    {
        $path = self::redirectPath($path);
        foreach ($this->content['redirects'] as $redirect) {
            if (self::redirectPath((string) $redirect['from']) === $path) {
                return $redirect;
            }
        }

        return null;
    }

    /** A path as redirects compare it: leading slash, lower case, no query or trailing slash. */
    public static function redirectPath(string $path): string
    {
        $path = (string) (parse_url(trim($path), PHP_URL_PATH) ?? '');

        return '/'.trim(mb_strtolower(rawurldecode($path)), '/');
    }

    /** The footer's legal line with {year} and {company} (Website → Legal details) filled in. */
    public function legal(): string
    {
        $company = trim((string) ($this->content['legal']['company'] ?? '')) ?: $this->name();

        return str_replace(['{year}', '{company}'], [(string) now()->year, $company], (string) ($this->content['footer']['legal'] ?? ''));
    }
}
