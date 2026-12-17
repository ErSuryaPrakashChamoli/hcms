# HumIQ — security audit

Status: 2026-12-17 (acceptance closure; RecruitmentEdge integration closure; launch closure). Scope: the HumIQ application on branch `feature/dec_14_feature`, its dependencies, and the
RecruitmentEdge (RMS) boundary. No production system was accessed; findings about production configuration are
checks the release must run there (section 7).

Severity: **Critical** (data of another organisation, money, or sign-in at risk without user error), **High**
(the same with a precondition), **Medium** (defence in depth missing, or a false record), **Low** (hardening).

## 1. Findings and their state

| # | Finding | Severity | State | Evidence (fix · test) |
|---|---|---|---|---|
| S1 | An API key could be issued with scopes beyond the issuer's own rights | High | Fixed | `ApiKeys::beyond`, `humiq.api.scope_permissions` · `tests/Feature/Security/ProgrammeSecurityFixesTest.php` |
| S2 | SMS / WhatsApp / push went to a log stub but were recorded as **sent** (a fake success) | Medium | Fixed: recorded `not_sent` with the reason; pickers say "not set up" | `Notifier::deliver`, `NoProvider` channels · same test file |
| S3 | A leaver kept sign-in after the last working day until the exit closed | High | Fixed: sign-in ends at the daily run after the last working day; live sessions end at the next request | `Exits::endAccessAfterLastDay`, `EnsureSessionIsValid` · same test file (D17) |
| S4 | Report export did not check the export right itself; scheduled reports did not re-check the owner; birthday CSV not audited | Medium | Fixed | `ReportExports::export` · same test file |
| S5 | Any `integrations.read` key of an organisation could read another connection's events and references | High | Fixed: the key must be bound to that connection (403) | `IntegrationController` · `tests/Feature/Integration/*` |
| S6 | The audit hash chain was unkeyed SHA-256 and not anchored outside the database: someone able to write the database could rewrite history | Medium | Fixed: HMAC-SHA256 with a chain key named on each row (rotatable), downgrade refused, daily heads anchored to a separate disk | `AuditChainKey`, `AuditAnchors`, `AuditIntegrityVerifier` · `tests/Feature/Audit/KeyedAuditChainTest.php` (D22) |
| S7 | With the chain key derived from `APP_KEY`, rotating `APP_KEY` would have made every signed event unverifiable | Medium | Fixed: keys derived from `APP_KEY` and `APP_PREVIOUS_KEYS` are always accepted for verification | `AuditChainKey::previousKeys` · `KeyedAuditChainTest` ("keeps events signed with the key derived from APP_KEY …") |
| S8 | The demo organisation's nightly reset deletes its chain on purpose; the next verification reported tampering (a false alarm that hides real ones) | Low | Fixed: a sanctioned reset writes a **reset** line to the anchor store (D28) | `AuditAnchors::reset` · `KeyedAuditChainTest`, `ScheduledCommandsSweepTest` |
| S9 | Restricted documents (medical, background check, disciplinary) were visible to anyone with document rights | Medium | Fixed: document types can name allowed roles, enforced in queries and the policy (lists, 360, self-service, search, zips, API, download); denied attempts audited | `EmployeeDocumentPolicy`, document type access · `tests/Feature/Documents/RestrictedDocumentTypesTest.php`, `DocumentRetentionTest.php` |
| S10 | Pre-boarding joiners needed a sign-in that shows nothing confidential | Medium (new surface) | Built with a restricted pre-boarding role and page allow-list (D21) | `tests/Feature/Intake/PreboardingAccessTest.php` |
| S11 | 19 advisories (medium / low) in Composer packages; 1 high in npm (`ws` via an optional dev tool) | Medium | Fixed: updated, both audits clean (section 4) | `composer audit`, `npm audit` |
| S12 | The Content-Security-Policy sends only `frame-ancestors 'self'` (no script policy) | Low | Accepted: Filament and Livewire need inline scripts; a nonce-based policy is a post-go-live item. Clickjacking is covered (`frame-ancestors`, `X-Frame-Options`) | `SecurityHeaders` |
| S13 | A notification rule could name a restricted document (title, type) to someone it is closed to | Medium | Fixed: recipients filtered by the document's access (D49) | `DocumentAccess::notificationFilter` · `RestrictedDocumentTypesTest` ("tells only the people …") |
| S14 | The asset report ignored the reader's organisation scope: a location-scoped reader with report rights could list the whole asset register | Medium | Fixed: the dataset applies company / location scope and fails closed on other dimensions (D51). All 84 other datasets checked: their records are scoped, or are reached through a scoped parent (`whereHas`), or carry no employee data (holidays, business partners) | `AssetsDataset::query` · `AssetReportsTest` |
| S15 | The asset register (list, details, global search, edits, request fulfilment) was organisation-wide for anyone with asset rights, whatever their company, location or department limits | Medium | Fixed: one rule on the `Asset` model (`AssetReach`) applies the reader's scope everywhere. A limited reader reaches assets held by people in reach, and stock owned by their company or location; any other limit reaches stock only through the holder (fail closed). Organisation-wide stays with readers an administrator gives no limit. The API stays organisation-wide by design: only an administrator issues an `assets.read` key (D52 revised) | `AssetReach`, `AssetPolicy::inReach` · `tests/Feature/Assets/AssetAccessScopeTest.php` |
| S16 | Audit events did not record the organisation at the time, so a transferred person's earlier changes appeared under their new department | Low (accuracy of the record) | Fixed: company, department and location at the time stored on each event and sealed in its keyed hash; events from before keep their exact hashes and verify unchanged (D48 revised) | `AuditOrganisation`, `AuditEvent::canonicalPayload` · `tests/Feature/Audit/AuditOrganisationSnapshotTest.php` |
| S17 | On MariaDB (production's database) four races ended in a raw deadlock error where MySQL waited: two clicks on one signup link, the signup lease recovery, a back-dated pay change racing payroll finalisation, and the tenant-deletion worker's claim racing a cancel | Low (availability; no wrong data was written) | Fixed: those steps retry from a fresh locked read (D57, D59, D63); the concurrency suite passes on MariaDB 10.11.20 | `SignupApplications::confirm`, `SignupMaintenance::recoverInterrupted`, `CompensationChanges::transition`, `PayrollRuns::finalize`, `DeletionExecutor::execute`, `TenantDeletions::close` · `tests/MySql/SignupConcurrencyTest.php`, `tests/MySql/CompensationConcurrencyTest.php`, `tests/MySql/OffboardingConcurrencyTest.php` |
| S18 | Letters e-signature adds a signing page, a public provider callback and signed files (new surface, D54) | Medium (new surface) | Built closed: the signing page opens only for the signed-in signer's own step (404 for anyone else and across tenants; the step id is locked); the letter's SHA-256 is recomputed before each signature and a changed letter is refused and audited; the callback answers only a valid HMAC-SHA256 over `timestamp.body` within 300 s, bodies over 256 KB are refused, nothing is echoed; external calls go through `SafeHttp`; signer IP, browser and e-mail are masked in audit; the signed copy is a private employee document with its own hash. The external call to a provider runs inside the database transaction (only with the opt-in REST adapter) | `LetterSigning`, `SignLetter`, `RestSignatureDriver` · `tests/Feature/Letters/ESign/LetterSigningTest.php`, `tests/Feature/Letters/ESign/ExternalSigningDriverTest.php`, `tests/Feature/Admin/EveryPageOpensTest.php` |
| S19 | Found by the MariaDB operations rehearsal. (a) The release check reported a test e-mail to a reserved address as accepted while production dropped it (false pass). (b) Rolling back the release migrations after the release had written events dropped the audit hash scheme and sealed organisation, so the chain could no longer be verified (tamper evidence lost by a routine operation). (c) Notification e-mail to demo (reserved) addresses on production was logged "Sent" though never mailed | Medium (b), Low (a, c) | Fixed: (a) reserved addresses refused, and a message that never reached the transport fails the check (D61); (b) both audit migrations refuse to roll back once events depend on their columns (D60); (c) such deliveries are recorded "Not sent" with the reason (D62) | `ReleaseChecks::mail`, the two audit migrations, `EmailChannel` · `tests/Feature/Operations/ReleaseCheckTest.php`, `tests/Feature/Audit/AuditMigrationRollbackGuardTest.php`, `tests/Feature/Notifications/ReservedAddressDeliveryTest.php` |
| S20 | Found by the RecruitmentEdge live rehearsal (2026-12-16): replaying a dead-lettered webhook delivery taken from a list loaded its endpoint lazily after the delivery was already reset to pending, so under strict mode the replay went live again without its audit entry (an unaudited operator action) | Low | Fixed: `Webhooks::replay` loads the endpoint before anything changes (D3); a two-delivery bulk replay then audited both, live | `Webhooks::replay` · `tests/Feature/HroneParity/WebhookOperationsTest.php` |
| S21 | Found by the dependency audit of 2026-12-16 night: 34 advisories published 2026-12-10 → 16 in eight production packages (Symfony http-foundation, http-kernel, mime, mailer, routing, error-handler, html-sanitizer; nette/php-generator), 8 of them high: a crafted multipart request could make an uploaded file point to any server file, parameter names read differently could change a signed URI, crafted e-mail headers could exhaust memory or CPU, unclosed formatting elements could exhaust the HTML sanitizer's memory on PHP 8.4+ | High | Fixed: Symfony 8.2.1 / 8.1.13 → 8.2.2 and nette/php-generator 4.2.2 → 4.2.5 (patch releases within the existing constraints); `composer audit` clean, `npm audit` 0 vulnerabilities (section 4). RecruitmentEdge had 130 Composer advisories (19 high) and 5 npm build-tool advisories (2 critical), fixed in its commit `77875ed` (whole RMS suite 3,098 passed) | `composer audit --locked` |
| S22 | Found by the dependency audit on the morning of 2026-12-17: GHSA-jxpx-53gf-mvvw in guzzlehttp/guzzle (high, published 2026-12-17 00:48 UTC, affects < 8.8.1). On CLI application servers (Octane, RoadRunner, FrankenPHP workers) a request's `Proxy` header lands in `$_SERVER['HTTP_PROXY']` and Guzzle used it as the outbound proxy. HumIQ and RecruitmentEdge run on PHP-FPM, where Guzzle already ignored it, so neither was reachable | High (not reachable here) | Fixed: Guzzle 8.7.0 → 8.8.1 and psr7 3.6.1 → 3.6.2 in HumIQ (`97fc821b`); Guzzle 8.8.0 → 8.8.1 in RecruitmentEdge (`2b6b176`); both audits clean | `composer audit --locked` |
| S23 | Found while proving the external learning certificates journey (launch closure, 2026-12-17): a revoked certificate could be verified, which made it read as valid again | Medium (a false record) | Fixed in `1d60dbbc`: `Certificates::verify` refuses a revoked certificate | `tests/Feature/Learning/ExternalCertificatesTest.php` |
| S24 | Found in the hands-on Appointment letter journey (2026-12-17): the person who generated a letter was offered Approve on it. `Letters::approve` already refused them, so nothing could be approved; the screen offered an action the rules forbid | Low | Fixed in `e46054db`: the button follows the same separation of duties | `tests/Feature/Letters/AppointmentLetterJourneyTest.php` |
| S25 | Found in the hands-on journeys (2026-12-17): audit history showed the stored UTC time without a zone, so an IST reader saw events 5½ hours earlier than they happened, and the date filter used UTC days | Low (a misleading display of a correct record) | Fixed in `335c792a` for the audit trail, audit history tabs, API key security events, employee activity and Change intelligence; other list screens: K18 | `tests/Feature/Audit/AuditTimesOnViewerClockTest.php` |

No Critical finding is open. No High finding is open.

## 2. Controls verified by tests

| Control | How | Tests |
|---|---|---|
| Tenant isolation | Fail-closed `TenantScope` (no tenant = no rows), creating without a tenant throws, moving between tenants throws; tenant bound before route-model binding; Livewire requests carry the tenant chain; jobs re-bind the tenant | `tests/Feature/Tenancy/*`, `tests/Feature/Architecture/ArchitectureTest.php` |
| Bypass sites | `TenantContext::bypass` / `withoutTenancy` only in allow-listed platform services (architecture test) | `ArchitectureTest` |
| Permissions at the backend | Every resource model has a policy; hidden navigation is never the boundary; state changes go through domain services | `ArchitectureTest`, module feature tests |
| Organisational scope (ABAC) | `AccessScope` global scope on employees and employee-linked models; policies re-check | `tests/Feature/Security/*`, `tests/Feature/Identity/*` |
| Sign-in | MFA (TOTP, recovery codes), per-person MFA off audited, temporary passwords, idle timeout (Livewire included), tenant suspension, platform operator separation | `MultiFactorAuthenticationTest`, `TemporaryPasswordsTest`, `IdleTimeoutTest`, `TenantSuspensionTest`, `PlatformOperatorAccessTest`, `SignInJourneyTest` |
| Files | Private disk, temporary signed URLs re-authorised after the tenant is bound, download audited; upload path tampering refused; file type sniffing; formula injection in spreadsheets neutralised; stored markup sanitised | `FileSafetyTest`, `UploadPathTamperingTest`, `SpreadsheetFormulaTest`, `StoredMarkupTest`, `StorageProductionTest` |
| Outbound HTTP | `SafeHttp`: public addresses only, pinned DNS, no redirects (SSRF) | `OutboundSsrfTest` |
| Inbound integration | API key hashed, bound to one connection; HMAC signature over `timestamp.body` before parsing; 300 s window; idempotency (same key, different body = 409); event types and companies limited per connection | `tests/Feature/Intake/*`, `tests/Feature/Integration/*` |
| Outbound webhooks | Signed, secret rotation with grace; `PayloadGuard` strips identity, bank and pay fields | `tests/Feature/Integration/*` |
| Audit | Append-only (model and builder refuse update / delete); keyed chain; anchors; verifier scheduled | `tests/Feature/Audit/*` |
| Sensitive data | Data classification: highly sensitive attributes masked in audit, encrypted or excluded (architecture test); statutory identifiers encrypted and hashed; unmasking audited | `ArchitectureTest`, statutory tests |
| Production configuration | `php artisan humiq:config:validate --as-production` refuses debug on, missing keys, unsafe mail / storage / billing settings | `ProductionConfigurationTest` |
| Error records | Error tracker redacts e-mails, secrets, identity numbers, query bindings; stores no body, header, cookie, IP or user id | `tests/Feature/Operations/*` |
| API lifecycle | Deprecated routes announce `Deprecation` / `Sunset` / `Link`; retired routes answer 410 (D26) | `tests/Feature/Api/ApiDeprecationTest.php` |

## 3. RMS boundary

| Rule | State |
|---|---|
| No shared database credentials; RMS never reads or writes the HumIQ database; HumIQ never queries the RMS database | Held: no RMS connection, model, migration or package in HumIQ (architecture test); the only coupling is HTTPS with three per-connection secrets |
| An RMS hand-over never creates an active employee | Held: it creates a pre-employee; joining needs `ConfirmJoiningAction` through the joining gate (`tests/Feature/Intake/*`) |
| RMS's "verified" is data, not a decision | Held: shown as `source_status`; HumIQ's own status starts at pending; the uploader can never verify |
| Re-checked in the integration closure (2026-12-16) | `IntakeChannelsIndependenceTest`: no database connection named for RMS and no `DB::connection` to it in `app/`; the three intake channels meet the same joining rule. Live (level B): a wrong signature refused with 401 each way, duplicates replayed without effect, a conflicting body refused with 409, no secret in any log or extract |

## 4. Dependencies

| Audit (2026-12-14) | Before | After |
|---|---|---|
| `composer audit --locked` | 19 advisories (medium / low) in guzzlehttp/guzzle, laravel/framework, laravel/mcp, laravel/pint, league/commonmark, nesbot/carbon | **none** |
| `npm audit` (production and dev) | 1 high (`ws` 8.21.3, memory exhaustion through pong responses, via the optional `@laravel/multiplex` → `ink`) | **0 vulnerabilities** |
| `composer audit` again (2026-12-16, acceptance closure) | 2 medium advisories published 2026-12-08 in setasign/fpdi 2.6.10 (an endless loop and memory exhaustion when reading a crafted PDF), pulled in by mPDF; HumIQ uses mPDF only to write payslips and signed letters, not to read uploaded PDFs | **none**: fpdi 2.6.11 (patch release; payslip, letters, e-sign and file-safety tests 52 passed) |
| `composer audit` again (2026-12-16 night, integration closure) | 34 advisories (8 high, 16 medium, 10 low) published 2026-12-10 → 16 in symfony/http-foundation, http-kernel, mime, mailer, routing, error-handler, html-sanitizer and nette/php-generator (S21) | **none**: Symfony 8.2.2, nette/php-generator 4.2.5; `npm audit` 0 vulnerabilities |
| `composer audit` again (2026-12-17 morning, before the final runs) | 1 high advisory published 2026-12-17 00:48 UTC in guzzlehttp/guzzle < 8.8.1 (S22) | **none**: Guzzle 8.8.1, psr7 3.6.2; `npm audit` 0 vulnerabilities |
| `composer audit` and `npm audit` again (2026-12-17 19:27 IST and 2026-12-18 00:06 IST on the final `db76ea56` and `a4b9333`, launch closure), HumIQ and RecruitmentEdge | — | **none** and **0 vulnerabilities** in both, both times; no dependency changed in this closure |

Updated within the existing constraints (no major version change): laravel/framework 13.45.0 → 13.46.0, guzzlehttp/guzzle
8.2.0 → 8.7.0 (psr7 3.6.1, promises 3.2.0), nesbot/carbon 3.14.0 → 3.15.2, league/commonmark 2.10.3 → 2.10.12,
laravel/mcp 1.0.1 → 1.4.0, laravel/pint 1.32.1 → 1.32.3, Symfony components 8.1 → 8.2, and their dependencies;
`ws` 8.21.3 → 8.23.2 with vite 8.3.1 → 8.4.3 in `package-lock.json`. The full suite and the production asset build ran on
the updated packages ([HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md)).

## 5. Secrets

- Tracked files scanned for private keys, cloud keys and live payment keys: none found (two fictional
  `rzp_live_FICTIONAL…` values in tests, used to prove the production check refuses them).
- `.env` is not tracked; `.env.example` holds names and safe defaults only.
- Secrets added in this programme are environment variables, never committed: `HUMIQ_AUDIT_CHAIN_KEY`,
  `HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS`, `HUMIQ_ERROR_ALERT_WEBHOOK_URL`, `HUMIQ_AUDIT_ANCHOR_S3_KEY` / `_SECRET`,
  `HUMIQ_ESIGN_REST_API_TOKEN`, `HUMIQ_ESIGN_REST_WEBHOOK_SECRET`. Per-connection integration secrets are shown once
  and stored hashed or encrypted.

## 6. What was not tested

- Penetration testing by a third party, and load testing: not done.
- MySQL / MariaDB-specific behaviour of feature tests: the feature suite runs on SQLite by design (the test guard
  refuses any other default connection). Locking and concurrency are tested on MySQL 8.4 and on MariaDB 10.11.20
  (`tests/MySql`); the release migrations, seeding, rollback, backup, restore and the operations checks were rehearsed
  on a private MariaDB 10.11.20 copy (runbook §7). The production server itself was not seen.
- The production server's TLS, firewall, file permissions and backups: operator checks in
  [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md).

## 7. Release checks (production, by the operator)

1. `php artisan humiq:config:validate --as-production` passes (debug off, HTTPS URL, keys set, mail, storage).
2. `HUMIQ_AUDIT_CHAIN_KEY` set to a random 64-character value kept in the secret store; `HUMIQ_AUDIT_ANCHOR_DISK`
   points at storage the web server cannot overwrite (a separate bucket or host).
3. `composer audit` and `npm audit --omit=dev` clean on the release build.
4. `SESSION_SECURE_COOKIE=true` behind HTTPS; HSTS on (`humiq.security.hsts_max_age`).
5. API keys issued before M3: review their scopes on Integrations → API keys.
