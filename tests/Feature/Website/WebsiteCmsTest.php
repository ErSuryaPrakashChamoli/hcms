<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Enums\PostStatus;
use App\Domain\Website\Models\WebsiteEnquiry;
use App\Domain\Website\Models\WebsiteMedia;
use App\Domain\Website\Models\WebsitePost;
use App\Domain\Website\Notifications\WebsiteTeamInvitation;
use App\Domain\Website\Services\Enquiries;
use App\Domain\Website\Services\MediaLibrary;
use App\Domain\Website\Services\Posts;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Services\WebsiteTeam;
use App\Domain\Website\Support\SeoChecks;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\VideoEmbed;
use App\Domain\Website\Support\WebsiteAccess;
use App\Filament\Pages\PlatformWebsitePage;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/*
| The website CMS pass (2026-11-29): per-page SEO and structured data, redirects, the site's 404, the media library, the
| blog, tracking with consent, lead attribution, and the website team who sign in to the Website studio (/studio) only.
*/

beforeEach(function () {
    $this->operator = platformAdmin();
    $this->website = app(Website::class);
    Storage::fake(MediaLibrary::disk());
});

function liveSite(?callable $change = null): void
{
    $operator = test()->operator;
    $website = app(Website::class);
    $website->saveArea('site', ['enabled' => true], $operator);
    if ($change !== null) {
        $change($website, $operator);
    }
    $website->publish($operator, 'Test publish');
}

function uploadPicture(string $name = 'team.png', int $w = 600, int $h = 315, ?string $alt = 'Our team'): string
{
    $file = UploadedFile::fake()->image($name, $w, $h);

    return app(MediaLibrary::class)->store($file->getRealPath(), $name, null, $alt, test()->operator)->key;
}

function websiteMember(string $role = 'editor', array $extra = []): User
{
    $user = new User;
    $user->forceFill([
        'tenant_id' => null, 'is_platform_admin' => false, 'name' => 'Asha Writer', 'email' => 'asha'.uniqid().'@agency.example',
        'password' => 'Correct-horse-battery-9', 'status' => UserStatus::Active, 'email_verified_at' => now(),
        'website_role' => $role, 'website_permissions' => WebsiteAccess::ROLES[$role][2] ?? $extra, 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP',
    ] + $extra)->save();

    return $user;
}

// ------------------------------------------------------------------ SEO

it('prints share images, verification tags, the language and structured data, and honours a page hidden from search', function () {
    $share = uploadPicture('share.png', 1200, 630, 'HumIQ');
    liveSite(function (Website $website, $operator) use ($share) {
        $website->saveArea('seo', ['allow_indexing' => true, 'share_image' => $share, 'lang' => 'en-IN', 'org_name' => 'Markedge Technologies',
            'verify_google' => '<meta name="google-site-verification" content="abcDEF_123-x" />', 'x_handle' => '@humiq'], $operator);
        $website->saveArea('footer', ['social' => [['network' => 'linkedin', 'url' => 'https://www.linkedin.com/company/example']]], $operator);
        $pricing = $website->draft()->page('pricing');
        $website->savePage('pricing', ['noindex' => true, 'seo_description' => 'Plans </script><script>alert(1)</script>'] + $pricing, $operator);
    });

    $home = $this->get('/')->assertOk()->getContent();
    expect($home)
        ->toContain('<html lang="en-IN" data-ps-theme="navy_teal">')
        ->toContain('<meta name="google-site-verification" content="abcDEF_123-x">')
        ->toContain('<meta property="og:image" content="'.route('website.media', ['key' => $share]).'">')
        ->toContain('<meta name="twitter:site" content="@humiq">')
        ->toContain('"@type":"Organization"')->toContain('Markedge Technologies')
        ->toContain('"sameAs":["https://www.linkedin.com/company/example"]');

    $pricing = $this->get('/pricing')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow')->getContent();
    expect($pricing)->toContain('<meta name="robots" content="noindex, follow">')
        ->toContain('"@type":"BreadcrumbList"')
        ->not->toContain('</script><script>alert(1)')
        ->toContain('"@type":"FAQPage"');
    $this->get('/sitemap.xml')->assertOk()->assertDontSee(url('/pricing').'<', false)->assertSee(url('/about'), false);
});

it('scores a page on titles, description, main heading, share image and alt text', function () {
    $site = $this->website->draft();
    $page = ['slug' => 'landing', 'title' => 'X', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Hi']]]];
    $check = SeoChecks::page($site, $page);

    expect($check['issues'])->toContain('No search description of its own (the site description is used).')
        ->toContain('No main heading (H1): start the page with a Hero section.')
        ->and(collect($check['issues'])->contains(fn ($i) => str_starts_with($i, 'No share image')))->toBeTrue()
        ->and($check['score'])->toBeLessThan($check['total']);
});

// ------------------------------------------------------------------ Redirects and 404

it('redirects old addresses (keeping campaign tags), refuses loops, page clashes and workspace paths, and serves the site 404', function () {
    $this->website->saveRedirect(null, ['from' => '/Old-Pricing.html', 'to' => '/pricing', 'code' => 301], $this->operator);
    expect(fn () => $this->website->saveRedirect(null, ['from' => '/pricing', 'to' => '/about'], $this->operator))->toThrow(InvalidArgumentException::class, 'a page always wins')
        ->and(fn () => $this->website->saveRedirect(null, ['from' => '/admin/x', 'to' => '/'], $this->operator))->toThrow(InvalidArgumentException::class, 'belongs to the workspace')
        ->and(fn () => $this->website->saveRedirect(null, ['from' => '/a', 'to' => 'javascript:alert(1)'], $this->operator))->toThrow(InvalidArgumentException::class);
    $this->website->saveRedirect(null, ['from' => '/b', 'to' => '/c'], $this->operator);
    expect(fn () => $this->website->saveRedirect(null, ['from' => '/c', 'to' => '/b'], $this->operator))->toThrow(InvalidArgumentException::class, 'loop');
    liveSite();

    $this->get('/old-pricing.html?utm_source=newsletter')->assertStatus(301)->assertRedirect(url('/pricing').'?utm_source=newsletter');
    $this->get('/no-such-page')->assertNotFound()->assertSee('We could not find that page')->assertSee('ps-header', false);
    $this->get('/admin/definitely-missing')->assertNotFound()->assertDontSee('We could not find that page');
});

it('offers a redirect when a page moves or is removed', function () {
    $about = $this->website->draft()->page('about');
    $this->website->savePage('about', ['slug' => 'company'] + $about, $this->operator, redirectOld: true);
    expect($this->website->draft()->redirectFor('/about'))->toMatchArray(['to' => '/company', 'code' => 301]);

    $this->website->deletePage('company', $this->operator, '/');
    expect($this->website->draft()->redirectFor('/company')['to'])->toBe('/')
        ->and($this->website->draft()->redirectFor('/about')['to'])->toBe('/');
});

// ------------------------------------------------------------------ Media

it('keeps checked pictures in the media library, serves them, and refuses SVG and pictures still in use', function () {
    $key = uploadPicture();
    $this->get('/media/'.$key)->assertOk()->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    expect(fn () => app(MediaLibrary::class)->store($svg->getRealPath(), 'logo.svg', null, null, $this->operator))->toThrow(InvalidArgumentException::class, 'SVG');

    $this->website->saveArea('site', ['logo' => $key], $this->operator);
    $media = app(MediaLibrary::class)->find($key);
    expect(fn () => app(MediaLibrary::class)->delete($media, $this->operator))->toThrow(InvalidArgumentException::class, 'Site and brand in the draft');

    liveSite();
    $this->get('/')->assertSee('class="ps-brand-logo', false)->assertSee(route('website.media', ['key' => $key], false), false);
    $this->get('/media/aaaaaaaaaaaaaaaaaaaaaaaa.png')->assertNotFound();
});

it('uploads a picture from a picture field (the Site and brand logo) into the media library and picks it', function () {
    // Owner, 2026-12-09: "Upload a picture" beside Logo ended in a server error and stored nothing (one picture
    // arrives as the file itself, not a list).
    $this->actingAs($this->operator);
    $createLogo = TestAction::make('createOption')->schemaComponent('logo', schema: 'mountedActionSchema0');

    $page = Livewire::test(PlatformWebsitePage::class)->set('area', 'site')
        ->mountAction('editSite')
        ->mountAction($createLogo)
        ->setActionData(['files' => UploadedFile::fake()->image('humiq-logo.png', 400, 136), 'title' => 'HumIQ logo'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $media = WebsiteMedia::query()->sole();
    expect($media->title)->toBe('HumIQ logo')
        ->and($page->get('mountedActions.0.data.logo'))->toBe($media->key);

    // A picture the library refuses keeps the upload window open with the reason, instead of a server error.
    Livewire::test(PlatformWebsitePage::class)->set('area', 'site')
        ->mountAction('editSite')
        ->mountAction($createLogo)
        ->setActionData(['files' => UploadedFile::fake()->image('huge.png', 9000, 200)])
        ->callMountedAction()
        ->assertNotified('Not uploaded')
        ->assertActionMounted($createLogo);
    expect(WebsiteMedia::query()->count())->toBe(1);
});

// ------------------------------------------------------------------ Blog

it('publishes, schedules and lists blog posts, with categories, the feed and the sitemap', function () {
    $posts = app(Posts::class);
    $live = $posts->save(null, ['title' => 'Payroll checklist for 2027', 'category' => 'Payroll', 'tags' => ['payroll', 'checklist'], 'excerpt' => 'Everything to check.', 'body' => "## Before the run\n\nCheck <b>attendance</b>.", 'status' => 'published'], $this->operator);
    $posts->save(null, ['title' => 'Future news', 'status' => 'published', 'published_at' => now()->addWeek()->toDateTimeString()], $this->operator);
    $draft = $posts->save(null, ['title' => 'Secret draft', 'status' => 'draft'], $this->operator);
    expect(fn () => $posts->save(null, ['title' => 'x', 'slug' => 'category'], $this->operator))->toThrow(InvalidArgumentException::class);

    liveSite(function (Website $w, $op) {
        $w->saveArea('blog', ['enabled' => true, 'base' => 'insights'] + $w->draft()->blog(), $op);
        $w->saveArea('seo', ['allow_indexing' => true], $op);
    });

    $this->get('/insights')->assertOk()->assertSee('Payroll checklist for 2027')->assertDontSee('Future news')->assertDontSee('Secret draft');
    $this->get('/insights/category/payroll')->assertOk()->assertSee('Payroll checklist for 2027');
    $this->get('/insights/payroll-checklist-for-2027')->assertOk()
        ->assertSee('Before the run')->assertSee('&lt;b&gt;attendance&lt;/b&gt;', false)
        ->assertSee('"@type":"BlogPosting"', false)->assertSee('<meta property="og:type" content="article">', false);
    $this->get('/insights/secret-draft')->assertNotFound();
    $this->get('/feed.xml')->assertOk()->assertSee('Payroll checklist for 2027')->assertDontSee('Secret draft');
    $this->get('/sitemap.xml')->assertSee(url('/insights/payroll-checklist-for-2027'), false)->assertDontSee('future-news');

    $this->actingAs($this->operator)->get('/site-preview/insights/secret-draft')->assertOk()->assertSee('this post is draft');
    expect(fn () => $this->website->savePage(null, ['slug' => 'insights/about', 'title' => 'Clash', 'blocks' => []], $this->operator))
        ->toThrow(InvalidArgumentException::class, "blog's address");
    expect($live->fresh()->readingMinutes())->toBe(1);
});

// ------------------------------------------------------------------ Tracking, consent and leads

it('loads trackers only from valid identifiers, never in preview, with the consent banner', function () {
    expect(fn () => $this->website->saveArea('marketing', ['ga4_id' => '<script>'], $this->operator))->toThrow(InvalidArgumentException::class);
    liveSite(fn (Website $w, $op) => $w->saveArea('marketing', ['ga4_id' => 'g-ab12cd34ef', 'meta_pixel_id' => '1234567890', 'consent' => 'ask'], $op));

    $page = $this->get('/')->assertOk()->getContent();
    expect($page)->toContain('id="ps-track"')->toContain('"ga4_id":"G-AB12CD34EF"')->toContain('data-ps-consent')->toContain('data-ps-consent-open');
    $this->actingAs($this->operator)->get('/site-preview')->assertDontSee('id="ps-track"', false);
});

it('records where a lead came from and exports enquiries with formulas neutralised', function () {
    liveSite(fn (Website $w, $op) => $w->savePage('contact', ['blocks' => [['type' => 'contact', 'data' => ['heading' => 'Talk', 'phone' => 'hidden', 'work_email_only' => true]]]] + $w->draft()->page('contact'), $op));

    $this->from('/contact')->post('/enquiry', [
        'name' => '=HYPERLINK("x")', 'email' => 'cfo@acme.example', 'company' => 'Acme',
        'attribution' => json_encode(['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'spring', 'landing' => '/pricing', 'evil' => 'x']),
    ])->assertRedirect();

    $enquiry = WebsiteEnquiry::query()->latest('id')->firstOrFail();
    expect($enquiry->attribution)->toBe(['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'spring', 'landing' => '/pricing'])
        ->and(Enquiries::attributionSummary($enquiry->attribution))->toBe('google / cpc · spring');
    $csv = app(Enquiries::class)->csv(null, $this->operator);
    expect($csv)->toContain("\"'=HYPERLINK(\"\"x\"\")\"")->toContain('spring');
});

it('turns only YouTube and Vimeo links into privacy-friendly players', function () {
    expect(VideoEmbed::parse('https://youtu.be/dQw4w9WgXcQ')['embed'])->toStartWith('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
        ->and(VideoEmbed::parse('https://vimeo.com/123456789')['embed'])->toContain('dnt=1')
        ->and(VideoEmbed::parse('https://evil.example/watch?v=dQw4w9WgXcQ'))->toBeNull();
});

// ------------------------------------------------------------------ Website team

it('invites a website team member who chooses a password and becomes active', function () {
    Notification::fake();
    $member = app(WebsiteTeam::class)->invite('Ravi SEO', 'ravi@agency.example', WebsiteAccess::ROLES['seo'][2], $this->operator);
    expect($member->status)->toBe(UserStatus::Invited)->and($member->website_role)->toBe('seo')->and(WebsiteAccess::isMember($member))->toBeTrue();

    $url = null;
    Notification::assertSentTo($member, WebsiteTeamInvitation::class, function ($n) use (&$url) {
        $url = (fn () => $this->url)->call($n);

        return str_contains($url, '/studio/');
    });

    $token = Password::broker(WebsiteTeam::BROKER)->createToken($member);
    expect(app(WebsiteTeam::class)->reset($member->email, $token, 'Correct-horse-battery-9'))->toBeTrue();
    expect($member->fresh()->status)->toBe(UserStatus::Active)->and($member->fresh()->email_verified_at)->not->toBeNull();
    expect(fn () => app(WebsiteTeam::class)->invite('Dup', 'ravi@agency.example', ['content'], $this->operator))->toThrow(InvalidArgumentException::class, 'already has');
    expect(fn () => app(WebsiteTeam::class)->invite('X', 'x@agency.example', ['content'], websiteMember('manager')))->toThrow(InvalidArgumentException::class, 'Only platform operators');
});

function websiteInvitationToken(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return (string) ($query['token'] ?? '');
}

it('makes an invitation link to copy, and only the newest link works', function () {
    Notification::fake();
    $team = app(WebsiteTeam::class);
    $member = $team->invite('Meera Content', 'meera@agency.example', ['content'], $this->operator, sendEmail: false);
    Notification::assertNothingSent();

    $first = $team->invitationLink($member, $this->operator);
    $second = $team->invitationLink($member, $this->operator);
    expect($second)->toContain('/studio/')->toContain('meera%40agency.example')->not->toBe($first);
    expect(fn () => $team->invitationLink($member, websiteMember('manager')))->toThrow(InvalidArgumentException::class, 'Only platform operators');

    // Audited without the link itself.
    $events = AuditEvent::query()->withoutTenancy()->whereNull('tenant_id')->where('module', 'website')->where('actor_id', $this->operator->id)->get();
    expect($events->filter(fn ($e) => ($e->metadata['invitation'] ?? null) === 'link'))->toHaveCount(2)
        ->and($events->contains(fn ($e) => str_contains(json_encode($e->metadata), websiteInvitationToken($second))))->toBeFalse();

    expect($team->reset($member->email, websiteInvitationToken($first), 'Correct-horse-battery-9'))->toBeFalse()
        ->and($team->reset($member->email, websiteInvitationToken($second), 'Correct-horse-battery-9'))->toBeTrue()
        ->and($member->fresh()->status)->toBe(UserStatus::Active);
    expect(fn () => $team->invitationLink($member->fresh(), $this->operator))->toThrow(InvalidArgumentException::class, 'already chosen a password');
});

it('shows the invitation link on the Team tab when asked for, or when the e-mail could not be sent', function () {
    Notification::fake();
    $this->actingAs($this->operator);

    $page = Livewire::test(PlatformWebsitePage::class)->set('area', 'team')
        ->callAction('inviteMember', ['name' => 'Ravi SEO', 'email' => 'ravi@agency.example', 'role' => 'seo', 'permissions' => WebsiteAccess::ROLES['seo'][2], 'send' => 'link'])
        ->assertActionMounted('invitationLinkShown');
    $link = (string) $page->get('mountedActions')[0]['arguments']['link'];
    $ravi = User::query()->where('email', 'ravi@agency.example')->sole();
    expect($link)->toContain('/studio/')->and($ravi->status)->toBe(UserStatus::Invited);
    $page->assertMountedActionModalSee(['ravi@agency.example', WebsiteTeam::invitationHours().' hours']);
    Notification::assertNothingSent();

    // "Copy link" on the row makes a new one while they are still invited.
    $again = Livewire::test(PlatformWebsitePage::class)->set('area', 'team')->assertActionVisible('copyInviteLink', ['member' => $ravi->id])
        ->callAction('copyInviteLink', arguments: ['member' => $ravi->id])->assertActionMounted('invitationLinkShown');
    expect((string) $again->get('mountedActions')[0]['arguments']['link'])->not->toBe($link);

    // A mail server that refuses the sign-in: the member is still invited and the link is shown instead.
    Mail::extend('refusing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('535 5.7.8 authentication failed');
        }

        public function __toString(): string
        {
            return 'refusing://';
        }
    });
    config(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);
    Notification::swap(new ChannelManager(app()));
    Livewire::test(PlatformWebsitePage::class)->set('area', 'team')
        ->callAction('inviteMember', ['name' => 'Asha Writer', 'email' => 'asha@agency.example', 'role' => 'editor', 'permissions' => WebsiteAccess::ROLES['editor'][2], 'send' => 'email'])
        ->assertActionMounted('invitationLinkShown');
    expect(User::query()->where('email', 'asha@agency.example')->sole()->status)->toBe(UserStatus::Invited);

    // Not for someone who has chosen a password.
    Livewire::test(PlatformWebsitePage::class)->set('area', 'team')->assertActionHidden('copyInviteLink', ['member' => websiteMember('editor')->id]);
});

it('lets team members into the Website studio only, never the workspace', function () {
    $member = websiteMember('editor');

    expect($member->canAccessPanel(Filament::getPanel('studio')))->toBeTrue()
        ->and($member->canAccessPanel(Filament::getPanel('admin')))->toBeFalse()
        ->and(tenantUser(provisionTenant(), ['*'])->canAccessPanel(Filament::getPanel('studio')))->toBeFalse();

    $this->actingAs($member)->get('/admin')->assertForbidden();
    $this->actingAs($member)->get('/studio/website')->assertOk()->assertSee('Website studio');
    $this->actingAs($member)->get('/site-preview/pricing')->assertOk();

    app(WebsiteTeam::class)->remove($member, $this->operator);
    expect(WebsiteAccess::canEnter($member->fresh()))->toBeFalse()
        ->and($member->fresh()->canAccessPanel(Filament::getPanel('studio')))->toBeFalse();
});

it('shows each member only what their permissions allow', function () {
    Filament::setCurrentPanel(Filament::getPanel('studio'));
    $writer = websiteMember('editor');
    $this->actingAs($writer);

    $page = Livewire::test(PlatformWebsitePage::class);
    expect(array_keys($page->instance()->areas()))->toBe(['pages', 'blog', 'media', 'header', 'announcement', 'footer']);
    $page->assertActionHidden('publish')->assertActionHidden('editSeo')->assertActionHidden('editMarketing')->assertActionHidden('inviteMember')
        ->assertActionVisible('addPage');

    // A writer may not publish a post or change one that is live.
    $live = app(Posts::class)->save(null, ['title' => 'Live post', 'status' => 'published'], $this->operator);
    $page->set('area', 'blog')->assertActionHidden('publishPost', ['post' => $live->id])->assertActionHidden('editPost', ['post' => $live->id]);
    $page->callAction('addPost', ['title' => 'Writer draft', 'slug' => 'writer-draft', 'status' => 'published']);
    expect(WebsitePost::query()->where('slug', 'writer-draft')->first()->status)->toBe(PostStatus::Draft);

    // The SEO fields of a page stay as they were when a writer saves it.
    $this->website->savePage('pricing', ['seo_title' => 'Kept title'] + $this->website->draft()->page('pricing'), $this->operator);
    $page->set('area', 'pages')->callAction('editPage', ['title' => 'Pricing (edited)', 'slug' => 'pricing', 'status' => 'published'], ['slug' => 'pricing']);
    expect($this->website->draft()->page('pricing'))->toMatchArray(['title' => 'Pricing (edited)', 'seo_title' => 'Kept title']);

    // Every change is on the platform audit chain with the member as the actor.
    expect(AuditEvent::query()->withoutTenancy()->whereNull('tenant_id')->where('module', 'website')->where('actor_id', $writer->id)->exists())->toBeTrue();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('keeps the CMS sections and settings in the normalised document', function () {
    $content = SiteContent::normalise(['redirects' => [['from' => '/x', 'to' => '/y'], ['from' => '', 'to' => '/z'], 'junk']]);
    expect($content['redirects'])->toHaveCount(1)
        ->and($content['marketing']['consent'])->toBe('ask')
        ->and($content['blog']['enabled'])->toBeFalse()
        ->and($content['site'])->toHaveKeys(['logo', 'favicon', 'not_found_title']);
});
