# Colour themes: HumIQ Iris and Navy & Teal (2026-12-08)

The owner asked for an add-on theme in the colours of the HumIQ logo (deep navy `#00345C`, teal `#018886`, white),
across the public website and the whole product, next to the existing look. HumIQ now has two colour themes:

| Key | Name | Use |
| --- | --- | --- |
| `iris` | HumIQ Iris | The original look; the default everywhere. |
| `navy_teal` | Navy & Teal | Navy for structure (rail, heroes, the monogram's ground), teal for identity (primary action, selection, focus, links), the logo's mint for decorative accents. |

`App\Support\Branding\Themes` is the registry (keys, names, the browser bar colour). A theme changes colour tokens
only; layout, type, spacing and meaning (status colours, gold for high-value moments) are the same in both.

## Who chooses

| Where | Setting | Applies to |
| --- | --- | --- |
| Setup → Core HR → Enterprise → **Theme** | `branding.theme` (tenant setting, default `iris`) | Everyone in the organisation's workspace, and its branded sign-in page. |
| User menu, under light / dark | browser storage `humiq:theme` | That person, in that browser. Offered only where the light / dark switcher is (`branding.employee_may_change_theme`, relabelled "Employees may change the theme and light / dark"; people with `settings.update` always). Choosing the theme the page started with forgets the choice, so a later organisation change applies again. When the switcher is off the stored choice is dropped (and the light / dark choice too: the old head script removed the Filament v3 key `theme`, which Filament v4 no longer uses; it now removes `filament:theme:mode`). |
| Platform → Public website → Site and brand → Logo and icon → **Theme** | `site.theme` in the website document (draft → publish) | The public website, and HumIQ's own screens with no organisation: the HumIQ sign-in page, platform pages, the Website studio, error pages. |

`TenantBranding::theme()` resolves it per request: the organisation's setting; signed out, the theme of the
organisation the browser remembers (`SignInBranding`); otherwise the published website's.

## How it is applied

- **Workspace, platform pages, studio** (`resources/css/filament/admin/theme.css`): `TenantBranding::head()` (the
  `HEAD_START` hook of both panels) writes `<meta name="theme-color">` and a small script that sets
  `html[data-pos-theme]` before paint (the person's own choice when allowed, else the request's theme). Section **1c**
  overrides the tokens for `navy_teal`, then again under `html.dark[...]` for dark mode; a test checks that every token
  Iris changes in dark is set again for Navy & Teal. Filament's `--primary-*` ramp is overridden too, except when the
  organisation has its own workspace colour (`branding.theme_colour`, flagged by `data-pos-custom-primary`), which keeps
  its buttons in any theme.
- **Filament button text**: Filament picks text shades on the server from the registered (Iris) palette. The teal ramp
  keeps the Iris ramp's oklch lightness at every step, so those picks stay AA (white on teal 600: 5.8:1; on 500: 5.0:1).
- **Public website** (`resources/css/site.css`): `html[data-ps-theme]` from `SiteContent::theme()`; the Navy & Teal block
  follows `:root`. Iris-only literals in both stylesheets became tokens (glows as channels, e.g.
  `rgb(var(--ps-iris-rgb) / .14)`), so Iris renders exactly as before.
- **The monogram** (shell, studio, sign-in, website) draws from `--pos-mark-*` / `--ps-*`, so it recolours too.
- **Error pages** (`errors/pos-layout`) are self-contained: they read the request's theme and carry both palettes.
- **User menu switch**: vendor override `resources/views/vendor/filament-panels/components/theme-switcher/index.blade.php`
  (Filament's light / dark buttons unchanged, the theme row added under them; styles in theme.css section **AB**).

## Not themed

E-mails, PDFs (payslips, letters) and the favicon keep their own colours. The website's own logo and favicon are
uploaded in Site and brand; the workspace logo in Setup → Core HR → Logo.

Tests: `tests/Feature/Branding/ColourThemesTest.php` (plus the default-head assertion in `CoreHrSetupTest`).
