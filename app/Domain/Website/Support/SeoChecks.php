<?php

namespace App\Domain\Website\Support;

use App\Domain\Website\Services\MediaLibrary;

/**
 * Plain-language SEO checks for one page, shown beside it in the editor (Pages) so writers see what to fix before
 * publishing: title and description length, one main heading, a share image, pictures with alt text, and whether the
 * page is kept out of search engines on purpose. Advisory only; nothing is blocked.
 */
final class SeoChecks
{
    /**
     * @param  array<string, mixed>  $page
     * @return array{score: int, total: int, issues: list<string>}
     */
    public static function page(SiteContent $site, array $page): array
    {
        $seo = $site->section('seo');
        $slug = trim((string) ($page['slug'] ?? ''), '/');
        $media = app(MediaLibrary::class);
        $issues = [];
        $total = 0;

        $title = filled($page['seo_title'] ?? null) ? (string) $page['seo_title'] : ($slug === '' ? (string) ($seo['title'] ?? '') : (string) ($page['title'] ?? '').' · '.$site->name());
        $total++;
        $length = mb_strlen($title);
        if ($length < 20 || $length > 65) {
            $issues[] = $length < 20 ? "Search title is short ({$length} characters; aim for 30–60)." : "Search title is long ({$length} characters; search engines cut it after about 60).";
        }

        $description = filled($page['seo_description'] ?? null) ? (string) $page['seo_description'] : '';
        $total++;
        if ($description === '') {
            $issues[] = 'No search description of its own (the site description is used).';
        } elseif (mb_strlen($description) < 70 || mb_strlen($description) > 160) {
            $issues[] = 'Search description is '.mb_strlen($description).' characters; aim for 120–155.';
        }

        $blocks = array_values(array_filter((array) ($page['blocks'] ?? []), 'is_array'));
        $total++;
        // A Hero or a Legal document section opens the page with its H1.
        if (! in_array($blocks[0]['type'] ?? null, ['hero', 'legal'], true) && $blocks !== []) {
            $issues[] = 'No main heading (H1): start the page with a Hero section.';
        }

        $total++;
        if (blank($page['share_image'] ?? null) && blank($seo['share_image'] ?? null)) {
            $issues[] = 'No share image: links shared on LinkedIn, WhatsApp or X show no picture.';
        }

        $total++;
        $missingAlt = 0;
        foreach ($blocks as $block) {
            $data = (array) ($block['data'] ?? []);
            if (filled($data['image'] ?? null) && ($picture = $media->find((string) $data['image'])) !== null) {
                $alt = ($block['type'] ?? '') === 'image' ? ($data['alt'] ?? '') : ($data['image_alt'] ?? '');
                $missingAlt += blank($alt) && blank($picture->alt) ? 1 : 0;
            }
            if (($block['type'] ?? '') === 'gallery') {
                foreach ((array) ($data['items'] ?? []) as $item) {
                    if (is_array($item) && filled($item['image'] ?? null) && ($picture = $media->find((string) $item['image'])) !== null && blank($item['name'] ?? null) && blank($picture->alt)) {
                        $missingAlt++;
                    }
                }
            }
        }
        if ($missingAlt > 0) {
            $issues[] = $missingAlt.' '.($missingAlt === 1 ? 'picture has' : 'pictures have').' no alt text (describe it for screen readers and image search).';
        }

        if (($page['noindex'] ?? false) === true) {
            $issues[] = 'Hidden from search engines on purpose (Search and sharing).';
        }

        return ['score' => $total - min($total, count(array_filter($issues, fn ($i) => ! str_starts_with($i, 'Hidden from search')))), 'total' => $total, 'issues' => $issues];
    }
}
