<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Compliance\Services\ComplianceRules;
use App\Domain\Website\Enums\EnquiryStatus;
use App\Domain\Website\Enums\RevisionStatus;
use App\Domain\Website\Models\WebsiteEnquiry;
use App\Domain\Website\Models\WebsiteRevision;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Support\CalculatorRules;
use App\Domain\Website\Support\SiteCatalogue;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteDefaults;
use App\Domain\Website\Support\SiteLink;
use App\Filament\Pages\PlatformWebsitePage;
use App\Support\Tenancy\TenantContext;
use Livewire\Livewire;

/*
| Public website (Platform → Public website): a platform-owned draft that operators preview and publish. Until the first
| publish "/" keeps going to the workspace sign-in; robots.txt keeps the whole platform out of search engines unless an
| operator allows indexing of the published site pages.
*/

beforeEach(function () {
    $this->operator = platformAdmin();
    $this->website = app(Website::class);
});

function publishWebsite(?callable $change = null): void
{
    $operator = test()->operator;
    $website = app(Website::class);
    $website->saveArea('site', ['enabled' => true], $operator);
    if ($change !== null) {
        $change($website, $operator);
    }
    $website->publish($operator, 'Test publish');
}

it('keeps "/" on the workspace sign-in and site pages unknown until the website is published', function () {
    $this->get('/')->assertRedirect('/admin');
    $this->get('/pricing')->assertNotFound();
    $this->get('/sitemap.xml')->assertNotFound();
    $this->get('/robots.txt')->assertOk()->assertSee("User-agent: *\nDisallow: /", false);
});

it('publishes the default site on a fresh server without a throw-away edit first, then needs a draft', function () {
    expect($this->website->canPublish())->toBeTrue();

    $this->website->publish($this->operator, 'First publish');

    $this->get('/')->assertOk()->assertSee(SiteDefaults::content()['site']['tagline']);
    expect(WebsiteRevision::query()->where('status', RevisionStatus::Published->value)->count())->toBe(1)
        ->and($this->website->canPublish())->toBeFalse();
    expect(fn () => $this->website->publish($this->operator))->toThrow(InvalidArgumentException::class, 'There are no unpublished changes.');
});

it('serves the published home page with its menus, mega-menu links and footer', function () {
    publishWebsite();

    $this->get('/')->assertOk()
        ->assertSee('The operating system for', false)
        ->assertSee('everyone at work.')
        ->assertSee('data-ps-menu', false)
        ->assertSee('Payroll')->assertSee('Guided runs, payslips, structures')
        ->assertSee('href="/product/payroll"', false)
        ->assertSee('Book a demo')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

it('draws the Tools menu card an illustration, and keeps a card without one together at the top', function () {
    publishWebsite();
    $html = $this->get('/')->assertOk()->getContent();
    expect($html)->toContain('ps-mega-visual is-tools')->toContain('ps-v-tools');

    // The Resources card has no illustration: it is the plain kind (link right under its words).
    $resources = substr($html, strpos($html, 'The HR glossary') - 400, 400);
    expect($resources)->toContain('ps-mega-feature is-plain');
});

it('gives saved copies of the site the Tools illustration only where the card is still the shipped one', function () {
    $menus = SiteDefaults::content()['header']['menus'];
    $tools = array_search('Tools', array_column($menus, 'label'), true);
    $withVisual = function (string $visual, string $eyebrow = 'Free HR tools') use ($menus, $tools) {
        $menus[$tools]['feature']['visual'] = $visual;
        $menus[$tools]['feature']['eyebrow'] = $eyebrow;

        return WebsiteRevision::query()->create(['status' => RevisionStatus::Archived, 'content' => ['header' => ['menus' => $menus]]]);
    };
    $shipped = $withVisual('none');
    $reworded = $withVisual('none', 'Our free tools');
    $chosen = $withVisual('payroll');

    (require database_path('migrations/2027_02_15_100001_give_tools_menu_card_its_illustration.php'))->up();

    $visual = fn (WebsiteRevision $r) => $r->fresh()->content['header']['menus'][$tools]['feature']['visual'];
    expect($visual($shipped))->toBe('tools')
        ->and($visual($reworded))->toBe('none')
        ->and($visual($chosen))->toBe('payroll');
});

it('shows the footer contact cards only when set and the company social profiles by default, dropping unsafe profile links', function () {
    publishWebsite();
    // Owner, 2026-11-29: the footer starts with Markedge's own profiles (as listed on markedgetechnologies.com).
    expect($this->get('/')->assertOk()->getContent())
        ->not->toContain('ps-footer-contact')
        ->toContain('class="ps-social"')
        ->toContain('href="https://www.linkedin.com/company/markedge-technologies-private-limited/home/"')
        ->toContain('href="https://x.com/MarkedgeTech"')
        ->toContain('href="https://www.youtube.com/@MARKEDGE-TECHNO"')
        ->toContain('href="https://www.instagram.com/markedgetechnologies/"')
        ->toContain('href="https://www.facebook.com/markedgetechnologies"');

    $this->website->saveArea('site', ['contact_email' => 'sales@example.com', 'contact_phone' => '+91 98765 43210'], $this->operator);
    $this->website->saveArea('footer', ['social' => [
        ['network' => 'linkedin', 'url' => 'https://www.linkedin.com/company/example'],
        ['network' => 'youtube', 'url' => 'javascript:alert(1)'],
    ]], $this->operator);
    $this->website->publish($this->operator);

    expect($this->get('/')->assertOk()->getContent())
        ->toContain('href="mailto:sales@example.com"')
        ->toContain('href="tel:+919876543210"')
        ->toContain('+91 98765 43210')
        ->toContain('href="https://www.linkedin.com/company/example" target="_blank" rel="noopener noreferrer" aria-label="HumIQ on LinkedIn"')
        ->not->toContain('on YouTube')
        ->not->toContain('x.com/MarkedgeTech')
        ->not->toContain('javascript:alert');
});

it('renders every default page without errors', function () {
    publishWebsite();

    foreach (app(Website::class)->published()->publishedSlugs() as $slug) {
        $this->get('/'.$slug)->assertOk();
    }
    expect(count(SiteDefaults::pages()))->toBeGreaterThan(30);
});

it('links every default menu and footer path to a page that exists', function () {
    $site = new SiteContent(SiteDefaults::content());
    $slugs = $site->publishedSlugs();
    $paths = [];
    foreach ($site->menus() as $menu) {
        $paths[] = $menu['url'] ?? '';
        foreach ($menu['columns'] ?? [] as $column) {
            foreach ($column['links'] as $link) {
                $paths[] = $link['url'];
            }
        }
        $paths[] = $menu['feature']['cta_url'] ?? '';
        $paths[] = $menu['footer_link_url'] ?? '';
    }
    foreach ($site->section('footer')['columns'] as $column) {
        foreach ($column['links'] as $link) {
            $paths[] = $link['url'];
        }
    }
    foreach ($site->pages() as $page) {
        foreach ($page['blocks'] as $block) {
            foreach (['primary_url', 'secondary_url', 'cta_url'] as $key) {
                $paths[] = $block['data'][$key] ?? '';
            }
            foreach ($block['data']['items'] ?? [] as $item) {
                $paths[] = $item['url'] ?? '';
            }
        }
    }

    $missing = collect($paths)->filter(fn ($p) => is_string($p) && str_starts_with($p, '/') && ! str_starts_with($p, '/admin'))
        ->map(fn ($p) => trim($p, '/'))->unique()->reject(fn ($p) => in_array($p, $slugs, true))->values()->all();

    expect($missing)->toBe([]);
});

it('never shows draft changes to visitors before publish, and shows them after', function () {
    publishWebsite();
    $this->website->saveArea('announcement', ['enabled' => true, 'text' => 'Draft-only announcement'], $this->operator);

    $this->get('/')->assertOk()->assertDontSee('Draft-only announcement');
    expect($this->website->changedAreas())->toBe(['Announcement bar']);

    $this->website->publish($this->operator);
    $this->get('/')->assertOk()->assertSee('Draft-only announcement');
    expect(WebsiteRevision::query()->where('status', RevisionStatus::Archived->value)->count())->toBe(1)
        ->and($this->website->draftRevision())->toBeNull();
});

it('lets platform operators preview the draft, including hidden pages, but nobody else', function () {
    $this->website->savePage(null, ['slug' => 'secret-launch', 'title' => 'Launch', 'status' => 'hidden', 'blocks' => [
        ['type' => 'hero', 'data' => ['title' => 'Coming soon', 'tone' => 'light', 'visual' => 'none']],
    ]], $this->operator);

    $this->get('/site-preview/secret-launch')->assertRedirect('/login');
    $tenant = provisionTenant();
    $this->actingAs(tenantUser($tenant, ['*']))->get('/site-preview/secret-launch')->assertNotFound();

    $this->actingAs($this->operator)->get('/site-preview/secret-launch')
        ->assertOk()->assertSee('Coming soon')->assertSee('Preview')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    publishWebsite();
    $this->get('/secret-launch')->assertNotFound();
});

it('refuses page addresses that would shadow the workspace or another page', function () {
    expect(fn () => $this->website->savePage(null, ['slug' => 'admin/settings', 'title' => 'x', 'blocks' => []], $this->operator))
        ->toThrow(InvalidArgumentException::class, 'used by the workspace')
        ->and(fn () => $this->website->savePage(null, ['slug' => 'api', 'title' => 'x', 'blocks' => []], $this->operator))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->website->savePage(null, ['slug' => 'Bad Slug!', 'title' => 'x', 'blocks' => []], $this->operator))
        ->toThrow(InvalidArgumentException::class, 'lower-case')
        ->and(fn () => $this->website->savePage(null, ['slug' => 'pricing', 'title' => 'x', 'blocks' => []], $this->operator))
        ->toThrow(InvalidArgumentException::class, 'already uses /pricing');
});

it('keeps workspace routes ahead of site pages', function () {
    publishWebsite();
    $this->get('/admin/login')->assertOk()->assertSee('Sign in');
    $this->get('/up')->assertOk();
});

it('escapes operator text and drops unsafe links', function () {
    publishWebsite(function (Website $website, $operator) {
        $website->savePage('', ['slug' => '', 'title' => 'Home', 'status' => 'published', 'blocks' => [
            ['type' => 'hero', 'data' => ['title' => '<script>alert(1)</script>', 'primary_label' => 'Go', 'primary_url' => 'javascript:alert(1)', 'tone' => 'ink', 'visual' => 'none']],
            ['type' => 'text', 'data' => ['heading' => 'Notes', 'body' => '**Bold** <img src=x onerror=alert(1)> [x](javascript:alert(2))']],
        ]], $operator);
    });

    $html = $this->get('/')->assertOk()->getContent();
    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->not->toContain('javascript:alert')
        ->and($html)->not->toContain('<img src=x')
        ->and($html)->toContain('<strong>Bold</strong>');

    expect(SiteLink::href('//evil.example'))->toBe('#')
        ->and(SiteLink::href('data:text/html,x'))->toBe('#')
        ->and(SiteLink::href('/product/payroll'))->toBe('/product/payroll')
        ->and(SiteLink::href('https://example.com/a'))->toBe('https://example.com/a')
        ->and(SiteLink::href('mailto:sales@example.com'))->toBe('mailto:sales@example.com');
});

it('lets search engines in only when the operator allows it, and never into the workspace', function () {
    publishWebsite(fn (Website $website, $operator) => $website->saveArea('seo', ['allow_indexing' => true], $operator));

    $this->get('/pricing')->assertOk()->assertHeader('X-Robots-Tag', 'index, follow');
    $robots = $this->get('/robots.txt')->assertOk()->getContent();
    expect($robots)->toContain('Disallow: /admin')->toContain('Disallow: /api')->toContain('Allow: /')->toContain('Sitemap:')
        ->and($robots)->not->toContain("Disallow: /\n");
    $this->get('/sitemap.xml')->assertOk()->assertSee(url('/product/payroll'), false);
    $this->get('/admin/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

it('switches the site off without unpublishing it', function () {
    publishWebsite(fn (Website $website, $operator) => $website->saveArea('site', ['enabled' => false], $operator));

    $this->get('/')->assertRedirect('/admin');
    $this->get('/pricing')->assertNotFound();
});

it('records enquiries from the contact form, ignoring bots, and lets operators work them', function () {
    publishWebsite();

    $code = $this->postJson('/enquiry/code', ['country' => '+91', 'phone' => '98765 43210'])->assertOk()->json();
    $this->postJson('/enquiry/code/verify', ['token' => $code['token'], 'code' => $code['debug_code']])->assertOk();
    $this->from('/contact')->post('/enquiry', ['name' => 'Priya N', 'email' => 'priya@example.com', 'company' => 'Example Co', 'team_size' => '51-200', 'message' => 'Demo please',
        'phone_country' => '+91', 'phone' => '98765 43210', 'phone_verification' => $code['token']])
        ->assertRedirect('/contact#contact');
    $this->from('/contact')->post('/enquiry', ['name' => 'Bot', 'email' => 'bot@example.com', 'website' => 'http://spam.example'])->assertRedirect();
    $this->from('/contact')->post('/enquiry', ['name' => '', 'email' => 'not-an-email'])->assertSessionHasErrorsIn('enquiry', ['name', 'email']);

    $enquiry = WebsiteEnquiry::query()->sole();
    expect($enquiry->email)->toBe('priya@example.com')->and($enquiry->source_path)->toBe('/contact')
        ->and($enquiry->ip_hash)->not->toBe('127.0.0.1')->and($enquiry->status)->toBe(EnquiryStatus::New);

    $this->get('/contact')->assertOk();
    $this->actingAs($this->operator);
    Livewire::test(PlatformWebsitePage::class, ['area' => 'enquiries'])
        ->assertSee('Priya N')
        ->callAction('enquiryStatus', ['status' => 'contacted'], ['enquiry' => $enquiry->id])
        ->assertNotified('Enquiry updated');
    expect($enquiry->fresh()->status)->toBe(EnquiryStatus::Contacted);
});

it('shows the real text of a list of lines in the page editor, and stores it in the shape the site reads', function () {
    $this->actingAs($this->operator);
    $page = Livewire::test(PlatformWebsitePage::class)->mountAction('editPage', ['slug' => 'pricing']);
    $blocks = $page->instance()->mountedActions[0]['data']['blocks'];
    $block = collect($blocks)->search(fn (array $b) => $b['type'] === 'pricing');
    $plan = collect($blocks[$block]['data']['plans'])->keys()->first();
    $lines = $blocks[$block]['data']['plans'][$plan]['features'];
    expect(collect($lines)->pluck('text')->all())->toBe(['Core HR and organisation', 'Attendance and leave', 'Employee self-service', 'Holiday library', 'Data import with format guides']);

    // A line added to a shallower list (the proof points), as a person does in the editor. (Livewire lets a browser set
    // fields at most ten levels deep; a plan's lines are eleven, so they are only shown and kept here.)
    $hero = collect($blocks)->search(fn (array $b) => $b['type'] === 'hero');
    $page->set("mountedActions.0.data.blocks.{$hero}.data.chips.added.text", 'Typed in the editor')
        ->callMountedAction()->assertHasNoActionErrors()->assertNotified('Page saved to the draft');

    $stored = collect($this->website->draft()->page('pricing')['blocks']);
    expect($stored->firstWhere('type', 'hero')['data']['chips'])->toBe([['text' => 'Typed in the editor']])
        ->and(collect($stored->firstWhere('type', 'pricing')['data']['plans'])->first()['features'])
        ->toBe([['text' => 'Core HR and organisation'], ['text' => 'Attendance and leave'], ['text' => 'Employee self-service'], ['text' => 'Holiday library'], ['text' => 'Data import with format guides']]);

    // A line an older version stored as plain text is shown and put right by the next save.
    $draft = $this->website->draft()->page('pricing');
    foreach ($draft['blocks'] as $n => $b) {
        if ($b['type'] === 'pricing') {
            $draft['blocks'][$n]['data']['plans'][0]['features'] = [['text' => 'Core HR'], 'Plain text'];
        }
    }
    $this->website->savePage('pricing', $draft, $this->operator);
    Livewire::test(PlatformWebsitePage::class)->callAction('editPage', [], ['slug' => 'pricing'])->assertHasNoActionErrors();
    expect(collect(collect($this->website->draft()->page('pricing')['blocks'])->firstWhere('type', 'pricing')['data']['plans'])->first()['features'])->toBe([['text' => 'Core HR'], ['text' => 'Plain text']]);
});

it('is a platform-only editor that saves to the draft, publishes and restores, all audited', function () {
    $tenant = provisionTenant();
    $this->actingAs(tenantUser($tenant, ['*']))->get(PlatformWebsitePage::getUrl())->assertForbidden();

    $this->actingAs($this->operator)->get(PlatformWebsitePage::getUrl())->assertOk()->assertSee('Public website')->assertSee('Not live');

    Livewire::test(PlatformWebsitePage::class)
        ->callAction('editAnnouncement', ['enabled' => true, 'badge' => 'Hi', 'text' => 'Fresh news', 'link_label' => '', 'link_url' => ''])
        ->assertNotified('Announcement bar saved to the draft')
        ->callAction('addMenu', ['label' => 'Resources', 'url' => '/about', 'columns' => [], 'feature' => ['enabled' => false]])
        ->assertNotified('Menu added to the draft')
        ->callAction('editPage', ['title' => 'Pricing and plans', 'slug' => 'pricing', 'status' => 'published'], ['slug' => 'pricing'])
        ->assertNotified('Page saved to the draft')
        ->callAction('publish', ['note' => 'First launch'])
        ->assertNotified('The website is published');

    $site = $this->website->published();
    expect($site->section('announcement')['text'])->toBe('Fresh news')
        ->and(collect($site->menus())->pluck('label')->last())->toBe('Resources')
        ->and($site->page('pricing')['title'])->toBe('Pricing and plans')
        ->and($site->page('pricing')['blocks'])->not->toBeEmpty();
    $this->get('/')->assertOk()->assertSee('Fresh news')->assertSee('Resources');

    // Change, publish, then restore the first version into the draft.
    $this->website->saveArea('announcement', ['text' => 'Second news'], $this->operator);
    $this->website->publish($this->operator);
    $first = WebsiteRevision::query()->where('note', 'First launch')->sole();
    Livewire::test(PlatformWebsitePage::class, ['area' => 'history'])->callAction('restore', [], ['revision' => $first->id]);
    expect($this->website->draft()->section('announcement')['text'])->toBe('Fresh news')
        ->and($this->website->published()->section('announcement')['text'])->toBe('Second news');

    $events = AuditEvent::query()->withoutTenancy()->whereNull('tenant_id')->where('module', 'website')->get();
    expect($events->count())->toBeGreaterThanOrEqual(6)
        ->and($events->pluck('actor_id')->unique()->all())->toBe([$this->operator->id]);
});

it('reorders and removes menus, and refuses to remove the home page', function () {
    $labels = fn () => collect($this->website->draft()->menus())->pluck('label')->all();
    expect($labels())->toBe(['Product', 'Solutions', 'AI for HR', 'Pricing', 'Resources', 'Tools']);

    $this->website->moveMenu(3, -1, $this->operator);
    expect($labels())->toBe(['Product', 'Solutions', 'Pricing', 'AI for HR', 'Resources', 'Tools']);
    $this->website->deleteMenu(5, $this->operator);
    expect($labels())->toBe(['Product', 'Solutions', 'Pricing', 'AI for HR', 'Resources']);

    expect(fn () => $this->website->deletePage('', $this->operator))->toThrow(InvalidArgumentException::class, 'home page');
});

it('offers free letter generators and calculators that work in the browser', function () {
    publishWebsite();

    $this->get('/tools')->assertOk()->assertSee('Offer letter')->assertSee('Gratuity calculator');
    $this->get('/tools/offer-letter')->assertOk()
        ->assertSee('data-ps-letter', false)
        ->assertSee('data-field="candidate_name"', false)
        ->assertSee('data-field="joining_date"', false)
        ->assertSee('type="date"', false)
        ->assertSee('Stays in your browser');
    foreach (['gratuity-calculator' => 'gratuity', 'ctc-calculator' => 'ctc', 'leave-encashment-calculator' => 'leave_encashment', 'notice-period-calculator' => 'notice'] as $slug => $kind) {
        $this->get("/tools/{$slug}")->assertOk()->assertSee('data-ps-calc="'.$kind.'"', false);
    }
    $this->get('/ai')->assertOk()->assertSee('Secrets never leave');
    $this->get('/resources/glossary')->assertOk()->assertSee('Cost to company (CTC)');
    $this->get('/')->assertOk()->assertSee('href="/admin/login"', false)->assertSee('Log in');
});

it('opens Log in in a new tab from the header, the mobile menu and the footer', function () {
    publishWebsite();

    $html = $this->get('/')->assertOk()->getContent();
    $login = preg_quote(url('/admin/login'), '~');

    expect(preg_match_all('~href="'.$login.'" target="_blank" rel="noopener"~', $html))->toBe(2)
        ->and($html)->toMatch('~<a href="/admin/login"\s+target="_blank" rel="noopener"\s*>Log in</a>~')
        ->and(SiteLink::isSignIn('/admin/login'))->toBeTrue()
        ->and(SiteLink::isSignIn('/pricing'))->toBeFalse();
});

it('works out the CTC calculator on the ₹25,000 PF ceiling, with ESI and a PF opt-out', function () {
    // The calculator reads each state's PT and LWF rule version from the platform's pack.
    app(TenantContext::class)->bypass(fn () => app(ComplianceRules::class)->sync());
    publishWebsite();

    $html = $this->get('/tools/ctc-calculator')->assertOk()
        ->assertSee('Restrict PF to the ₹25,000 wage ceiling')
        ->assertSee('data-field="pf_opt_out"', false)->assertSee('Employee has opted out of PF')
        ->assertSee('data-field="esi_on"', false)->assertSee('data-field="esi_disability"', false)
        ->assertSee('the EPFO wage ceiling from 17 September 2026')
        // Owner, 2026-11-28: ESI on wages under the Labour Codes, not gross; PT and LWF only once the state is chosen.
        ->assertSee('PF, ESI and gratuity are worked out on wages as the Labour Codes define them, not on gross')
        ->assertSee('ESI covers such wages of ₹21,000 a month or less (₹25,000 for a person with a disability)')
        ->assertSee('data-field="state"', false)->assertSee('Choose a state to include professional tax and LWF')
        ->assertSee('Uttar Pradesh — no PT, no LWF')->assertSee('Karnataka — PT and LWF')
        // Owner, 2026-11-29: the state opens as a readable, searchable picker (site.js), with PT/LWF shown as chips.
        ->assertSee('data-field="state" data-ps-picker', false)
        ->assertSee('data-name="Karnataka" data-tags="PT,LWF"', false)->assertSee('data-name="Uttar Pradesh" data-tags=""', false)
        ->assertDontSee('data-field="pt"', false)
        ->assertDontSee('₹15,000')
        ->getContent();
    $states = CalculatorRules::states();
    expect($html)->toContain('data-rules="'.e(json_encode(CalculatorRules::ctc())).'"')->toContain('data-states="'.e(json_encode($states)).'"')
        ->and(CalculatorRules::ctc())->toMatchArray(['pf_rate' => 0.12, 'pf_ceiling' => 25000, 'esi_employee' => 0.0075, 'esi_employer' => 0.0325, 'esi_ceiling' => 21000, 'esi_ceiling_disability' => 25000, 'esi_exempt_daily' => 176, 'code_share' => 0.5])
        ->and($states['UP'])->toMatchArray(['pt' => false, 'lwf' => false])
        ->and($states['OD']['pt'])->toBeFalse()                       // repealed from 1 Apr 2026
        ->and($states['KA']['pt']['slabs'])->toBe([[24999, 0], [null, 200]])
        ->and($states['MH']['lwf'])->toMatchArray(['months' => [6, 12], 'employee_amount' => 25, 'employer_amount' => 75])
        ->and($states['ML']['pt'])->toBeNull();                       // levies PT; no rule version held yet
});

it('replaces the outdated ₹15,000 CTC note on a published page but keeps an operator\'s own note', function () {
    $outdated = 'An illustration only. Employer and employee PF are 12% of basic (optionally on a basic capped at ₹15,000 a month); gratuity, when included in CTC, is taken as 4.81% of basic. Professional tax varies by state. Income tax is not deducted here: it depends on the employee\'s regime and declarations.';
    $withNote = function (string $note): array {
        $page = (new SiteContent(SiteDefaults::content()))->page('tools/ctc-calculator', true);
        $page['blocks'][0]['data']['note'] = $note;

        return $page;
    };

    publishWebsite(fn (Website $website, $operator) => $website->savePage('tools/ctc-calculator', $withNote($outdated), $operator));
    $this->get('/tools/ctc-calculator')->assertOk()->assertDontSee('₹15,000')->assertSee('PF is compulsory when PF wages are ₹25,000 a month or less');

    publishWebsite(fn (Website $website, $operator) => $website->savePage('tools/ctc-calculator', $withNote('Our payroll team can explain these figures.'), $operator));
    $this->get('/tools/ctc-calculator')->assertOk()->assertSee('Our payroll team can explain these figures.')->assertDontSee('PF is compulsory when');

    expect(SiteCatalogue::calculatorNote('gratuity', $outdated))->toBe($outdated);
});

it('gives the sign-in page the published copy, notice and help link', function () {
    $this->get('/admin/login')->assertOk()->assertSee('One operating system.');

    publishWebsite(fn (Website $website, $operator) => $website->saveArea('sign_in', [
        'headline' => 'Hello there.', 'highlight' => 'Welcome back to work.', 'text' => 'Short lead',
        'notice_enabled' => true, 'notice_tone' => 'warning', 'notice_text' => 'Maintenance on Sunday 02:00–03:00 IST',
        'help_label' => 'Need help?', 'help_url' => 'javascript:alert(1)',
        'apps_enabled' => true, 'play_store_url' => 'https://play.google.com/store/apps/details?id=x', 'app_store_url' => 'javascript:alert(2)',
    ], $operator));

    $html = $this->get('/admin/login')->assertOk()
        ->assertSee('Welcome back to work.')->assertSee('Maintenance on Sunday 02:00–03:00 IST')
        ->assertSee('Google Play')->assertDontSee('App Store')->assertDontSee('Need help?')
        ->assertSee('Back to the website')
        ->getContent();
    expect($html)->not->toContain('javascript:alert');
});
