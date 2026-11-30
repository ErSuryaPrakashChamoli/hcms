<?php

use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Website\Models\WebsiteEnquiry;
use App\Domain\Website\Models\WebsiteRevision;
use App\Domain\Website\Services\Enquiries;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Support\SeoChecks;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteDefaults;
use App\Domain\Website\Support\SiteLegal;
use App\Filament\Pages\PlatformWebsitePage;
use Livewire\Livewire;

/*
| Legal pages (owner, 2026-11-29): Terms & Conditions and Privacy Policy as CMS pages of one "Legal document" block,
| linked from the footer's Legal links on every page. Facts come from Website → Legal details through {tokens}; a
| required fact that is not set shows "to be confirmed" instead of invented text.
*/

beforeEach(function () {
    $this->operator = platformAdmin();
    $this->website = app(Website::class);
});

function publishLegalSite(?callable $change = null): void
{
    $operator = test()->operator;
    $website = app(Website::class);
    $website->saveArea('site', ['enabled' => true], $operator);
    if ($change !== null) {
        $change($website, $operator);
    }
    $website->publish($operator, 'Legal pages test');
}

it('serves both legal pages to visitors who are not signed in, with titles, descriptions, canonical URLs and one H1', function () {
    publishLegalSite();
    $this->assertGuest();

    $terms = $this->get('/terms-and-conditions')->assertOk()->getContent();
    expect($terms)
        ->toContain('<title>Terms &amp; Conditions · PeopleOS</title>')
        ->toContain('<meta name="description" content="The terms that govern PeopleOS')
        ->toContain('<link rel="canonical" href="'.url('/terms-and-conditions').'">')
        ->toContain('"@type":"BreadcrumbList"')
        ->toContain('Markedge Technologies Private Limited')
        ->toContain('id="acceptance"')->toContain('id="data-protection"')->toContain('id="governing-law"')
        ->toContain('aria-label="Contents"')
        ->toContain('Version</dt><dd>2026.1')
        ->toContain('<time datetime="2026-11-29">29 November 2026</time>')
        ->and(substr_count($terms, '<h1'))->toBe(1);

    $privacy = $this->get('/privacy-policy')->assertOk()->getContent();
    expect($privacy)
        ->toContain('<title>Privacy Policy · PeopleOS</title>')
        ->toContain('<link rel="canonical" href="'.url('/privacy-policy').'">')
        ->toContain('id="cookies"')->toContain('id="grievances"')->toContain('id="rights"')
        ->toContain('Data Protection Board of India')
        ->toContain('href="https://dpbi.gov.in"')
        ->toContain('class="ps-legal-table"')
        ->toContain('At a glance')
        ->and(substr_count($privacy, '<h1'))->toBe(1);
});

it('links Terms & Conditions and Privacy Policy from the footer of every published page', function () {
    publishLegalSite();
    $site = $this->website->published();

    foreach ($site->publishedSlugs() as $slug) {
        $html = $this->get('/'.$slug)->assertOk()->getContent();
        expect($html)->toContain('<nav class="ps-footer-legal" aria-label="Legal">')
            ->toContain('<a href="/terms-and-conditions">Terms &amp; Conditions</a>')
            ->toContain('<a href="/privacy-policy">Privacy Policy</a>');
    }
    // The 404 page and blog share the footer too.
    expect($this->get('/no-such-page')->assertNotFound()->getContent())->toContain('aria-label="Legal"');
});

it('fills the legal details into both pages and the footer, and marks required details that are not set yet', function () {
    publishLegalSite();
    $privacy = $this->get('/privacy-policy')->getContent();
    // The Grievance Officer and registered office are unknown by default: never invented.
    expect($privacy)->toContain('<mark class="ps-legal-pending">to be confirmed</mark>')
        ->toContain('href="mailto:connect@markedgetechnologies.com"')
        ->and($this->get('/terms-and-conditions')->getContent())->toContain('The seat and venue of arbitration is the city in which our registered office is situated');
    expect(SiteLegal::missing($this->website->published()))->toBe(['Registered office address', 'Grievance Officer’s name']);

    $this->website->saveArea('legal', [
        'registered_office' => "A-70, Sector 2\nNoida 201301",
        'city' => 'Noida',
        'cin' => 'U72900UP2020PTC000000',
        'grievance_name' => 'Asha Verma',
        'grievance_email' => 'grievance@example.com',
        'privacy_email' => 'privacy@example.com',
        'hosting' => 'in India, on a cloud provider’s Mumbai region',
    ], $this->operator);
    $this->website->saveArea('footer', ['legal' => '© {year} {company}. All rights reserved.'], $this->operator);
    $this->website->publish($this->operator);

    $privacy = $this->get('/privacy-policy')->getContent();
    expect($privacy)->not->toContain('to be confirmed')
        ->toContain('<strong>Asha Verma</strong>')
        ->toContain('A-70, Sector 2<br />')
        ->toContain('U72900UP2020PTC000000')
        ->toContain('href="mailto:grievance@example.com"')
        ->toContain('write to <a href="mailto:privacy@example.com">privacy@example.com</a>')
        ->toContain('We host PeopleOS in India, on a cloud provider’s Mumbai region.')
        ->toContain('© '.now()->year.' Markedge Technologies Private Limited. All rights reserved.');
    expect($this->get('/terms-and-conditions')->getContent())->toContain('The seat and venue of arbitration is Noida')
        ->toContain('the courts at Noida have exclusive jurisdiction');
    expect(SiteLegal::missing($this->website->published()))->toBe([]);
});

it('shows legal details and texts as text, never as markup', function () {
    publishLegalSite(function (Website $website, $operator) {
        $website->saveArea('legal', ['company' => '<script>alert(1)</script> Ltd', 'grievance_name' => '<b>x</b>'], $operator);
        $page = $website->draft()->page(SiteLegal::TERMS);
        $page['blocks'][0]['data']['sections'][0]['body'] = "Hello <img src=x onerror=alert(2)> {company}\n\n[bad](javascript:alert(3))";
        $website->savePage(SiteLegal::TERMS, $page, $operator);
    });

    $html = $this->get('/terms-and-conditions')->getContent();
    expect($html)->not->toContain('<script>alert(1)')->not->toContain('<img src=x')->not->toContain('javascript:alert(3)')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt; Ltd');
});

it('offers both pages to a site saved before them and links them in the footer when added from the library', function () {
    // A live site whose document predates the legal pages: no legal pages, no legal links, an old copyright line.
    $content = SiteDefaults::content();
    $content['pages'] = array_values(array_filter($content['pages'], fn ($p) => ! in_array($p['slug'], [SiteLegal::TERMS, SiteLegal::PRIVACY], true)));
    $content['footer']['legal_links'] = [['label' => 'Cookies', 'url' => '/about']];
    unset($content['legal']);
    WebsiteRevision::query()->create(['status' => 'published', 'content' => $content, 'published_at' => now()]);
    $this->website->saveArea('site', ['enabled' => true], $this->operator);
    $this->website->publish($this->operator);
    $this->get('/privacy-policy')->assertNotFound();

    expect($this->website->libraryPages())->toHaveKeys([SiteLegal::TERMS, SiteLegal::PRIVACY])
        ->and(SiteDefaults::NEW_IN_LIBRARY)->toContain(SiteLegal::TERMS, SiteLegal::PRIVACY);

    $this->website->addLibraryPages([SiteLegal::TERMS, SiteLegal::PRIVACY], $this->operator);
    expect(fn () => $this->website->addLibraryPages([SiteLegal::PRIVACY], $this->operator))->toThrow(InvalidArgumentException::class);
    $this->website->publish($this->operator);

    $links = $this->website->published()->section('footer')['legal_links'];
    expect(array_column($links, 'url'))->toBe(['/about', '/terms-and-conditions', '/privacy-policy']);
    // The legal details section is filled from the defaults for a document that never had one.
    $this->get('/privacy-policy')->assertOk()->assertSee('Markedge Technologies Private Limited');
});

it('lets search engines index the legal pages and lists them in the sitemap only when the site allows indexing', function () {
    publishLegalSite();
    expect($this->get('/privacy-policy')->getContent())->toContain('<meta name="robots" content="noindex, nofollow">');
    $this->get('/sitemap.xml')->assertNotFound();

    $this->website->saveArea('seo', ['allow_indexing' => true], $this->operator);
    $this->website->publish($this->operator);
    expect($this->get('/privacy-policy')->getContent())->toContain('<meta name="robots" content="index, follow');
    $this->get('/sitemap.xml')->assertOk()
        ->assertSee(url('/terms-and-conditions'), false)
        ->assertSee(url('/privacy-policy'), false);
});

it('passes the editor SEO checks for title, description and main heading', function () {
    $site = new SiteContent(SiteDefaults::content());
    foreach ([SiteLegal::TERMS, SiteLegal::PRIVACY] as $slug) {
        $issues = SeoChecks::page($site, $site->page($slug))['issues'];
        expect(collect($issues)->filter(fn ($i) => str_contains($i, 'title') || str_contains($i, 'description') || str_contains($i, 'H1'))->all())->toBe([]);
    }
});

it('links the privacy policy from the contact form and the cookie banner', function () {
    publishLegalSite(fn (Website $website, $operator) => $website->saveArea('marketing', ['ga4_id' => 'G-AB12CD34EF'], $operator));

    $html = $this->get('/contact')->getContent();
    expect($html)->toContain('We use these details only to reply to you. <a href="/privacy-policy">Privacy Policy</a>')
        ->toContain('<a href="/privacy-policy#cookies">Privacy Policy</a>')
        ->toContain('data-ps-consent-open');
});

it('lets operators edit the legal details in the editor, and warns while required details are missing', function () {
    $this->actingAs($this->operator);
    Livewire::test(PlatformWebsitePage::class, ['area' => 'legal'])
        ->assertSee('Legal details')
        ->assertSee('Grievance Officer’s name')
        ->callAction('editLegal', [
            'company' => 'Markedge Technologies Private Limited',
            'registered_office' => 'A-70, Sector 2, Noida',
            'city' => 'Noida',
            'email' => 'connect@markedgetechnologies.com',
            'grievance_name' => 'Asha Verma',
            'grievance_designation' => 'Grievance Officer',
            'grievance_email' => 'grievance@example.com',
        ])
        ->assertNotified('Legal details saved to the draft')
        ->assertDontSee('To fill in');

    expect($this->website->draft()->section('legal'))->toMatchArray(['grievance_name' => 'Asha Verma', 'city' => 'Noida'])
        ->and($this->website->changedAreas())->toContain('Legal details');
});

it('lets operators erase an enquiry when the person asks, keeping only its number and the reason in the audit', function () {
    $enquiry = app(Enquiries::class)->submit(['name' => 'Priya N', 'email' => 'priya@example.com', 'message' => 'Call me'], '127.0.0.1', '/contact');
    $this->actingAs($this->operator);

    Livewire::test(PlatformWebsitePage::class, ['area' => 'enquiries'])
        ->assertSee('Priya N')
        ->callAction('eraseEnquiry', ['reason' => 'The visitor asked us to delete their details'], ['enquiry' => $enquiry->id])
        ->assertNotified('Enquiry deleted');

    expect(WebsiteEnquiry::query()->count())->toBe(0);
    $event = AuditEvent::query()->withoutTenancy()->whereNull('tenant_id')->where('module', 'website')->where('action', 'DELETE')->latest('id')->first();
    expect($event)->not->toBeNull()
        ->and(json_encode($event->metadata))->toContain('asked us to delete')->not->toContain('priya@example.com');
});
