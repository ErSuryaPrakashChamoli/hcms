<?php

namespace App\Http\Controllers\Website;

use App\Domain\Website\Models\WebsitePost;
use App\Domain\Website\Services\Enquiries;
use App\Domain\Website\Services\MediaLibrary;
use App\Domain\Website\Services\PhoneVerifications;
use App\Domain\Website\Services\Posts;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Support\PersonalEmailDomains;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteMeta;
use App\Domain\Website\Support\WebsiteAccess;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The public website (App\Domain\Website\Services\Website): the home page at "/", the operator's pages, the draft
 * preview for platform operators, robots.txt, the sitemap and the "talk to sales" form. Before the first publish (or
 * with the site switched off) "/" goes to the workspace sign-in as it always did and site pages are not found.
 *
 * Search engines (security invariant 118): every response stays noindex unless the operator turned on "Allow search
 * engines" for the website, and then only the published site pages say index; the workspace never does.
 *
 * CMS pass (2026-11-29): the blog (/{base}, /{base}/category/{name}, /{base}/{post}, /feed.xml), redirects for old
 * addresses (a page always wins over a redirect), the site's own 404 page, and pictures from the media library
 * (/media/{key}). The page route takes any path; a path that starts like a workspace route keeps the plain 404.
 */
final class SiteController extends Controller
{
    public function __construct(private readonly Website $website) {}

    public function home(Request $request): Response|RedirectResponse
    {
        if (! $this->website->isLive()) {
            return redirect('/admin');
        }

        return $this->resolve($this->website->published(), '', false, $request);
    }

    public function page(Request $request, string $slug): Response|RedirectResponse
    {
        abort_unless($this->website->isLive(), 404);
        $slug = trim($slug, '/');
        // Workspace paths (and files under public/) keep the plain 404 they always had.
        if (in_array(mb_strtolower(explode('/', $slug)[0]), $this->website->reservedSlugs(), true)) {
            abort(404);
        }

        return $this->resolve($this->website->published(), $slug, false, $request);
    }

    /** Platform operators see the draft (or the live site when there is no draft) exactly as visitors would, draft posts included. */
    public function preview(Request $request, string $slug = ''): Response|RedirectResponse
    {
        abort_unless(WebsiteAccess::canEnter($request->user()), 404);

        return $this->resolve($this->website->draft(), $slug, true, $request);
    }

    /** A picture from the media library. Keys are random and never reused, so browsers may keep it for a year. */
    public function media(string $key): BinaryFileResponse
    {
        $media = app(MediaLibrary::class)->find($key) ?? abort(404);
        $disk = Storage::disk(MediaLibrary::disk());
        abort_unless($disk->exists($media->path) && array_key_exists($media->mime, MediaLibrary::MIMES), 404);
        $headers = [
            'Content-Type' => $media->mime,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($this->website->isLive() && $this->website->published()->allowsIndexing()) {
            $headers['X-Robots-Tag'] = 'index';
        }

        return response()->file($disk->path($media->path), $headers);
    }

    /** The blog's RSS feed (newest 30 posts), for feed readers and newsletter tools. */
    public function feed(): Response
    {
        $site = $this->website->published();
        abort_unless($this->website->isLive() && $site->blogEnabled(), 404);
        $posts = WebsitePost::query()->visible()->where('noindex', false)->orderByDesc('published_at')->limit(30)->get();

        return response()->view('website.feed', ['site' => $site, 'posts' => $posts], 200, [
            'Content-Type' => 'application/rss+xml; charset=UTF-8',
        ]);
    }

    public function robots(): Response
    {
        $site = $this->website->published();
        if (! $this->website->isLive() || ! $site->allowsIndexing()) {
            $body = "# PeopleOS is a private HR platform: nothing here is for search engines (SaaS.11).\nUser-agent: *\nDisallow: /\n";
        } else {
            $lines = ['# The public website may be indexed (Platform → Public website → Search engines); the workspace never is.', 'User-agent: *'];
            foreach ($this->website->reservedSlugs() as $segment) {
                if (! in_array($segment, ['robots.txt', 'sitemap.xml', 'favicon.ico', 'favicon.svg', 'media', 'feed.xml'], true)) {
                    $lines[] = "Disallow: /{$segment}";
                }
            }
            $lines[] = 'Allow: /';
            $lines[] = 'Sitemap: '.url('/sitemap.xml');
            $body = implode("\n", $lines)."\n";
        }

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(Posts $posts): Response
    {
        $site = $this->website->published();
        abort_unless($this->website->isLive() && $site->allowsIndexing(), 404);
        $updated = $this->website->live()?->published_at?->toAtomString();

        $entries = [];
        foreach ($site->pages() as $page) {
            if (($page['status'] ?? 'published') !== 'published' || ($page['noindex'] ?? false) || ($page['hide_from_sitemap'] ?? false)) {
                continue;
            }
            $slug = trim((string) ($page['slug'] ?? ''), '/');
            $entries[] = ['loc' => url($slug === '' ? '/' : '/'.$slug), 'lastmod' => $updated];
        }
        if ($site->blogEnabled()) {
            $visible = WebsitePost::query()->visible()->where('noindex', false)->orderByDesc('published_at')->get(['slug', 'updated_at', 'published_at']);
            $entries[] = ['loc' => url('/'.$site->blogBase()), 'lastmod' => $visible->max('updated_at')?->toAtomString() ?? $updated];
            foreach (array_keys($posts->categories()) as $category) {
                $entries[] = ['loc' => url('/'.$site->blogBase().'/category/'.$category), 'lastmod' => null];
            }
            foreach ($visible as $post) {
                $entries[] = ['loc' => url('/'.$site->blogBase().'/'.$post->slug), 'lastmod' => $post->updated_at?->toAtomString()];
            }
        }

        return response()->view('website.sitemap', ['entries' => $entries], 200, [
            'Content-Type' => 'application/xml; charset=UTF-8', 'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function enquire(Request $request, Enquiries $enquiries, PhoneVerifications $phones): RedirectResponse
    {
        abort_unless($this->website->isLive(), 404);
        $back = url()->previous() !== url()->current() ? url()->previous() : url('/contact');
        $path = parse_url($back, PHP_URL_PATH);
        $path = is_string($path) ? $path : null;

        // A field people never see: a bot that fills it is thanked and ignored.
        if (filled($request->input('website'))) {
            return redirect()->to($back.'#contact')->with('website.enquiry_sent', true);
        }

        // The form's own rule for the mobile number (Platform → Public website → the contact block): verify (required and
        // checked with an SMS code, the default), optional or hidden. Name and work e-mail are always required.
        $contact = $this->website->published()->contactBlock($path !== null ? trim($path, '/') : null);
        $mode = SiteContent::phoneMode($contact);
        $data = $request->validateWithBag('enquiry', [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'company' => ['nullable', 'string', 'max:160'],
            'phone_country' => [$mode === 'hidden' ? 'nullable' : 'required_with:phone', Rule::in(array_keys(PhoneVerifications::COUNTRIES))],
            'phone' => [$mode === 'verify' ? 'required' : 'nullable', 'string', 'max:20', 'regex:/^[0-9()\-\s]{6,20}$/'],
            'phone_verification' => ['nullable', 'string', 'max:64'],
            'team_size' => ['nullable', Rule::in(array_keys(Enquiries::TEAM_SIZES))],
            'message' => ['nullable', 'string', 'max:2000'],
            'attribution' => ['nullable', 'string', 'max:4000'],
        ], ['phone.required' => 'Enter your mobile number.', 'email.required' => 'Enter your work e-mail address.'], ['team_size' => 'team size', 'phone' => 'mobile number', 'email' => 'work e-mail']);

        // Work e-mail only (the block's setting, on by default): free and throwaway providers are refused.
        if (PersonalEmailDomains::workOnly($contact) && PersonalEmailDomains::isPersonal((string) $data['email'], PersonalEmailDomains::parse($contact['blocked_domains'] ?? null))) {
            throw ValidationException::withMessages(['email' => PersonalEmailDomains::MESSAGE])->errorBag('enquiry');
        }

        $phone = null;
        $verified = false;
        if ($mode !== 'hidden' && filled($data['phone'] ?? null)) {
            $phone = $phones->normalise((string) ($data['phone_country'] ?? '+91'), (string) $data['phone']);
            if ($phone === null) {
                throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number.'])->errorBag('enquiry');
            }
            $verified = $phones->verifiedPhone($data['phone_verification'] ?? null) === $phone;
            if ($mode === 'verify' && ! $verified) {
                throw ValidationException::withMessages(['phone' => 'Verify your mobile number with the code we text you.'])->errorBag('enquiry');
            }
        }

        $enquiries->submit(['phone' => $phone, 'phone_verified' => $verified, 'attribution' => Enquiries::attribution($data['attribution'] ?? null)] + $data + ['interest' => $request->input('interest')], $request->ip(), $path);
        if ($verified) {
            $phones->consume((string) $data['phone_verification']);
        }

        return redirect()->to($back.'#contact')->with('website.enquiry_sent', true);
    }

    /** Text a one-time code to the visitor's mobile number (the contact form, before it is sent). */
    public function sendCode(Request $request, PhoneVerifications $phones): JsonResponse
    {
        abort_unless($this->website->isLive() || WebsiteAccess::canEnter($request->user()), 404);
        $data = $request->validate(['country' => ['required', 'string', 'max:5'], 'phone' => ['required', 'string', 'max:20']]);
        try {
            return response()->json($phones->send((string) $data['country'], (string) $data['phone'], $request->ip(), $this->website->published()->name()));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /** Check the code the visitor typed. */
    public function verifyCode(Request $request, PhoneVerifications $phones): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:64'], 'code' => ['required', 'string', 'max:12']]);
        try {
            $phones->verify((string) $data['token'], (string) $data['code']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['verified' => true]);
    }

    /**
     * What a path shows: a page, the blog, a redirect to the new address of an old one, or the site's 404. A page always
     * wins over a redirect; redirects keep the visitor's query string (campaign tags) and are not followed in preview.
     */
    private function resolve(SiteContent $site, string $slug, bool $preview, Request $request): Response|RedirectResponse
    {
        $slug = trim($slug, '/');
        if ($slug === '' || preg_match('#^'.Website::SLUG_PATTERN.'$#', $slug)) {
            $parts = explode('/', $slug);
            if ($slug !== '' && $parts[0] === $site->blogBase() && ($site->blogEnabled() || $preview)) {
                if (($response = $this->blog($site, $parts, $preview, $request)) !== null) {
                    return $response;
                }
            } elseif (($page = $site->page($slug, includeHidden: $preview)) !== null) {
                return $this->render('website.page', $site, SiteMeta::forPage($site, $page, $slug, $preview), $slug, $preview, ['page' => $page]);
            }
        }
        if (! $preview && ($redirect = $site->redirectFor('/'.$slug)) !== null) {
            $to = (string) $redirect['to'];
            $target = str_starts_with($to, '/') ? url($to) : $to;
            if (($query = $request->getQueryString()) !== null && ! str_contains($target, '?')) {
                $target .= '?'.$query;
            }

            return redirect()->away($target, (int) ($redirect['code'] ?? 301) === 302 ? 302 : 301);
        }
        abort_if($slug === '', 404);

        $response = $this->render('website.not-found', $site, SiteMeta::forNotFound($site), $slug, $preview);

        return $response->setStatusCode(404);
    }

    /** The blog's own pages: /{base}, /{base}/category/{category} and /{base}/{post}; null when there is no such page. */
    private function blog(SiteContent $site, array $parts, bool $preview, Request $request): ?Response
    {
        $posts = app(Posts::class);
        $number = max(1, (int) $request->query('page', '1'));
        $perPage = (int) ($site->blog()['per_page'] ?? 9);

        if (count($parts) === 1 || (count($parts) === 3 && $parts[1] === 'category')) {
            $category = count($parts) === 3 ? $parts[2] : null;
            $name = $category !== null ? $posts->categoryName($category) : null;
            if ($category !== null && $name === null) {
                return null;
            }
            $list = $posts->page($category, $perPage, $number);
            if ($number > 1 && $list->isEmpty()) {
                return null;
            }

            return $this->render('website.blog.index', $site, SiteMeta::forBlog($site, $name, $category, $number, $preview), implode('/', $parts), $preview, [
                'posts' => $list, 'categories' => $posts->categories(), 'category' => $category, 'categoryName' => $name,
            ]);
        }
        if (count($parts) === 2) {
            $post = $preview ? $posts->findAny($parts[1]) : $posts->findVisible($parts[1]);
            if ($post === null) {
                return null;
            }

            return $this->render('website.blog.post', $site, SiteMeta::forPost($site, $post, $preview), implode('/', $parts), $preview, [
                'post' => $post, 'related' => $posts->related($post),
            ]);
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, SiteContent $site, array $meta, string $slug, bool $preview, array $data = []): Response
    {
        $headers = [];
        if ($meta['indexable']) {
            $headers['X-Robots-Tag'] = 'index, follow';
        } elseif (! $preview && $meta['noindex_page'] && $site->allowsIndexing()) {
            $headers['X-Robots-Tag'] = 'noindex, follow';
        }
        if ($preview) {
            $headers['Cache-Control'] = 'no-store';
        }

        return response()->view($view, ['site' => $site, 'meta' => $meta, 'preview' => $preview, 'slug' => trim($slug, '/')] + $data, 200, $headers);
    }
}
