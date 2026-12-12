# Public website

The marketing website at `/` (home, product, solutions, platform, pricing, about and contact pages, with mega-menu
navigation) and the HumIQ copy on the sign-in page. Platform operators control all of it from **Platform → Public
website**. Introduced on 2026-11-16 at the owner's request: a site with the same kind of structure as leading HR software
sites (mega menus, module pages, pricing and a split sign-in page), in the HumIQ brand rather than a copy of any
other site.

## How it works

- **One document, versioned** (`website_revisions`, platform-owned, no tenant). The whole site is one JSON document:
  `site`, `announcement`, `header` (buttons and `menus[]`), `pages[]` (each with `blocks[]`), `footer`, `sign_in` and
  `seo`. `SiteDefaults` holds the shape and the first draft. `SiteContent` fills keys missing from a stored document
  (so fields added later always have a value) but keeps stored lists as they are.
- **Draft → preview → publish.** Every edit goes to the single draft (`Website::saveArea / saveMenu / savePage …`,
  serialised by a cache lock). **Preview** (`/site-preview/{slug}`, platform operators only) renders the draft,
  including hidden pages. **Publish** makes the draft the live revision and keeps the previous one as history.
  **Restore** copies a historic revision into the draft. **Discard** deletes the draft. Every action is audited on the
  platform chain (module `website`).
- **Not live until the first publish.** Before it, or while *Site and brand → Public website is on* is off, `/`
  redirects to `/admin` as it always did and site pages return 404. Deploying this code changes nothing for visitors.

## Rendering (`App\Http\Controllers\Website\SiteController`, `resources/views/website`)

- Routes (end of `routes/web.php`): `/` (home), `/login` (redirect to `/admin/login`, named `login` so the auth
  middleware sends guests there instead of failing), `/robots.txt`, `/sitemap.xml`, `/site-preview/{slug?}`,
  `POST /enquiry` (throttle 5/min) and `/{slug}`. The page route is a **fallback route**, so every workspace route wins
  over it. `Website::assertSlugAllowed` also refuses page addresses whose first part is a registered route or a
  `public/` path.
- Blocks: `hero`, `logos`, `features`, `spotlight`, `stats`, `steps`, `pricing`, `quote`, `faq`, `text` (Markdown, HTML
  escaped), `contact` and `cta`. Illustrations (`visuals/*`) are HTML/CSS mock-ups, so there are no image files to
  manage. Icons are a curated Heroicons list (`SiteIcons`) and hues are the workspace `--pos-hue-*` family.
- Styles in `resources/css/site.css` (the `ps-` namespace: ink → iris, champagne accent, Instrument Sans/Serif);
  behaviour in `resources/js/site.js` (mega menus with hover intent, click and keyboard; the phone sheet; dismissible
  announcement; reveal on scroll). Both are Vite entries. Pages work without JavaScript.
- Safety: all text is escaped and links go through `SiteLink::href` (site paths, http(s), mailto and tel only).
  Block types, illustrations and icons come from fixed lists. Security invariants 126–128.

## Search engines

Off by default: every page says `noindex` and `robots.txt` disallows everything (invariant 118). With *Search engines →
Allow search engines* on and the site live, published pages send `X-Robots-Tag: index, follow`, robots.txt disallows
every workspace path and allows the rest, and `/sitemap.xml` lists the published pages. The static `public/robots.txt`
was removed so the route can answer.

## Sign-in page

`resources/views/filament/auth/login.blade.php` (the branded split sign-in, built in a parallel session) reads
`Website::signIn()`. This never throws and falls back to the defaults. On the HumIQ (unbranded) page, the copy comes
from the website: the headline, a highlighted line in gold italic, and the lead. Both the HumIQ page and an
organisation-branded page can show:
- a notice above the form (information or warning, e.g. maintenance);
- a help link (a site path, http(s) or mailto);
- app store links (http(s) only);
- "Back to the website" when the site is live (unbranded page only).

Styles: theme.css §R. An organisation's own branding stays in Setup → Core HR → Sign-in page.

## Enquiries

The contact block's form posts to `website.enquiry`. It is rate-limited, has a hidden honeypot field, and stores the
visitor's IP only as an HMAC. Submissions land in `website_enquiries`, and operators move them through New →
Contacted → Closed under *Enquiries* (audited). Both tables are platform-owned in the data inventory.

## Mobile verification on the contact form (2026-11-16)

Full name and work e-mail are always required. **Work e-mail only** (on by default) refuses free and throwaway providers
(`PersonalEmailDomains`: Gmail, Yahoo, Outlook, Hotmail, iCloud, Rediffmail, Mailinator, …; the operator can block
more domains). The browser warns when the visitor leaves the field, and the server refuses the enquiry.

The mobile number follows the contact block's **Mobile number** setting:
- `verify` (the default): required, and confirmed with an SMS code;
- `optional`: asked for but not verified;
- `hidden`: not asked.

How verification works (`PhoneVerifications`, `SiteController::sendCode` / `verifyCode`, routes `website.enquiry.code`
and `.verify`):
- The visitor picks a country code (India first) and types the number. Indian numbers must be 10 digits starting 6–9.
- **Send code** texts a 6-digit code that is valid for 10 minutes. The code is kept in the cache only as an HMAC.
- Each code allows 5 tries. A number can get a new code every 30 seconds and 5 codes an hour; an address can request
  10 codes an hour.
- A successful check gives a token, and the enquiry is accepted only with a token verified for the same number. A
  token is used once. `website_enquiries.phone_verified_at` records the verification, and Enquiries shows Verified /
  Not verified.

SMS goes through `App\Support\Sms\SmsGateway`, chosen by `HUMIQ_SMS_DRIVER` (keys in `.env.example`):
- `log` (the default): the message is only written to the log, and a local or testing server also shows the code on
  screen. No other environment ever shows it.
- `msg91`: India; needs a DLT-approved Flow template whose OTP variable is `HUMIQ_SMS_MSG91_OTP_VAR`.
- `twilio`.

The production config check advises when the driver is still `log`. Tests: `tests/Feature/Website/PhoneVerificationTest.php`.

## Editor (`App\Filament\Pages\PlatformWebsitePage`, slug `platform-website`)

A masthead shows the live status, the unpublished areas and the Publish / Preview / Discard buttons. The areas run down
the left (pages, header and menus, announcement, footer, sign-in page, site and brand, search engines, enquiries,
history); the open area fills the panel. Every edit is a step wizard (`WebsiteForms`): a menu goes Menu → Columns →
Feature card → Footer strip; a page goes Page → Sections (a Builder of the blocks) → Search and sharing. Styles:
theme.css §S.

## Menus, tools and resources (2026-11-16, second pass)

The header's drop-downs follow the structure of leading HR software sites:
- **Product**: 16 modules in three columns plus a Platform column and a feature card.
- **Solutions**: by team and by industry.
- **AI for HR**: the assistants, plain-English search, the payroll auditor and the AI data boundary.
- **Pricing**: a plain link.
- **Resources**: glossary, guides, policy templates and company pages (`SiteResources`).
- **Tools**: eight letter generators and seven calculators.

The header's **Log in** button opens `/admin/login`. Two block types run entirely in the visitor's browser
(`resources/js/site.js`), and nothing typed is sent:
- **letter**: the template's `{placeholders}` become fields; a placeholder ending in `_date` becomes a date field.
  Visitors can copy, print or save the letter as PDF.
- **calculator**: gratuity (15 ÷ 26 or 15 ÷ 30, with an operator-set ceiling), CTC to in-hand (PF on a capped basic,
  gratuity at 4.81%), leave encashment, notice period, and (2026-11-29) income tax, PF and statutory bonus. Each one
  shows its working and a note on its assumptions.

There are 63 default pages in all.

## Income tax, PF and statutory bonus calculators (2026-11-29)

Owner: "add an income tax calculator and a PF calculator as per latest compliance, add it to the CMS so the admin can
make changes", then "statutory bonus calculator as well, as per latest compliance, state-wise minimum wage".

| Page | Kind | Rule it follows | What it shows |
| --- | --- | --- | --- |
| `/tools/income-tax-calculator` | `income_tax` | TDS (v4: tax year 2026-27, Income-tax Act 2025) | The year's tax in both regimes side by side (taxable income, slab tax, rebate / marginal relief, surcharge, cess), the lower one first; old-regime deductions (HRA, PT, 80C, 80CCD(1B), 80D, home-loan interest, others); employer NPS in both regimes (14% for government employers) |
| `/tools/pf-calculator` | `pf` | EPF (v3: ₹25,000 ceiling from 17 Sep 2026) | This month's split (employee, employer, EPS, PF account, EDLI and admin charges) and the balance at retirement (monthly running balance, yearly credit, yearly pay rise, voluntary PF, EPS member switch, no EPS from 58) |
| `/tools/bonus-calculator` | `bonus` | BONUS (v2: Code on Wages) | Eligibility (₹21,000, 30 days), the base (₹7,000 or the state's minimum wage, if higher), the 8.33%–20% range and the bonus at the chosen rate |

- **Figures**: `CalculatorRules::figures($kind)` reads the rule version in force today (cached a day, cleared with the
  CTC figures by `forget()` whenever a version is published, verified or rejected), keeps only the parameters the
  calculator reads, and adds two website-only figures the TDS rule does not hold: home-loan interest up to ₹2,00,000 in
  the old regime (s.22(2); payroll reads `house_property_interest_limit` only when a version sets it) and 14% employer NPS
  for government employers (s.124(1)(a)).
- **Arithmetic**: `resources/js/statutory-math.js` (`annualTax`, `taxFor`, `pfMonth`, `pfProjection`, `bonusFor`), a
  line-for-line copy of `TaxComputer::annualTax` / `monthlyTds`, the EPF part of `StatutoryEngine` and `BonusBasis`.
  `tests/Feature/Website/CalculatorParityTest.php` runs it in Node against the PHP: tax for every TDS version × regime ×
  age × 31 incomes, PF against a payroll run's lines, bonus against `BonusBasis`.
- **CMS** (Website → Pages → the tool page → its Calculator block):
  - **Statutory figures**: *Follow Compliance rules* (the default; the block shows the version and every figure in
    force, read-only) or *Set them on this page* — the same form Compliance rules uses (`RuleParameterFields`: % rates,
    ₹ amounts, slab tables), filled with the rule's figures. Stored on the block as `custom` in the rule's shape
    (`WebsiteForms::fillPage` / `storePage` convert); `CalculatorRules::forBlock()` lays it over the rule's figures.
    Going back to the rules keeps the stored figures for later. Payroll never reads them.
  - **PF**: the interest rate the calculator starts with (8.25%, the rate declared for 2024-25 and 2025-26).
  - **Bonus — Minimum wages by state**: the HumIQ table (`MinimumWages`: one general monthly rate per state, UT and
    the Central sphere, by skill, with date, employment/zone and source; a figure not confirmed is left blank for the
    visitor to type) or a table set on the page (repeater; cleaned by `MinimumWages::forBlock`).
  - **Note**: as seeded it is rewritten from the figures the block uses (recognised by its opening sentence), so it
    follows a law change or the page's own figures; once an administrator rewrites the opening it stays as written.
- **Existing sites**: pages live in the stored document, so a site saved before these tools does not have them.
  Website → Pages → **Add from library** (`Website::libraryPages()` / `addLibraryPages()`) lists the default pages the
  draft lacks, the new ones ticked (`SiteDefaults::NEW_IN_LIBRARY`), and can link each where the default site lists its
  siblings (the Tools menu's Calculators column and the Free tools page's calculator grid, found by their other links).
  The pages go into the draft; Publish puts them live.
- Research: `docs/compliance-research/2026-11-29-website-calculators/notes.md`. Tests:
  `tests/Feature/Website/StatutoryCalculatorsTest.php`, `CalculatorParityTest.php`.

## Default content and what the owner must supply

The first draft describes only features that exist in HumIQ (16 module pages, 4 platform pages, 9 solution pages,
pricing, about and contact). It deliberately leaves out:
- customer names, testimonials and certifications;
- prices (plans show "Ask us" until real figures are entered);
- sales e-mail and phone;
- app store links.

Add these in the editor before turning on search-engine indexing. (Since 2026-11-29 the defaults do include the legal
pages and the company's social profiles; see "Legal pages, footer legal links and social profiles" below.)

Tests: `tests/Feature/Website/PublicWebsiteTest.php`.

Testing: the bootstrap refuses to run when the configuration is cached (`tests/TestCase.php`). A cached config makes
Laravel ignore phpunit.xml, so `RefreshDatabase` would wipe the real MySQL database. If the config is cached, run with
`APP_CONFIG_CACHE` (and the routes and events equivalents) pointed at a missing path.


## CMS pass: SEO, marketing, media, blog, redirects and the website team (2026-11-29)

The owner asked for every detail of the website to be manageable from the CMS (SEO, digital marketing, content, adding
and removing pages), and for the SEO and digital marketing team to have access. Everything below is in the same editor
(Platform → Public website, and the Website studio at `/studio`).

### What can be managed, and where

| Area | What it manages |
| --- | --- |
| Pages | Add, edit, copy, hide, remove pages; 18 section types (new: Picture, Video, Latest blog posts, Logo wall; Hero and Spotlight take an uploaded picture). Each row shows an **SEO score** with plain-language suggestions (`SeoChecks`). Moving a page offers a 301 from the old address; removing one asks where to send visitors. |
| Blog | Posts (`website_posts`): title, address, category, tags, author, summary, Markdown article, cover picture, search title/description, hide from search; Draft → Published, or scheduled by a future date; featured; duplicate; delete. Blog settings (in the site document): on/off, address (`/blog` by default), headings, posts per page, author line, call to action under each post. Visitors get `/{base}`, `/{base}/category/{category}`, `/{base}/{post}` and `/feed.xml` (RSS). Posts have their own lifecycle; the site-wide Publish is for pages, menus and settings. |
| Media | The picture library (`website_media`, `MediaLibrary`): JPEG, PNG, WebP, GIF up to 5 MB and 8000 px a side, bytes sniffed, SVG and active content refused, camera metadata stripped when Imagick is present, random never-reused keys, served at `/media/{key}` with a one-year immutable cache and `default-src 'none'; sandbox`. Every picture field can upload in place. A picture in use (draft, live site, posts) cannot be deleted. |
| Search engines | Home title, site description, organisation's legal name, language (`<html lang>`, `og:locale`), default share image, X account, indexing, and ownership verification for Google, Bing, Yandex, Pinterest and Meta (the token is extracted from a pasted `<meta>` tag and validated). Per page: search title/description with a live result preview, share image, canonical override, hide from search (`noindex, follow`), leave out of the sitemap. |
| Structured data | Automatic JSON-LD (`SiteMeta`): Organization (logo, sameAs from the footer's social profiles, sales contact) and WebSite on the home page, BreadcrumbList on every other page and post, FAQPage from question-and-answer sections, BlogPosting on posts. Encoded with `JSON_HEX_TAG` etc., so text can never close the script. |
| Redirects | `redirects[]` in the site document (published with it): old path → site path or https address, 301 or 302, a note. Matched without case or trailing slash; the visitor's query string (UTM tags) is passed on; a page always wins (a redirect from a page's address is refused); workspace paths and loops are refused; chains are collapsed when a page moves. |
| Tracking and consent | Identifiers only (GA4, Google Tag Manager, Google Ads, Meta Pixel, LinkedIn Insight, Microsoft Clarity), each validated by pattern; `site.js` writes the code. Cookie banner: **ask** (default; nothing loads before Accept), **notice** or **off**, with editable words and policy link, and "Cookie settings" in the footer. Nothing loads in preview. A sent contact form fires `generate_lead` (dataLayer / gtag) and Meta `Lead`. |
| Enquiries | Each lead records where it came from (`website_enquiries.attribution`: UTM tags, gclid / fbclid / msclkid / li_fat_id, outside referrer, first page, first visit), captured in the browser and sent only with the form; shown as "google / cpc · spring" on the row. **Export CSV** (formula cells guarded, audited as EXPORT). |
| Site and brand | Also: logo, a light logo for dark backgrounds, name beside the logo or not, favicon, and the words of the site's own **404 page** (unknown site paths now get the site's header and footer with suggestions; workspace paths keep the plain 404). |
| HumIQ's own logo (2026-12-09) | The published Site and brand logo is also HumIQ's logo in the product (`TenantBranding::humiqLogo`, partial `filament/shell/humiq-logo`): the menu of platform pages and the Website studio, a workspace whose Workspace brand shows the HumIQ name without an organisation logo, and the HumIQ sign-in page's hero. Dark backgrounds (navy menu, desktop brand block, dark mode, sign-in hero) take the light logo for dark backgrounds, else the logo on a white plate; "Show the site name beside the logo" on = an icon with the HumIQ name beside it. Shown once published; the built-in HumIQ mark until then. Organisation logos are never replaced. |

Routes: the page route (still the fallback) now takes any path, so `SiteController::resolve` can serve pages, the blog,
redirects from legacy addresses (`/about-us.html`) and the 404. A path whose first part is a workspace route or a
`public/` folder is answered with the plain 404 as before. New routes: `/media/{key}` (throttled) and `/feed.xml`.

### The website team and the Website studio

Members are platform-level accounts (`tenant_id` null, `is_platform_admin` false) with `users.website_role` and
`users.website_permissions`. They sign in at **`/studio`** (`StudioPanelProvider`), a separate Filament panel that holds
one page, the website editor (`App\Filament\Studio\Pages\WebsiteStudio`, a subclass of the platform page), so nothing
else can be reached from it. The workspace panel refuses them (`User::canAccessPanel`), `EnsureSessionIsValid` accepts
them without an organisation and sends them back to the studio's sign-in, and the draft preview checks `WebsiteAccess`.

- **Permissions** (`WebsiteAccess::CAPABILITIES`): Pages and layout, Write blog posts, Publish blog posts, SEO, Tracking
  and consent, Publish the website, Enquiries (leads: personal data), Site settings. **Roles** are presets that fill
  them: Website manager (all), Digital marketer (no site publish or settings), SEO specialist (pages, blog drafts,
  SEO), Content writer (pages, blog drafts). An operator can tick any mix ("Custom").
- Every editor area and button follows them. Writers' pages go to the draft for a manager to publish; writers edit only
  draft posts; a page's SEO fields are kept as they were when someone without the SEO permission saves it.
- **Operators only**: the workspace sign-in page and the Team area (invite, change permissions, resend invitation,
  suspend / let back in, remove). Removing keeps the account for the audit trail but clears the role, scrambles the
  password and suspends it.
- **Sign-in**: the invitation e-mail (`WebsiteTeamInvitation`, sent directly, never queued) links to the studio's
  password page (broker `website_team`, 72 hours, `HUMIQ_WEBSITE_INVITE_MINUTES`). The platform password rules apply,
  other sessions end, and the account becomes active with the address verified. When e-mail is not an option (or did
  not go out), the operator gets the same link to send themselves: **Send by: Link to copy** on Invite member, or
  **Copy link** on an invited member's row (`WebsiteTeam::invitationLink`, operators only, audited as
  `invitation: link` without the link). Each new link ends the earlier one (one token per person); a failed invitation
  e-mail opens the link straight away after the "Mail could not be sent." warning (added 2026-12-08). An authenticator app is then required
  (`HUMIQ_WEBSITE_TEAM_MFA_REQUIRED`, default true), unless an operator turned it off for that member (**Turn off MFA** on
  the member's row, with a reason; "MFA off" badge; added 2026-12-11, security invariant 129). "Forgot password" on the studio answers the same whatever the
  address and only mails members.
- Every change by anyone is on the platform audit chain (module `website`) with the person as actor; studio requests
  carry the audit source `website_studio`.

Tests: `tests/Feature/Website/WebsiteCmsTest.php`.


## Legal pages, footer legal links and social profiles (2026-11-29)

The owner asked for Terms & Conditions and a Privacy Policy, linked from the footer, with the compliance reviewed so
that the texts need no editing, and for social icons linked to the company's profiles.

- **Pages, not routes.** `/terms-and-conditions` and `/privacy-policy` are ordinary CMS pages (`SiteLegal::pages()`,
  appended to `SiteDefaults::pages()`), served by the existing page route. They can be edited, versioned, previewed
  and published like any other page. A site saved before them gets them from **Pages → Add from library** (both are
  in `NEW_IN_LIBRARY`). `Website::linkLibraryPage` then also adds them to the footer's legal links.
- **New block `legal`** ("Legal document", `blocks/legal.blade.php`, editor in `WebsiteForms::blocks()`):
  - an eyebrow, an H1 title and an introduction;
  - version, effective and last-updated dates;
  - an "At a glance" list;
  - numbered sections with stable anchors (e.g. `/privacy-policy#cookies`, `#grievances`). Each section has a heading,
    an optional link name, a Markdown body (HTML escaped) and an optional company / Grievance Officer card.

  The contents list is a sticky side list from 1024 px wide and a `<details>` fold-out on smaller screens. Both are
  plain links, with no JavaScript. Wide tables scroll inside their own box. A print stylesheet hides the site chrome.
  `SeoChecks` accepts the block as the page's H1.
- **Legal details** (a new `legal` section of the document; area **Website → Legal details**, permission "Site
  settings", `WebsiteForms::legalSteps()`). It holds:
  - the company's legal name, CIN, registered office and its city (the arbitration seat and courts);
  - the office address and the general e-mail;
  - the Grievance Officer's name, title, e-mail and phone, and a separate privacy e-mail;
  - the hosting location.

  The texts read these facts through `{company}`, `{site}`, `{city}`, `{hosting}`, `{email}`, `{privacy_email}` and
  `{grievance_email}` (`SiteLegal::render` / `inline`). A required fact that is not set shows as "to be confirmed",
  and the area lists what is missing. The footer copyright line accepts `{company}` (default `© {year} {company}. All
  rights reserved.`).
- **Footer.** The bottom band's links are a `<nav aria-label="Legal">`: Terms & Conditions and Privacy Policy by
  default, plus "Cookie settings" when the banner asks first. The social profiles default to the five listed on
  markedgetechnologies.com (owner's choice; editable in Footer → Legal and social).
- **Other links to the policy:**
  - the contact form's privacy line links to the policy;
  - the cookie banner's link now defaults to `/privacy-policy#cookies`;
  - Tracking and consent warns when trackers are set but the banner no longer "asks first", because the policy says
    they load only after Accept.
- **Erasing an enquiry.** Enquiries → Delete (`Enquiries::erase`, permission "Enquiries") removes a lead for good. The
  audit keeps only the enquiry number and the reason. This backs the policy's promise that visitors can have their
  details deleted.
- **Search engines.** The site-wide rule is unchanged (invariant 118). While "Allow search engines" is off, the legal
  pages say `noindex` like every page. Once it is on, they are indexable, carry canonical URLs and breadcrumbs, and
  appear in `/sitemap.xml`.
- **Review.** The law checked, the requirement map, the code evidence for every product statement and the approval
  register (facts to fill, business terms to approve, questions for counsel, operational dependencies) are in
  `docs/legal/legal-pages-review.md`. The texts are a draft for qualified Indian legal counsel to approve.

Tests: `tests/Feature/Website/LegalPagesTest.php`; the social profiles test in `PublicWebsiteTest.php` was updated
for the new defaults.
