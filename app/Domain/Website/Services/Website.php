<?php

namespace App\Domain\Website\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Enums\RevisionStatus;
use App\Domain\Website\Models\WebsiteRevision;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteDefaults;
use App\Domain\Website\Support\SiteLink;
use App\Support\Branding\Themes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Throwable;

/**
 * The public website (platform configuration): the marketing site at "/", its header menus and pages, the footer and
 * the sign-in page's HumIQ copy. Operators edit one shared draft (Platform → Public website), preview it, and
 * publish it; visitors only ever see the published revision. Until the first publish the site is not live and "/"
 * goes to sign-in, as before. Every change is audited on the platform chain.
 */
final class Website
{
    public const SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*){0,2}';

    /** Sections operators edit, with the labels used in the editor and the audit trail. */
    public const AREAS = [
        'site' => 'Site and brand',
        'announcement' => 'Announcement bar',
        'header' => 'Header and menus',
        'pages' => 'Pages',
        'footer' => 'Footer',
        'sign_in' => 'Sign-in page',
        'seo' => 'Search engines and sharing',
        'marketing' => 'Tracking and consent',
        'blog' => 'Blog settings',
        'redirects' => 'Redirects',
        'legal' => 'Legal details',
    ];

    /** Files and folders served from public/ that a page slug must never shadow. */
    private const PUBLIC_PATHS = ['build', 'css', 'js', 'fonts', 'vendor', 'storage', 'images', 'favicon.ico', 'favicon.svg', 'robots.txt', 'sitemap.xml', 'index.php'];

    private const MEMO = 'humiq.website.live';

    public function __construct(private readonly AuditRecorder $audit) {}

    /** The live revision, or null before the first publish. Read once per request. */
    public function live(): ?WebsiteRevision
    {
        $request = app()->bound('request') ? request() : null;
        if ($request !== null && $request->attributes->has(self::MEMO)) {
            return $request->attributes->get(self::MEMO);
        }
        $live = WebsiteRevision::query()->where('status', RevisionStatus::Published->value)->latest('published_at')->first();
        $request?->attributes->set(self::MEMO, $live);

        return $live;
    }

    /** What visitors see: the live content, or the defaults before the first publish. */
    public function published(): SiteContent
    {
        return new SiteContent($this->live()?->content ?? SiteDefaults::content());
    }

    /** True when "/" and the site pages are served: something is published and the site is switched on. */
    public function isLive(): bool
    {
        return $this->live() !== null && $this->published()->enabled();
    }

    /**
     * The sign-in page's HumIQ copy (headline, highlight, text, notice, help link, app badges) as published. Never
     * throws: the sign-in page must render even if the website tables are unreachable (the defaults are used then).
     */
    public function signIn(): array
    {
        try {
            return $this->published()->signIn();
        } catch (Throwable $e) {
            report($e);

            return SiteDefaults::content()['sign_in'];
        }
    }

    /** Whether the public website is live, for links back to it from the sign-in page; false on any failure. */
    public function isLiveSafely(): bool
    {
        try {
            return $this->isLive();
        } catch (Throwable) {
            return false;
        }
    }

    public function draftRevision(): ?WebsiteRevision
    {
        return WebsiteRevision::query()->where('status', RevisionStatus::Draft->value)->oldest('id')->first();
    }

    /** What operators are editing: the draft, else the live content, else the defaults. */
    public function draft(): SiteContent
    {
        return new SiteContent($this->draftRevision()?->content ?? $this->live()?->content ?? SiteDefaults::content());
    }

    /** Replace one area of the draft (creating the draft from the live site first). */
    public function saveArea(string $area, array $value, User $actor, ?string $detail = null): void
    {
        if (! array_key_exists($area, self::AREAS)) {
            throw new InvalidArgumentException("Unknown website area {$area}.");
        }
        if ($area === 'blog') {
            $this->assertBlogBase(trim(mb_strtolower((string) ($value['base'] ?? 'blog')), '/'));
            $value['base'] = trim(mb_strtolower((string) ($value['base'] ?? 'blog')), '/');
            $value['per_page'] = max(3, min(24, (int) ($value['per_page'] ?? 9)));
        }
        if ($area === 'site' && array_key_exists('theme', $value) && Themes::valid($value['theme']) === null) {
            throw new InvalidArgumentException('Choose one of the themes.');
        }
        if ($area === 'marketing') {
            foreach (SiteContent::TRACKERS as $key => $meta) {
                $id = trim((string) ($value[$key] ?? ''));
                $id = $key === 'clarity_id' ? mb_strtolower($id) : mb_strtoupper($id);
                if ($id !== '' && ! preg_match($meta['pattern'], $id)) {
                    throw new InvalidArgumentException("{$meta['label']}: that does not look like an identifier (e.g. {$meta['example']}).");
                }
                if (array_key_exists($key, $value)) {
                    $value[$key] = $id;
                }
            }
        }
        if ($area === 'seo') {
            foreach (array_keys(SiteContent::VERIFICATIONS) as $key) {
                if (array_key_exists($key, $value)) {
                    $value[$key] = SiteContent::verificationToken((string) $value[$key]);
                }
            }
            if (array_key_exists('x_handle', $value)) {
                $value['x_handle'] = ltrim(trim((string) $value['x_handle']), '@');
            }
        }
        $this->mutateDraft($actor, function (array $content) use ($area, $value): array {
            if ($area === 'pages' || $area === 'redirects') {
                $content[$area] = array_values($value);
            } else {
                $content[$area] = $value + ($content[$area] ?? []);
            }

            return $content;
        }, $area, $detail);
    }

    /** Add (null index) or replace one header menu. */
    public function saveMenu(?int $index, array $menu, User $actor): void
    {
        $this->mutateDraft($actor, function (array $content) use ($index, $menu): array {
            $menus = $content['header']['menus'];
            if ($index === null || ! array_key_exists($index, $menus)) {
                $menus[] = $menu;
            } else {
                $menus[$index] = $menu;
            }
            $content['header']['menus'] = array_values($menus);

            return $content;
        }, 'header', 'Menu "'.($menu['label'] ?? '').'"');
    }

    public function deleteMenu(int $index, User $actor): void
    {
        $this->mutateDraft($actor, function (array $content) use ($index): array {
            unset($content['header']['menus'][$index]);
            $content['header']['menus'] = array_values($content['header']['menus']);

            return $content;
        }, 'header', 'Menu removed');
    }

    public function moveMenu(int $index, int $by, User $actor): void
    {
        $this->mutateDraft($actor, function (array $content) use ($index, $by): array {
            $content['header']['menus'] = $this->move($content['header']['menus'], $index, $by);

            return $content;
        }, 'header', 'Menu order');
    }

    /**
     * Add (null original slug) or replace one page. The slug must be free and must not shadow a workspace route.
     *
     * @throws InvalidArgumentException with a message for the operator
     */
    public function savePage(?string $originalSlug, array $page, User $actor, bool $redirectOld = false): void
    {
        $slug = trim(mb_strtolower((string) ($page['slug'] ?? '')), '/');
        $page['slug'] = $slug;
        $this->assertSlugAllowed($slug);
        $old = $originalSlug === null ? null : trim($originalSlug, '/');

        $this->mutateDraft($actor, function (array $content) use ($originalSlug, $page, $slug, $old, $redirectOld): array {
            // A page now lives here, so a redirect away from this address would never run.
            $content['redirects'] = array_values(array_filter((array) ($content['redirects'] ?? []),
                fn ($r) => SiteContent::redirectPath((string) ($r['from'] ?? '')) !== '/'.$slug));
            if ($redirectOld && $old !== null && $old !== '' && $old !== $slug) {
                $content['redirects'] = $this->withRedirect($content['redirects'], '/'.$old, '/'.$slug, 'Page moved');
            }
            $pages = $content['pages'];
            $at = null;
            foreach ($pages as $i => $existing) {
                $existingSlug = trim((string) ($existing['slug'] ?? ''), '/');
                if ($originalSlug !== null && $existingSlug === trim($originalSlug, '/')) {
                    $at = $i;
                } elseif ($existingSlug === $slug) {
                    throw new InvalidArgumentException($slug === '' ? 'The site already has a home page.' : "Another page already uses /{$slug}.");
                }
            }
            if ($at === null) {
                $pages[] = $page;
            } else {
                $pages[$at] = $page;
            }
            $content['pages'] = array_values($pages);

            return $content;
        }, 'pages', 'Page "'.($page['title'] ?? $slug).'"');
    }

    /**
     * Pages HumIQ ships with (SiteDefaults) that the draft does not have — tools a release added since the site was
     * first saved, or default pages an operator removed — as slug => title. Owner, 2026-11-29: the income tax, PF and
     * statutory bonus calculators reach a site saved before them this way (Website → Pages → Add from library).
     *
     * @return array<string, string>
     */
    public function libraryPages(): array
    {
        $have = array_flip(array_map(fn (array $p) => trim((string) ($p['slug'] ?? ''), '/'), $this->draft()->pages()));
        $out = [];
        foreach (SiteDefaults::content()['pages'] as $page) {
            $slug = trim((string) ($page['slug'] ?? ''), '/');
            if (! isset($have[$slug])) {
                $out[$slug] = (string) ($page['title'] ?? $slug);
            }
        }

        return $out;
    }

    /**
     * Add library pages to the draft. With $links, each one is also linked where the default site lists its siblings: in
     * the header menu column and the feature grid (the Free tools page) that hold pages of its kind — found by the other
     * links of that column or grid, so a renamed column still gets it; a column or grid the operator removed gets nothing.
     *
     * @param  list<string>  $slugs
     * @return int how many pages were added
     */
    public function addLibraryPages(array $slugs, User $actor, bool $links = true): int
    {
        $library = collect(SiteDefaults::content()['pages'])->keyBy(fn (array $p) => trim((string) ($p['slug'] ?? ''), '/'));
        $wanted = array_values(array_intersect(array_map(fn ($s) => trim((string) $s, '/'), $slugs), array_keys($this->libraryPages())));
        if ($wanted === []) {
            throw new InvalidArgumentException('Those pages are already on the site.');
        }
        $this->mutateDraft($actor, function (array $content) use ($wanted, $library, $links): array {
            $defaults = SiteDefaults::content();
            foreach ($wanted as $slug) {
                $content['pages'][] = $library[$slug];
                $url = '/'.$slug;
                // A page now lives here, so a redirect away from this address would never run.
                $content['redirects'] = array_values(array_filter((array) ($content['redirects'] ?? []), fn ($r) => SiteContent::redirectPath((string) ($r['from'] ?? '')) !== $url));
                if ($links) {
                    $content = $this->linkLibraryPage($content, $defaults, $url);
                }
            }

            return $content;
        }, 'pages', 'Added from the library: '.implode(', ', array_map(fn ($s) => '/'.$s, $wanted)));

        return count($wanted);
    }

    /**
     * Link $url in the draft's menu column and feature grid that hold its siblings in the default site, and in the
     * footer's legal links when the default footer lists it there (the Terms & Conditions and Privacy Policy pages).
     */
    private function linkLibraryPage(array $content, array $defaults, string $url): array
    {
        $urls = fn (array $items) => array_map(fn ($i) => (string) ($i['url'] ?? ''), $items);
        $legal = collect((array) ($defaults['footer']['legal_links'] ?? []))->firstWhere('url', $url);
        $stored = array_values(array_filter((array) ($content['footer']['legal_links'] ?? []), 'is_array'));
        if ($legal !== null && ! in_array($url, $urls($stored), true)) {
            $content['footer']['legal_links'] = [...$stored, $legal];
        }
        foreach ((array) $defaults['header']['menus'] as $menu) {
            foreach ((array) ($menu['columns'] ?? []) as $column) {
                $link = collect((array) ($column['links'] ?? []))->firstWhere('url', $url);
                if ($link === null) {
                    continue;
                }
                $siblings = array_diff($urls((array) $column['links']), [$url]);
                foreach ($content['header']['menus'] as $m => $stored) {
                    foreach ((array) ($stored['columns'] ?? []) as $c => $storedColumn) {
                        $have = $urls((array) ($storedColumn['links'] ?? []));
                        if (array_intersect($have, $siblings) !== [] && ! in_array($url, $have, true)) {
                            $content['header']['menus'][$m]['columns'][$c]['links'][] = $link;

                            break 2;
                        }
                    }
                }
            }
        }
        foreach ((array) $defaults['pages'] as $page) {
            foreach ((array) ($page['blocks'] ?? []) as $block) {
                if (($block['type'] ?? null) !== 'features' || ($item = collect((array) ($block['data']['items'] ?? []))->firstWhere('url', $url)) === null) {
                    continue;
                }
                $siblings = array_diff($urls((array) $block['data']['items']), [$url]);
                foreach ($content['pages'] as $p => $stored) {
                    foreach ((array) ($stored['blocks'] ?? []) as $b => $storedBlock) {
                        $have = $urls((array) ($storedBlock['data']['items'] ?? []));
                        if (($storedBlock['type'] ?? null) === 'features' && array_intersect($have, $siblings) !== [] && ! in_array($url, $have, true)) {
                            $content['pages'][$p]['blocks'][$b]['data']['items'][] = $item;

                            break 2;
                        }
                    }
                }
            }
        }

        return $content;
    }

    public function deletePage(string $slug, User $actor, ?string $redirectTo = null): void
    {
        if (trim($slug, '/') === '') {
            throw new InvalidArgumentException('The home page cannot be removed; hide the site instead (Site and brand).');
        }
        $redirectTo = filled($redirectTo) ? trim((string) $redirectTo) : null;
        if ($redirectTo !== null && (! SiteLink::isAllowed($redirectTo) || ! preg_match('~^(/|https?://)~i', $redirectTo))) {
            throw new InvalidArgumentException('Send visitors to a site path such as /pricing or a full https:// address.');
        }
        $this->mutateDraft($actor, function (array $content) use ($slug, $redirectTo): array {
            $content['pages'] = array_values(array_filter($content['pages'], fn (array $p) => trim((string) ($p['slug'] ?? ''), '/') !== trim($slug, '/')));
            if ($redirectTo !== null && SiteContent::redirectPath($redirectTo) !== '/'.trim($slug, '/')) {
                $content['redirects'] = $this->withRedirect((array) ($content['redirects'] ?? []), '/'.trim($slug, '/'), $redirectTo, 'Page removed');
            }

            return $content;
        }, 'pages', "Page /{$slug} removed".($redirectTo !== null ? " (redirected to {$redirectTo})" : ''));
    }

    /**
     * Add (null index) or replace one redirect.
     *
     * @param  array{from?: string, to?: string, code?: int|string, note?: string}  $redirect
     *
     * @throws InvalidArgumentException with a message for the operator
     */
    public function saveRedirect(?int $index, array $redirect, User $actor): void
    {
        $from = '/'.trim(trim((string) ($redirect['from'] ?? '')), '/');
        $to = trim((string) ($redirect['to'] ?? ''));
        $code = (int) ($redirect['code'] ?? 301) === 302 ? 302 : 301;
        $note = mb_substr(trim((string) ($redirect['note'] ?? '')), 0, 120);
        $this->assertRedirect($from, $to, $index);

        $this->mutateDraft($actor, function (array $content) use ($index, $from, $to, $code, $note): array {
            $list = array_values((array) ($content['redirects'] ?? []));
            $item = ['from' => $from, 'to' => $to, 'code' => $code, 'note' => $note];
            if ($index === null || ! array_key_exists($index, $list)) {
                $list[] = $item;
            } else {
                $list[$index] = $item;
            }
            $content['redirects'] = $list;

            return $content;
        }, 'redirects', "{$from} → {$to} ({$code})");
    }

    public function deleteRedirect(int $index, User $actor): void
    {
        $this->mutateDraft($actor, function (array $content) use ($index): array {
            unset($content['redirects'][$index]);
            $content['redirects'] = array_values((array) $content['redirects']);

            return $content;
        }, 'redirects', 'Redirect removed');
    }

    /** @throws InvalidArgumentException */
    public function assertRedirect(string $from, string $to, ?int $ignoreIndex = null): void
    {
        if ($from === '/' || mb_strlen($from) > 300 || preg_match('/[\s<>"\'`\\\\]/', $from)) {
            throw new InvalidArgumentException('Type the old address as a path, e.g. /old-page or /blog/2019/hello.html (not the home page).');
        }
        $first = explode('/', trim($from, '/'))[0];
        if (in_array(mb_strtolower($first), $this->reservedSlugs(), true)) {
            throw new InvalidArgumentException("/{$first} belongs to the workspace and cannot be redirected.");
        }
        if ($to === '' || ! SiteLink::isAllowed($to) || ! preg_match('~^(/|https?://)~i', $to)) {
            throw new InvalidArgumentException('Send visitors to a site path such as /pricing or a full https:// address.');
        }
        $draft = $this->draft();
        $path = SiteContent::redirectPath($from);
        if ($path === SiteContent::redirectPath($to) && str_starts_with($to, '/')) {
            throw new InvalidArgumentException('A redirect cannot send an address to itself.');
        }
        foreach ($draft->pages() as $page) {
            if ('/'.trim((string) ($page['slug'] ?? ''), '/') === $path) {
                throw new InvalidArgumentException('The page “'.($page['title'] ?? '')."” is at {$from}. Move or remove the page first; a page always wins over a redirect.");
            }
        }
        $list = $draft->redirects();
        foreach ($list as $i => $existing) {
            if ($i !== $ignoreIndex && SiteContent::redirectPath((string) $existing['from']) === $path) {
                throw new InvalidArgumentException("{$from} is already redirected (to {$existing['to']}).");
            }
        }
        // Follow the chain from the target: it must never come back to this address.
        $map = [];
        foreach ($list as $i => $existing) {
            if ($i !== $ignoreIndex) {
                $map[SiteContent::redirectPath((string) $existing['from'])] = (string) $existing['to'];
            }
        }
        $next = $to;
        for ($hop = 0; $hop < 12 && str_starts_with($next, '/'); $hop++) {
            $key = SiteContent::redirectPath($next);
            if ($key === $path) {
                throw new InvalidArgumentException('That would make a loop: visitors would be sent round in circles.');
            }
            if (! array_key_exists($key, $map)) {
                break;
            }
            $next = $map[$key];
        }
    }

    /** @throws InvalidArgumentException */
    public function assertBlogBase(string $base): void
    {
        if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $base)) {
            throw new InvalidArgumentException('The blog address is one word or hyphenated words in lower case, e.g. blog or insights.');
        }
        if (in_array($base, $this->reservedSlugs(), true)) {
            throw new InvalidArgumentException("/{$base} is used by the workspace; choose another blog address.");
        }
        foreach ($this->draft()->pages() as $page) {
            if (explode('/', trim((string) ($page['slug'] ?? ''), '/'))[0] === $base) {
                throw new InvalidArgumentException('The page “'.($page['title'] ?? '')."” already uses /{$base}; choose another blog address or move that page.");
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    private function withRedirect(array $list, string $from, string $to, string $note): array
    {
        $path = SiteContent::redirectPath($from);
        $list = array_values(array_filter($list, fn ($r) => SiteContent::redirectPath((string) ($r['from'] ?? '')) !== $path));
        // Anything that pointed at the old address now goes straight to the new one (no chains).
        foreach ($list as $i => $r) {
            if (str_starts_with((string) ($r['to'] ?? ''), '/') && SiteContent::redirectPath((string) $r['to']) === $path) {
                $list[$i]['to'] = $to;
            }
        }
        $list[] = ['from' => $from, 'to' => $to, 'code' => 301, 'note' => $note];

        return $list;
    }

    /**
     * Whether Publish has something to do: a draft, or (on a fresh server where nothing was ever published) the default
     * site, so the first publish does not need a throw-away edit first.
     */
    public function canPublish(): bool
    {
        return $this->draftRevision() !== null || $this->live() === null;
    }

    /** Publish the draft (or the default site, on the first publish): it becomes the live site and the previous live copy becomes history. */
    public function publish(User $actor, ?string $note = null): WebsiteRevision
    {
        $revision = $this->locked(function () use ($actor, $note) {
            return DB::transaction(function () use ($actor, $note) {
                $draft = WebsiteRevision::query()->where('status', RevisionStatus::Draft->value)->oldest('id')->lockForUpdate()->first();
                if ($draft === null && WebsiteRevision::query()->where('status', RevisionStatus::Published->value)->doesntExist()) {
                    $draft = WebsiteRevision::query()->create(['status' => RevisionStatus::Draft, 'content' => SiteContent::normalise(SiteDefaults::content()), 'created_by' => $actor->id, 'updated_by' => $actor->id]);
                }
                if ($draft === null) {
                    throw new InvalidArgumentException('There are no unpublished changes.');
                }
                WebsiteRevision::query()->where('status', RevisionStatus::Published->value)->update(['status' => RevisionStatus::Archived->value]);
                $draft->forceFill([
                    'status' => RevisionStatus::Published, 'note' => filled($note) ? mb_substr(trim((string) $note), 0, 500) : null,
                    'published_by' => $actor->id, 'published_at' => now(), 'content' => SiteContent::normalise($draft->content ?? []),
                ])->save();

                return $draft;
            });
        });
        $this->forget();
        $this->record(AuditAction::StatusChange, $actor, ['status' => 'published', 'revision_id' => $revision->id, 'note' => $revision->note]);

        return $revision;
    }

    /** Throw the draft away: the editor shows the live site again. */
    public function discardDraft(User $actor): void
    {
        $deleted = WebsiteRevision::query()->where('status', RevisionStatus::Draft->value)->delete();
        if ($deleted > 0) {
            $this->record(AuditAction::Delete, $actor, ['status' => 'draft discarded']);
        }
    }

    /** Copy an earlier (or the live) revision into the draft, to review and publish again. */
    public function restore(WebsiteRevision $revision, User $actor): void
    {
        if ($revision->status === RevisionStatus::Draft) {
            return;
        }
        $this->mutateDraft($actor, fn () => SiteContent::normalise($revision->content ?? []), 'restore', "Revision #{$revision->id}", AuditAction::Restore);
    }

    /** @return Collection<int, WebsiteRevision> the live revision and earlier ones, newest first */
    public function history(int $limit = 25): Collection
    {
        return WebsiteRevision::query()->with(['publisher'])
            ->whereIn('status', [RevisionStatus::Published->value, RevisionStatus::Archived->value])
            ->orderByDesc('published_at')->orderByDesc('id')->limit($limit)->get();
    }

    /** @return list<string> the editor's area labels whose draft content differs from the live site */
    public function changedAreas(): array
    {
        $draft = $this->draftRevision();
        if ($draft === null) {
            return [];
        }
        $live = (new SiteContent($this->live()?->content ?? []))->toArray();
        $new = (new SiteContent($draft->content ?? []))->toArray();
        if ($this->live() === null) {
            return array_values(self::AREAS);
        }

        return array_values(array_map(fn (string $area) => self::AREAS[$area],
            array_filter(array_keys(self::AREAS), fn (string $area) => json_encode($live[$area] ?? null) !== json_encode($new[$area] ?? null))));
    }

    /** @throws InvalidArgumentException */
    public function assertSlugAllowed(string $slug): void
    {
        if ($slug === '') {
            return;
        }
        if (! preg_match('#^'.self::SLUG_PATTERN.'$#', $slug)) {
            throw new InvalidArgumentException('Use lower-case letters, numbers and hyphens, with up to three parts separated by "/" (e.g. product/payroll).');
        }
        $first = explode('/', $slug)[0];
        if (in_array($first, $this->reservedSlugs(), true)) {
            throw new InvalidArgumentException("/{$first} is used by the workspace; choose another address.");
        }
        $draft = $this->draft();
        if ($draft->blogEnabled() && $first === $draft->blogBase()) {
            throw new InvalidArgumentException("/{$first} is the blog's address (Blog settings); choose another address.");
        }
    }

    /** @return list<string> first path segments the workspace or public/ already uses */
    public function reservedSlugs(): array
    {
        $segments = collect(Route::getRoutes()->getRoutes())
            ->reject(fn ($route) => $route->getName() === 'website.page')
            ->map(fn ($route) => explode('/', trim($route->uri(), '/'))[0])
            ->filter(fn (string $segment) => $segment !== '' && ! str_starts_with($segment, '{'));

        return $segments->merge(self::PUBLIC_PATHS)->unique()->values()->all();
    }

    /** @param callable(array): array $change */
    private function mutateDraft(User $actor, callable $change, string $area, ?string $detail, AuditAction $action = AuditAction::SettingChanged): void
    {
        $this->locked(function () use ($actor, $change) {
            DB::transaction(function () use ($actor, $change) {
                $draft = WebsiteRevision::query()->where('status', RevisionStatus::Draft->value)->oldest('id')->lockForUpdate()->first();
                $base = $draft?->content ?? $this->live()?->content ?? SiteDefaults::content();
                $content = SiteContent::normalise($change(SiteContent::normalise($base)));
                if ($draft === null) {
                    WebsiteRevision::query()->create(['status' => RevisionStatus::Draft, 'content' => $content, 'created_by' => $actor->id, 'updated_by' => $actor->id]);
                } else {
                    $draft->forceFill(['content' => $content, 'updated_by' => $actor->id])->save();
                }
            });
        });
        $this->record($action, $actor, ['area' => self::AREAS[$area] ?? $area, 'detail' => $detail]);
    }

    /** One editor at a time changes the draft (a lock row, not a gap lock on an empty status range). */
    private function locked(callable $callback): mixed
    {
        return Cache::lock('humiq:website:draft', 15)->block(10, $callback);
    }

    /** @param list<array> $items */
    private function move(array $items, int $index, int $by): array
    {
        $items = array_values($items);
        $to = $index + $by;
        if (! array_key_exists($index, $items) || $to < 0 || $to >= count($items)) {
            return $items;
        }
        [$items[$index], $items[$to]] = [$items[$to], $items[$index]];

        return $items;
    }

    private function forget(): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove(self::MEMO);
        }
    }

    private function record(AuditAction $action, User $actor, array $metadata): void
    {
        $this->audit->record($action, 'website', null, [], null, entityLabel: 'Public website', actor: $actor,
            metadata: array_filter($metadata, fn ($v) => $v !== null), platform: true);
    }
}
