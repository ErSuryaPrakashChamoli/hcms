<?php

namespace App\Domain\Website\Support;

use App\Domain\Website\Models\WebsitePost;
use App\Domain\Website\Services\MediaLibrary;
use Illuminate\Support\Str;

/**
 * What a public website page tells browsers, search engines and social networks: the title, description, canonical
 * address, robots rule, share image and structured data (schema.org JSON-LD: the organisation and site on the home
 * page, breadcrumbs, FAQs from question-and-answer sections, blog articles). Rendered by website/layout.blade.php.
 *
 * Indexing (security invariant 118): a page says index only when it is not a preview, the operator allowed search
 * engines (Search engines) and the page or post itself is not marked "hide from search engines".
 */
final class SiteMeta
{
    /** @return array<string, mixed> */
    public static function forPage(SiteContent $site, array $page, string $slug, bool $preview): array
    {
        $seo = $site->section('seo');
        $siteName = $site->name();
        $isHome = $slug === '';
        $title = filled($page['seo_title'] ?? null) ? (string) $page['seo_title'] : ($isHome ? (string) ($seo['title'] ?? $siteName) : (string) ($page['title'] ?? $siteName));
        $description = filled($page['seo_description'] ?? null) ? (string) $page['seo_description'] : (string) ($seo['description'] ?? '');
        $canonical = self::canonical($page['canonical'] ?? null) ?? url($isHome ? '/' : '/'.$slug);
        $indexable = ! $preview && $site->allowsIndexing() && ! ($page['noindex'] ?? false);

        $jsonld = [];
        if ($isHome) {
            $jsonld[] = self::organization($site);
            $jsonld[] = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $siteName, 'url' => url('/')];
        } else {
            $jsonld[] = self::breadcrumbs($site, $slug, (string) ($page['title'] ?? ''));
        }
        $faqs = [];
        foreach ((array) ($page['blocks'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'faq') {
                foreach ((array) ($block['data']['items'] ?? []) as $item) {
                    if (is_array($item) && filled($item['question'] ?? null) && filled($item['answer'] ?? null)) {
                        $faqs[] = ['@type' => 'Question', 'name' => (string) $item['question'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string) $item['answer']]];
                    }
                }
            }
        }
        if ($faqs !== []) {
            $jsonld[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $faqs];
        }

        return self::base($site, [
            'title' => $isHome ? $title : $title.' · '.$siteName,
            'description' => $description,
            'canonical' => $canonical,
            'indexable' => $indexable,
            'noindex_page' => (bool) ($page['noindex'] ?? false),
            'image' => self::image($page['share_image'] ?? null) ?? self::image($seo['share_image'] ?? null),
            'type' => 'website',
            'jsonld' => $jsonld,
        ]);
    }

    /** @return array<string, mixed> */
    public static function forPost(SiteContent $site, WebsitePost $post, bool $preview): array
    {
        $blog = $site->blog();
        $base = $site->blogBase();
        $url = url('/'.$base.'/'.$post->slug);
        $image = self::image($post->cover) ?? self::image($site->section('seo')['share_image'] ?? null);
        $description = (string) ($post->seo_description ?: $post->excerpt ?: Str::limit(trim(strip_tags(Str::markdown((string) $post->body))), 160));
        $publisher = ['@type' => 'Organization', 'name' => self::orgName($site)];
        if (($logo = self::image($site->section('site')['logo'] ?? null)) !== null) {
            $publisher['logo'] = ['@type' => 'ImageObject', 'url' => $logo];
        }
        $article = array_filter([
            '@context' => 'https://schema.org', '@type' => 'BlogPosting',
            'headline' => Str::limit($post->title, 110, ''), 'description' => $description, 'image' => $image,
            'datePublished' => $post->published_at?->toAtomString(), 'dateModified' => $post->updated_at?->toAtomString(),
            'author' => filled($post->author_name) ? ['@type' => 'Person', 'name' => $post->author_name] : $publisher,
            'publisher' => $publisher, 'mainEntityOfPage' => $url,
            'keywords' => $post->tags ? implode(', ', $post->tags) : null,
            'articleSection' => $post->category,
        ], fn ($v) => $v !== null && $v !== '');

        return self::base($site, [
            'title' => ($post->seo_title ?: $post->title).' · '.$site->name(),
            'description' => $description,
            'canonical' => $url,
            'indexable' => ! $preview && $site->allowsIndexing() && ! $post->noindex,
            'noindex_page' => $post->noindex,
            'image' => $image,
            'type' => 'article',
            'published_time' => $post->published_at?->toAtomString(),
            'modified_time' => $post->updated_at?->toAtomString(),
            'jsonld' => [$article, self::trail([[(string) ($blog['eyebrow'] ?: 'Blog'), url('/'.$base)], [$post->title, $url]])],
        ]);
    }

    /** @return array<string, mixed> */
    public static function forBlog(SiteContent $site, ?string $categoryName, ?string $categorySlug, int $page, bool $preview): array
    {
        $blog = $site->blog();
        $base = $site->blogBase();
        $path = '/'.$base.($categorySlug !== null ? '/category/'.$categorySlug : '');
        $title = $categoryName !== null ? $categoryName.' · '.($blog['eyebrow'] ?: 'Blog') : (string) ($blog['title'] ?: 'Blog');
        $trail = [[(string) ($blog['eyebrow'] ?: 'Blog'), url('/'.$base)]];
        if ($categoryName !== null) {
            $trail[] = [$categoryName, url($path)];
        }

        return self::base($site, [
            'title' => $title.($page > 1 ? ' · page '.$page : '').' · '.$site->name(),
            'description' => (string) ($blog['intro'] ?? ''),
            'canonical' => url($path).($page > 1 ? '?page='.$page : ''),
            'indexable' => ! $preview && $site->allowsIndexing(),
            'noindex_page' => false,
            'image' => self::image($site->section('seo')['share_image'] ?? null),
            'type' => 'website',
            'jsonld' => [self::trail($trail)],
        ]);
    }

    /** @return array<string, mixed> */
    public static function forNotFound(SiteContent $site): array
    {
        return self::base($site, [
            'title' => (string) ($site->section('site')['not_found_title'] ?: 'Page not found').' · '.$site->name(),
            'description' => '', 'canonical' => null, 'indexable' => false, 'noindex_page' => true, 'image' => null, 'type' => 'website', 'jsonld' => [],
        ]);
    }

    /** An absolute address for a picture in the media library, or null. */
    public static function image(?string $key): ?string
    {
        return filled($key) ? app(MediaLibrary::class)->url((string) $key, absolute: true) : null;
    }

    /** JSON-LD as a safe <script> body: no "</script>" break-out, no HTML specials. */
    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The operator's canonical override: a site path or an https address, else null. */
    private static function canonical(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || ! SiteLink::isAllowed($value)) {
            return null;
        }
        if (str_starts_with($value, '/')) {
            return url($value);
        }

        return preg_match('~^https?://~i', $value) ? $value : null;
    }

    private static function orgName(SiteContent $site): string
    {
        return (string) ($site->section('seo')['org_name'] ?: $site->name());
    }

    /** @return array<string, mixed> */
    private static function organization(SiteContent $site): array
    {
        $info = $site->section('site');
        $org = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => self::orgName($site), 'url' => url('/')];
        if (($logo = self::image($info['logo'] ?? null)) !== null) {
            $org['logo'] = $logo;
        }
        $same = collect((array) ($site->section('footer')['social'] ?? []))->pluck('url')->filter(fn ($u) => is_string($u) && preg_match('~^https://~i', $u))->values()->all();
        if ($same !== []) {
            $org['sameAs'] = $same;
        }
        $contact = array_filter(['@type' => 'ContactPoint', 'contactType' => 'sales', 'email' => $info['contact_email'] ?? null, 'telephone' => $info['contact_phone'] ?? null]);
        if (count($contact) > 2) {
            $org['contactPoint'] = $contact;
        }

        return $org;
    }

    /** @return array<string, mixed> Home → each parent that is a page → this page */
    private static function breadcrumbs(SiteContent $site, string $slug, string $title): array
    {
        $parts = explode('/', $slug);
        $trail = [];
        for ($i = 1; $i < count($parts); $i++) {
            $parent = implode('/', array_slice($parts, 0, $i));
            $page = $site->page($parent);
            $trail[] = [(string) ($page['title'] ?? Str::headline($parts[$i - 1])), url('/'.$parent)];
        }
        $trail[] = [$title !== '' ? $title : Str::headline((string) end($parts)), url('/'.$slug)];

        return self::trail($trail);
    }

    /** @param list<array{0: string, 1: string}> $trail */
    private static function trail(array $trail): array
    {
        $items = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => url('/')]];
        foreach ($trail as $n => [$name, $url]) {
            $items[] = ['@type' => 'ListItem', 'position' => $n + 2, 'name' => $name, 'item' => $url];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /** @return array<string, mixed> */
    private static function base(SiteContent $site, array $meta): array
    {
        $seo = $site->section('seo');
        $info = $site->section('site');

        return $meta + [
            'site_name' => $site->name(),
            'lang' => $site->lang(),
            'locale' => str_replace('-', '_', $site->lang()),
            'x_handle' => filled($seo['x_handle'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,15}$/', (string) $seo['x_handle']) ? '@'.$seo['x_handle'] : null,
            'verifications' => $site->verifications(),
            'favicon' => filled($info['favicon'] ?? null) ? app(MediaLibrary::class)->find((string) $info['favicon']) : null,
            'published_time' => $meta['published_time'] ?? null,
            'modified_time' => $meta['modified_time'] ?? null,
        ];
    }
}
