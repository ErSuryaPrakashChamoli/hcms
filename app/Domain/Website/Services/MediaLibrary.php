<?php

namespace App\Domain\Website\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Models\WebsiteMedia;
use App\Domain\Website\Models\WebsitePost;
use App\Domain\Website\Models\WebsiteRevision;
use App\Support\Storage\FileSafety;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The public website's image library (Platform → Public website → Media). Operators upload JPEG, PNG, WebP or GIF
 * pictures; the server checks the bytes (never the name or the browser's claim), refuses SVG and anything active, and
 * stores the file under a random key on the private disk. Visitors get it from /media/{key} (SiteController::media).
 * Photos lose their camera metadata (location, device) when the server can rewrite them. Pages, settings and posts refer
 * to an image by its key, so a picture that is in use cannot be deleted.
 */
final class MediaLibrary
{
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public const MAX_KB = 5120;

    public const MAX_SIDE = 8000;

    public const KEY_PATTERN = '[a-z0-9]{24}\.(?:jpg|png|webp|gif)';

    private const DIRECTORY = 'website-media';

    /** @var array<string, WebsiteMedia>|null */
    private ?array $memo = null;

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function disk(): string
    {
        return 'local';
    }

    /**
     * Add an uploaded image to the library.
     *
     * @throws InvalidArgumentException with a message for the operator
     */
    public function store(string $realPath, string $originalName, ?string $title, ?string $alt, User $actor): WebsiteMedia
    {
        $bytes = is_file($realPath) ? (int) filesize($realPath) : 0;
        if ($bytes <= 0) {
            throw new InvalidArgumentException('The file is empty.');
        }
        if ($bytes > self::MAX_KB * 1024) {
            throw new InvalidArgumentException('Images can be up to '.(self::MAX_KB / 1024).' MB. Make it smaller (about 2000 pixels wide is plenty) and upload it again.');
        }
        $mime = FileSafety::sniffFile($realPath);
        if ($mime === null || ! array_key_exists($mime, self::MIMES)) {
            throw new InvalidArgumentException('Upload a JPEG, PNG, WebP or GIF picture. SVG and other files are not accepted.');
        }
        $size = @getimagesize($realPath);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException('That file is not a picture the server can read.');
        }
        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            throw new InvalidArgumentException('That picture is too large ('.$size[0].' × '.$size[1].' pixels). Keep each side under '.self::MAX_SIDE.' pixels.');
        }

        $contents = $this->withoutMetadata($realPath, $mime) ?? (string) file_get_contents($realPath);
        $key = Str::lower(Str::random(24)).'.'.self::MIMES[$mime];
        $path = self::DIRECTORY.'/'.$key;
        Storage::disk(self::disk())->put($path, $contents);

        $title = filled($title) ? mb_substr(trim((string) $title), 0, 160) : self::titleFrom($originalName);
        $media = WebsiteMedia::query()->create([
            'key' => $key, 'title' => $title, 'alt' => filled($alt) ? mb_substr(trim((string) $alt), 0, 250) : null,
            'original_name' => mb_substr(basename($originalName), 0, 190), 'mime' => $mime, 'bytes' => strlen($contents),
            'width' => (int) $size[0], 'height' => (int) $size[1], 'path' => $path, 'uploaded_by' => $actor->id,
        ]);
        $this->memo = null;
        $this->record(AuditAction::Create, $actor, $media, ['title' => $title, 'mime' => $mime, 'width' => $size[0], 'height' => $size[1]]);

        return $media;
    }

    public function update(WebsiteMedia $media, string $title, ?string $alt, User $actor): void
    {
        $media->forceFill(['title' => mb_substr(trim($title), 0, 160) ?: $media->title, 'alt' => filled($alt) ? mb_substr(trim((string) $alt), 0, 250) : null])->save();
        $this->memo = null;
        $this->record(AuditAction::Update, $actor, $media, ['title' => $media->title]);
    }

    /** @throws InvalidArgumentException when the picture is still used somewhere */
    public function delete(WebsiteMedia $media, User $actor): void
    {
        $usages = $this->usages($media->key);
        if ($usages !== []) {
            throw new InvalidArgumentException('Still in use: '.implode('; ', array_slice($usages, 0, 4)).(count($usages) > 4 ? ' and more' : '').'. Replace it there first.');
        }
        Storage::disk(self::disk())->delete($media->path);
        $media->delete();
        $this->memo = null;
        $this->record(AuditAction::Delete, $actor, $media, ['title' => $media->title]);
    }

    /**
     * Where a picture is used: the draft and the live site (settings, pages, sections) and blog posts.
     *
     * @return list<string>
     */
    public function usages(string $key): array
    {
        $found = [];
        foreach (WebsiteRevision::query()->whereIn('status', ['draft', 'published'])->get() as $revision) {
            $label = $revision->status->value === 'draft' ? 'the draft' : 'the live site';
            $content = (array) ($revision->content ?? []);
            foreach ((array) ($content['pages'] ?? []) as $page) {
                if (is_array($page) && str_contains((string) json_encode($page), $key)) {
                    $found[] = 'page “'.($page['title'] ?? $page['slug'] ?? '').'” in '.$label;
                }
            }
            foreach (['site' => 'Site and brand', 'seo' => 'Search engines', 'header' => 'Header and menus', 'footer' => 'Footer', 'blog' => 'Blog settings'] as $section => $name) {
                if (str_contains((string) json_encode($content[$section] ?? null), $key)) {
                    $found[] = $name.' in '.$label;
                }
            }
        }
        foreach (WebsitePost::query()->where('cover', $key)->orWhere('body', 'like', '%'.$key.'%')->get(['id', 'title']) as $post) {
            $found[] = 'blog post “'.$post->title.'”';
        }

        return array_values(array_unique($found));
    }

    /** @return Collection<int, WebsiteMedia> newest first */
    public function all(?string $search = null): Collection
    {
        return WebsiteMedia::query()->with('uploader')
            ->when(filled($search), fn ($q) => $q->where(fn ($w) => $w->where('title', 'like', '%'.$search.'%')->orWhere('alt', 'like', '%'.$search.'%')->orWhere('original_name', 'like', '%'.$search.'%')))
            ->orderByDesc('id')->get();
    }

    /** A picture by its key (memoised for the request), or null when it is not in the library. */
    public function find(?string $key): ?WebsiteMedia
    {
        $key = trim((string) $key);
        if ($key === '' || ! preg_match('/^'.self::KEY_PATTERN.'$/', $key)) {
            return null;
        }
        if ($this->memo === null) {
            try {
                $this->memo = WebsiteMedia::query()->get()->keyBy('key')->all();
            } catch (Throwable) {
                $this->memo = [];
            }
        }

        return $this->memo[$key] ?? null;
    }

    /** The public address of a picture, or null when the key is unknown. */
    public function url(?string $key, bool $absolute = false): ?string
    {
        $media = $this->find($key);
        if ($media === null) {
            return null;
        }

        return $absolute ? route('website.media', ['key' => $media->key]) : route('website.media', ['key' => $media->key], false);
    }

    /**
     * Picker options (key => label with a small thumbnail), newest first.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return $this->all()->mapWithKeys(fn (WebsiteMedia $m) => [$m->key => self::optionLabel($m)])->all();
    }

    public static function optionLabel(WebsiteMedia $media): string
    {
        return '<span style="display:flex;align-items:center;gap:.6rem"><img src="'.e($media->url()).'" alt="" style="width:2.6rem;height:1.8rem;object-fit:cover;border-radius:.3rem;flex:none;background:#eee" loading="lazy">'
            .'<span>'.e($media->title).' <span style="opacity:.6;font-size:.85em">'.$media->width.'×'.$media->height.'</span></span></span>';
    }

    public static function titleFrom(string $originalName): string
    {
        $name = trim(preg_replace('/[_\-]+/', ' ', pathinfo($originalName, PATHINFO_FILENAME)) ?? '');

        return $name === '' ? 'Image' : mb_substr(Str::ucfirst($name), 0, 160);
    }

    /** The picture rewritten without camera metadata (EXIF, GPS), when Imagick is available; GIFs are kept as they are. */
    private function withoutMetadata(string $path, string $mime): ?string
    {
        if ($mime === 'image/gif' || ! class_exists(\Imagick::class)) {
            return null;
        }
        try {
            $image = new \Imagick($path);
            $orientation = $image->getImageOrientation();
            if (method_exists($image, 'autoOrient') && $orientation !== \Imagick::ORIENTATION_UNDEFINED && $orientation !== \Imagick::ORIENTATION_TOPLEFT) {
                $image->autoOrient();
            }
            $profiles = $image->getImageProfiles('icc', true);
            $image->stripImage();
            if (! empty($profiles['icc'])) {
                $image->profileImage('icc', $profiles['icc']);
            }
            $blob = $image->getImagesBlob();
            $image->clear();

            return $blob !== '' ? $blob : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function record(AuditAction $action, User $actor, WebsiteMedia $media, array $metadata): void
    {
        $this->audit->record($action, 'website', null, [], null, entityLabel: 'Website image “'.$media->title.'”', actor: $actor,
            metadata: ['media_id' => $media->id, 'key' => $media->key] + $metadata, platform: true);
    }
}
