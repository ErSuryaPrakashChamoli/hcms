<?php

namespace App\Domain\Website\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Enums\PostStatus;
use App\Domain\Website\Models\WebsitePost;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Blog posts on the public website (Platform → Public website → Blog). A post is a draft until an operator publishes
 * it; a publish date in the future schedules it. Saving a published post updates it for visitors straight away, as in
 * every blog editor (the site-wide Publish button is for pages, menus and settings). Every change is audited on the
 * platform chain. Visitors see posts only while the blog is on (Blog settings) and the site is live.
 */
final class Posts
{
    public const SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** Words a post address cannot be: they are the blog's own pages. */
    public const RESERVED = ['category', 'page', 'feed', 'tag', 'search', 'author'];

    public function __construct(private readonly AuditRecorder $audit) {}

    /**
     * Create (null post) or update a post from the editor's form.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException with a message for the operator
     */
    public function save(?WebsitePost $post, array $data, User $actor): WebsitePost
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('Give the post a title.');
        }
        $slug = trim(mb_strtolower((string) ($data['slug'] ?? '')), '/');
        $slug = $slug === '' ? Str::slug($title) : $slug;
        $this->assertSlug($slug, $post?->id);

        $status = PostStatus::tryFrom((string) ($data['status'] ?? 'draft')) ?? PostStatus::Draft;
        $publishedAt = filled($data['published_at'] ?? null) ? Carbon::parse($data['published_at']) : null;
        if ($status === PostStatus::Published && $publishedAt === null) {
            $publishedAt = $post?->published_at ?? now();
        }

        $tags = collect(is_array($data['tags'] ?? null) ? $data['tags'] : explode(',', (string) ($data['tags'] ?? '')))
            ->map(fn ($t) => mb_substr(trim((string) (is_array($t) ? ($t['text'] ?? '') : $t)), 0, 40))->filter()->unique()->take(12)->values()->all();

        $before = $post?->only(['title', 'slug', 'status', 'published_at']);
        $post ??= new WebsitePost(['created_by' => $actor->id]);
        $post->fill([
            'slug' => $slug,
            'title' => mb_substr($title, 0, 160),
            'excerpt' => self::text($data['excerpt'] ?? null, 400),
            'body' => filled($data['body'] ?? null) ? mb_substr((string) $data['body'], 0, 100000) : null,
            'cover' => self::text($data['cover'] ?? null, 64),
            'category' => self::text($data['category'] ?? null, 60),
            'tags' => $tags === [] ? null : $tags,
            'author_name' => self::text($data['author_name'] ?? null, 80),
            'author_role' => self::text($data['author_role'] ?? null, 80),
            'status' => $status,
            'published_at' => $publishedAt,
            'featured' => (bool) ($data['featured'] ?? false),
            'seo_title' => self::text($data['seo_title'] ?? null, 70),
            'seo_description' => self::text($data['seo_description'] ?? null, 170),
            'noindex' => (bool) ($data['noindex'] ?? false),
            'updated_by' => $actor->id,
        ]);
        $created = ! $post->exists;
        $post->save();

        $this->record($created ? AuditAction::Create : AuditAction::Update, $actor, $post, [
            'state' => $post->stateLabel(), 'slug' => $post->slug,
            'before' => $before === null ? null : ['title' => $before['title'], 'slug' => $before['slug'], 'status' => $before['status']?->value],
        ]);

        return $post;
    }

    /** Publish now (or keep the scheduled date), or take a post back to draft. */
    public function setStatus(WebsitePost $post, PostStatus $status, User $actor): void
    {
        $post->forceFill([
            'status' => $status,
            'published_at' => $status === PostStatus::Published ? ($post->published_at ?? now()) : $post->published_at,
            'updated_by' => $actor->id,
        ])->save();
        $this->record(AuditAction::StatusChange, $actor, $post, ['state' => $post->stateLabel()]);
    }

    public function delete(WebsitePost $post, User $actor): void
    {
        $post->delete();
        $this->record(AuditAction::Delete, $actor, $post, ['slug' => $post->slug]);
    }

    /** A copy of a post as a new draft. */
    public function duplicate(WebsitePost $post, User $actor): WebsitePost
    {
        $slug = $post->slug.'-copy';
        for ($n = 2; WebsitePost::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $post->slug.'-copy-'.$n;
        }

        return $this->save(null, ['title' => $post->title.' (copy)', 'slug' => $slug, 'status' => 'draft', 'published_at' => null] + $post->only([
            'excerpt', 'body', 'cover', 'category', 'tags', 'author_name', 'author_role', 'seo_title', 'seo_description', 'noindex',
        ]), $actor);
    }

    /** @throws InvalidArgumentException */
    public function assertSlug(string $slug, ?int $ignoreId = null): void
    {
        if (! preg_match('/^'.self::SLUG_PATTERN.'$/', $slug) || mb_strlen($slug) > 120) {
            throw new InvalidArgumentException('Use lower-case letters, numbers and hyphens for the post address (e.g. payroll-checklist-2027).');
        }
        if (in_array($slug, self::RESERVED, true)) {
            throw new InvalidArgumentException("“{$slug}” is one of the blog's own pages; choose another address.");
        }
        if (WebsitePost::query()->where('slug', $slug)->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            throw new InvalidArgumentException("Another post already uses “{$slug}”.");
        }
    }

    // ------------------------------------------------------------------ Reading

    /** @return Collection<int, WebsitePost> every post for the editor, newest first */
    public function forEditor(string $filter = 'all', ?string $search = null): Collection
    {
        return WebsitePost::query()->with('editor')
            ->when($filter === 'draft', fn ($q) => $q->where('status', PostStatus::Draft->value))
            ->when($filter === 'published', fn ($q) => $q->visible())
            ->when($filter === 'scheduled', fn ($q) => $q->where('status', PostStatus::Published->value)->where('published_at', '>', now()))
            ->when(filled($search), fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', '%'.$search.'%')->orWhere('category', 'like', '%'.$search.'%')))
            ->orderByRaw('published_at IS NULL DESC')->orderByDesc('published_at')->orderByDesc('id')->get();
    }

    /** @return LengthAwarePaginator<int, WebsitePost> */
    public function page(?string $categorySlug, int $perPage, int $page = 1): LengthAwarePaginator
    {
        $query = WebsitePost::query()->visible()->orderByDesc('featured')->orderByDesc('published_at')->orderByDesc('id');
        if ($categorySlug !== null) {
            $name = $this->categoryName($categorySlug);
            $query->where('category', $name ?? '__none__');
        }

        return $query->paginate(max(1, min(48, $perPage)), ['*'], 'page', max(1, $page));
    }

    /** @return Collection<int, WebsitePost> */
    public function latest(int $count, ?string $category = null): Collection
    {
        return WebsitePost::query()->visible()
            ->when(filled($category), fn ($q) => $q->where('category', $category))
            ->orderByDesc('published_at')->orderByDesc('id')->limit(max(1, min(12, $count)))->get();
    }

    public function findVisible(string $slug): ?WebsitePost
    {
        return WebsitePost::query()->visible()->where('slug', $slug)->first();
    }

    public function findAny(string $slug): ?WebsitePost
    {
        return WebsitePost::query()->where('slug', $slug)->first();
    }

    /** @return Collection<int, WebsitePost> other visible posts, the same category first */
    public function related(WebsitePost $post, int $count = 3): Collection
    {
        $same = WebsitePost::query()->visible()->whereKeyNot($post->id)
            ->when(filled($post->category), fn ($q) => $q->where('category', $post->category))
            ->orderByDesc('published_at')->limit($count)->get();
        if ($same->count() >= $count) {
            return $same;
        }

        return $same->concat(WebsitePost::query()->visible()->whereKeyNot($post->id)->whereNotIn('id', $same->pluck('id'))
            ->orderByDesc('published_at')->limit($count - $same->count())->get());
    }

    /** @return array<string, array{name: string, count: int}> visible categories by slug */
    public function categories(): array
    {
        return WebsitePost::query()->visible()->whereNotNull('category')->get(['category'])
            ->groupBy('category')
            ->mapWithKeys(fn ($posts, $name) => [Str::slug((string) $name) => ['name' => (string) $name, 'count' => $posts->count()]])
            ->sortKeys()->all();
    }

    /** @return list<string> every category name used, for the editor's suggestions */
    public function categoryNames(): array
    {
        return WebsitePost::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->all();
    }

    public function categoryName(string $slug): ?string
    {
        return $this->categories()[$slug]['name'] ?? null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function record(AuditAction $action, User $actor, WebsitePost $post, array $metadata): void
    {
        $this->audit->record($action, 'website', null, [], null, entityLabel: 'Blog post “'.$post->title.'”', actor: $actor,
            metadata: array_filter(['post_id' => $post->id] + $metadata, fn ($v) => $v !== null), platform: true);
    }
}
