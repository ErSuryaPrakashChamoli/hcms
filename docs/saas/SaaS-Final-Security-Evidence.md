# Final security evidence

Date: 11 October 2026, at code commit `064c262`; **updated 2 and 3 December 2026, at code commit `d2f695e4`** (local branch
`fix/security-updates-f18-2026-12-02`, not pushed). **For:** the owner and the independent security reviewer.

**Read first:** [Update of 2 December 2026](#update-of-2-december-2026). Sections 1 to 4 keep the October evidence; their
results describe the application of that day.

This consolidates the security evidence of SaaS.9–SaaS.13 and the final programme. The reviewer's materials stay where
they are:
- `SaaS-11-External-Security-Review-Checklist.md` (checklist and sign-off);
- `SaaS-12-Independent-Security-Review-Pack.md` (areas mapped to evidence);
- `docs/architecture/security-invariants.md` (invariants 1–125).

**This is internal evidence.** It is not the independent review (gate 4, not engaged).

## Update of 2 December 2026

### Dependencies

| Check | Before | After (`865bce9d`, local) |
|---|---|---|
| `composer audit` | **44 advisories in 17 packages** | **0**, with none ignored or suppressed |
| `npm audit` | 2 high (`vite`, `ws`) | **2 high: not changed** (O-19: the approval covered Composer only; the fix was tried in a separate copy and leaves 0) |

**The server is not protected yet.** The fixes are in a local branch. What is deployed still has the affected versions
until the branch is released (O-21).

| Package | Advisories | Was | Now |
|---|---|---|---|
| filament/actions, filament, forms, notifications, schemas, support, tables (with infolists, query-builder, widgets) | 23 | 5.8.4 | 5.12.4 |
| laravel/framework | 1 | 13.33.0 | 13.45.0 |
| league/csv | 1 | 9.28.0 | 9.30.1 |
| symfony/http-foundation | 5 | 8.1.7 | 8.1.13 |
| symfony/html-sanitizer | 4 | 8.1.7 | 8.1.13 |
| symfony/routing | 3 | 8.1.6 | 8.1.12 |
| symfony/http-kernel | 2 | 8.1.7 | 8.1.13 |
| symfony/mailer | 2 | 8.1.7 | 8.1.12 |
| symfony/mime | 1 | 8.1.7 | 8.1.12 |
| symfony/filesystem | 1 | 8.1.6 | 8.1.13 |
| symfony/yaml (development only) | 1 | 8.1.6 | 8.1.13 |

Every fix is within the same major version (Filament 5, Laravel 13, Symfony 8). Livewire moved from 4.4.8 to 4.4.11 with
Filament.

**Fixes that would not have reached HumIQ without a change in our own code:**
- **Menu tooltips (script injection).** HumIQ keeps its own copy of Filament's menu item, so the vendor's fix was not in
  it. The copy now escapes the tooltip the same way. (Menu names would also have been blank.)
- **Wizards.** HumIQ's own "Next" now goes through Filament's, with its new checks (the step named, Next allowed).

**Breaks found and repaired:** the wizard, the menu names, list pages (saved filters read before the table exists), file
uploads, and where notices wait to be shown. Each is covered by the test suites.

### Findings since October

| ID | Finding | Severity | Disposition | Evidence |
|---|---|---|---|---|
| Q-1 | Upload path tampering, stored script injection, spreadsheet formulas, functions a browser could call (internal QA, 11–12 Nov) | P1–P2 | Fixed | `tests/Feature/Security` |
| D-44 | 44 advisories in 17 Composer packages | P1 | **Fixed locally, not released** (O-21) | `composer audit` before and after |
| D-npm | High-severity advisories in `vite` and `ws` | P2 | **Open, owner** (O-19) | `npm audit` |
| F18 | Notification rules: editing was allowed by one broad key; create and delete had no key | P2 | Fixed locally: four keys, least privilege, enforced in the policy, the service, the models and the screens; audited; rules and templates in use protected | `NotificationSetupPermissionsTest` (23 tests; five deliberate breaks each caught) |
| DEMO | Shared demo sign-ins could be locked or re-passworded by a visitor | P2 | Fixed (2 Dec) | `DemoAccountProtectionTest`, `DemoOrganisationResetTest` |
| F1 / S11-4 | Leaked password | P1 | **Open, owner.** The commit that holds it (`d75226e`) is now in the history of all 8 remote branches | `git branch -r --contains` |
| UI-1 | Browser error "Cannot read properties of null (reading 'style')" seen in captures | P3 | **Cause found and fixed locally** (3 Dec): see below | Same probe, 8 rounds: 8 errors in `d998d27f`, 0 in `b82cd53a` |
| ARR-1 | A back-dated raise applied in the same moment as its month is finalised was saved without its arrears: the employee underpaid, with no error (MySQL only; in the code since 27 Nov) | **P1 (pay)** | **Fixed locally, not released** (`689b53ed`) | `CompensationConcurrencyTest` 6b: fails without the fix, passes with it |
| WEB-1 | Website page editor: lists of lines showed "[object Object]", and typed lines were not shown on the site | P3 | Fixed locally (`b82cd53a`) | `PublicWebsiteTest` |
| WEB-2 | Lines of a pricing plan and of a legal section cannot be typed in the editor: they are 11 levels deep and Livewire allows 10 | P3 | **Open, owner**: raising the limit to 12 loosens a protective setting (O-22) | `livewire.payload.max_nesting_depth` |

### The browser error (UI-1): cause and fix

- **Seen:** 1 December, on 17 capture steps. The captures kept the message, not the line of code.
- **Reproduced:** 3 December, with the full code trace, on saving a record and returning to its list. It was in the pushed
  version too, so the package update did not cause it.
- **Cause:** for screen readers, HumIQ renamed the role of Livewire's loading bar. The loading bar finds itself by that role,
  so the next time it moved it found nothing.
- **Effect on people:** the thin loading bar stopped moving. Nothing was lost.
- **Fix:** the box around the bar now carries the screen-reader name, and the bar keeps its role.
- **Proof:** the same steps, 8 rounds each: 8 errors before, 0 after. No other page error, console error, failed request or
  server error was recorded.

## 1. Findings and disposition

*October 2026 evidence. Where a later fact differs, the update above is the current one.*

| ID | Finding | Severity | Disposition | Evidence |
|---|---|---|---|---|
| F1 / S11-4 | Leaked password in public history and in the files of the public branch `feature/sep_28_phase_1` | P1 | **Open, owner.** Accepted nowhere locally (re-checked 11 Oct); external systems unchecked | Yes/no scans; O-1, O-2, O-3 |
| F8 | Operators enrol at first sign-in | P2 | Gate: readiness fails in production on an unenrolled operator. **Enrolment pending** (0 of 1 locally) | `PlatformReadinessTest` |
| E1–E3 | Escalation to Tenant Super Admin (user form, blueprint import, SSO default) | P1 | Fixed (SaaS.10) | `RoleGrantsTest`; mutants |
| S11-1 | Role permission changes unaudited | P2 | Fixed | `RoleGrantsTest` |
| S11-2 | Platform indexable | P2 | Fixed (noindex header, `robots.txt`) | `SecurityHardeningTest` |
| S11-3 | Production gate blind to the release switches | P2 | Fixed | `ProductionConfigurationTest` |
| S11-5 / F11 | A restore could resurrect a deleted tenant | P1 (deletion) | Fixed (register and reconciliation; fails closed when unreachable) | `DeletionReconciliationTest`; MySQL drill; mutants |
| D1 | Deploys re-granted permissions tenants removed | P2 | Fixed | `SystemRoleTopUpTest`; real data (790 pairs identical, re-checked SaaS.13) |
| D2 | Showcase seeders guarded only by database name | P3 | Fixed | `DatabaseSeederTest` |
| R4b | World-readable `.env`; checker blind to file permissions | P2 | Fixed (gate); development `.env` is 600 (re-checked 11 Oct) | `ProductionConfigurationTest` |
| SaaS.13 | Demo accounts not detected in production | P2 | Fixed (readiness FAIL) | `PlatformReadinessTest` |
| Final | Payroll in a jurisdiction with no statutory rules completed with no deductions | **P1 (compliance)** | **Fixed `064c262`** (blocking in production) | `EnterpriseTest` |
| B6 | CI never ran tests on the branch (Pint failed first) | P2 | Fixed | CI-equivalent runs |
| B11 | npm build-tool advisories | P2 | Fixed; 0 advisories (re-checked SaaS.13) | `npm audit`, `composer audit` |
| L1, L3–L9 | SaaS.10 residual risks (audit gap locks; no CAPTCHA; owner MFA off by default; and others) | P2–P3 | Accepted or pending decisions (D10) | `SaaS-11-Security-Findings.md` §6 |

## 2. Controls and current evidence

| Control | Evidence (current) |
|---|---|
| Security chain: authentication → tenant → role → permission → organisation scope → relationship scope → field security → record | Architecture and isolation suites in the full run; fail-closed `TenantContext`; scope bypasses only in allow-listed platform services (architecture test) |
| Tenant-aware queued jobs | Architecture test: every `ShouldQueue` class implements `TenantAwareJob` and binds its tenant; suspended tenants' work is deferred |
| RMS independence | Architecture test: no RecruitmentEdge or RMS namespace, model, connection or migration |
| MFA on every sign-in path | Per-request enforcement; remember-me and SSO challenged; downloads covered; `MultiFactorAuthenticationTest` |
| Audit integrity | Hash chains; daily verification; the restore drill verified the chains |
| Secrets | 0 current secrets in logs, tracked files or evidence (SaaS.12 scan); `.env` 600; production refuses a demo seed password and world-readable files |
| Error responses | No exception detail in production (panel and API) |
| Headers | `X-Frame-Options: SAMEORIGIN`; `Content-Security-Policy: frame-ancestors 'self'`; `nosniff`; `Referrer-Policy`; `Permissions-Policy`; `X-Robots-Tag`; HSTS over HTTPS (at least a year in production). Live on 8090, 11 Oct |
| API | Hashed, scoped keys; a per-key rate limit only for a verified key; idempotency (SaaS.2, SaaS.9 race tests) |
| Webhooks and integrations | Outbound SSRF guard; signed callbacks; payload cleaning (`OutboundSsrfTest`, `SecurityHardeningTest`) |
| Export, deletion, holds | Maker-checker, holds, cooling-off, signed certificates, restore reconciliation (`Offboarding/*`) |
| Statutory | The verified-rules gate cannot be bypassed (mutants G1–G5); jurisdictions without rules are blocked |
| Unavailable dependencies | The deletion register fails closed; health readiness degrades with a 503 on configuration errors in production; the signup provisioning lock waits, then retries |

## 3. Open risks and compensating controls

| Risk | Compensating control | Owner action |
|---|---|---|
| **The CSP limits framing only**: there is no script or style policy. Filament and Livewire rely on inline scripts, so a strict CSP needs nonce support and testing | Blade escaping everywhere; validated input; output-encoding tests; `nosniff` | The independent reviewer assesses XSS; a full CSP is a candidate hardening task once that review is done |
| Leaked password usable elsewhere | Refused by every HumIQ database here | O-1 |
| Public repository | — | O-2, O-3 |
| No alerting or error reporting | Logs and health endpoints | O-11 |
| Operators not enrolled | Readiness fails production | O-14 |
| Owner MFA off by default (D10-8) | Signup is off | D10-8 before signup |

## 4. Scans

**Latest: 2 December 2026**, in the update above (`composer audit` 0 locally, `npm audit` 2 high). The scans of 11 October, as
they were:

| Scan | Date | Result |
|---|---|---|
| `composer audit` | 11 Oct | 0 advisories |
| `npm audit` | 11 Oct | 0 vulnerabilities |
| Current secrets (`APP_KEY` encoded and decoded, `DB_PASSWORD`, the seed password) in 2,956 tracked files, the final documents and the logs | 11 Oct | 0 occurrences |
| Leaked value in the logs and the final documents | 11 Oct | 0 |
| Leaked value in public refs | 11 Oct | Present in `feature/sep_28_phase_1` (2 files); absent from current files of this branch |
| Leaked value accepted (local accounts) | 11 Oct | 0 of 19 databases; 0 MySQL accounts; 0 `.env` values |
