# RMS → HumIQ integration: final acceptance report

Branch `feature/api_interagion_rms_dec_8` (base 819f70f5). Work date 2026-12-08. This work committed, pushed and
deployed nothing, and touched no production database. The owner later committed it as `13aa6b93` and pushed it to
`main`, `production` and `test`. RecruitmentEdge (RMS, HEAD 807bce0) was read and run only in its own test environment and
was not changed.

**Final status: COMPLETE WITH EXTERNAL DEPENDENCIES.** HumIQ's side is built and tested. The two products' real code
agrees on every message, and on a local machine they now talk over real HTTP in both directions (§18, part 3). It is
**not** production-ready:
- The two transport fixes are uncommitted and not deployed:
  - G18 in HumIQ: until it is deployed, no HumIQ webhook, workflow webhook, SSO call or RMS document fetch works in
    any environment.
  - R6 in RecruitmentEdge: until it is deployed, RMS cannot send anything to HumIQ, nor any webhook to any receiver.
- The MySQL concurrency suite has not been run, and the other items in §19 need people outside this change.

---

## 1. Existing architecture reviewed

Read in the repository, not from earlier reports:

- Rules and conventions: CLAUDE.md, `docs/architecture/*`.
- Integration Hub and webhooks:
  - Integration Hub models and services: `IntegrationSystem`, `InboundEvent`, `InboundEvents`, `ProcessInboundEvent`.
  - `Signature` (HMAC over `timestamp.body`), `ApiKeys`, `ExternalReferences`, `IntegrationMappings`, `LinkableEntities`.
  - The webhook outbox (`Webhooks`, `WebhookEventBridge`, `PayloadGuard`) and outbound safety (`SafeHttp`, `OutboundUrlGuard`).
- Employee creation and lifecycle:
  - Creation and codes: `CreatePreEmployeeAction`, `HireEmployeeAction`, `EmployeeCodeGenerator`.
  - Lifecycle: `LifecycleEngine`, `ReturningEmployees`, `UpcomingJoiners`, `MasterResolver` and master applicability.
- Filament admin: the Integration hub resources.
- Platform:
  - Tenancy and data scope: `BelongsToTenant`, `TenantContext`, `AccessScope`.
  - Audit: `Auditable`, `AuditRecorder`, the hash chain.
  - Docs and tests: the OpenAPI generator and its drift check, the architecture tests.
- The RMS side: `HumiqClient`, `HumiqSignature`, `HumiqPayload`, `HumiqDelivery`, `HumiqOutbox`, `HumiqDocuments`,
  `HumiqWebhookReceiver`, `HumiqLifecycleHandler`, `HumiqConnectionService`, and RMS's admin page.
- The earlier prompts in `docs/prompts/rms-integration-*.md` were written before either side existed. Nothing in them was
  taken as built.

## 2. Integration gaps identified

The full list is in `docs/architecture/rms-integration-gap-report.md`.

**HumIQ gaps, G1–G17:**
- No handler for any RMS event type (blocker).
- The connection test worked only by provoking a 422.
- The creation path:
  - looked masters up by code only (RMS sends names);
  - recorded a released offer as accepted;
  - did no returning-employee check;
  - sent no `employee.created`.
- Webhook payloads:
  - `employee.created` had no RMS references;
  - `employee.not_joined` was not subscribable and carried no reason;
  - there was no webhook for a joining-date change.
- Webhook scoping: every endpoint received every employee, and there was no per-employee order.
- No "needs review" state for events.
- Mapping gaps (levels, salary structures, managers).
- No system actor for upcoming-joiner changes.
- No "candidate declined" reason.
- No check on which integration kind may send which event.
- No document transfer.
- Nowhere to keep the offer data.
- No Connect wizard or connection page.
- Documentation still described a proposal.
- G17, found by the live check: setup-order deadlock (§18).

**RMS-side limits, R1–R5** (reported, not changed):
- R1: RMS always sends date of birth, gender, grade, level and salary template as null.
- R2: RMS refuses a re-link on the same application.
- R3: the Test button's 422 branch is no longer needed.
- R4: RMS's "joined" handling needs a joining record in RMS.
- R5: after acceptance, RMS's own joining record keeps the offer's original date.

## 3. Changes implemented

**Hub**
- `connection.test` is answered by the hub itself: 200 `connected`, nothing stored, last-test time kept.
- New `needs_review` state, with questions, answers, reprocess and close.
- Recruitment events are taken only from recruitment-kind integrations.
- Each event records its application reference and the employee it created.
- Events for one application are applied in order. A later event waits behind a parked one. A sweep releases events
  that have waited too long. Each field remembers which RMS event last set it, so an older event never overwrites a
  newer value.
- Audit entries carry the source `integration:<code>`.

**Employment**
- One `RecruitmentHandOver` per RMS application, plus the `RecruitmentHandOvers` service behind all seven events.
- Masters resolve mappings first, then name or code, checked against the company. Values that don't resolve are parked
  for HR. A master is never created.
- Returning employees and possible duplicates are parked for HR.
- HumIQ generates the employee code.
- The offer is recorded as released, not accepted.
- Offered CTC is kept encrypted, as a draft for HR only.
- Withdrawn or declined → not joining, with a reason. Someone who has joined is never closed.
- Date changes go through `UpcomingJoiners`.
- Candidate updates change only the fields RMS sends.
- A listener keeps the hand-over in step with HR's "Mark as joined", "Not joining" and "Re-employ".

**Webhooks**
- `employee.created` carries the id, code, `source: rms` and `external_references`.
- `employee.not_joined` carries the reason.
- There is one webhook for a joining-date change: `employee.joining_date_changed`.
- A receiver bound to an integration hears only about the joiners that integration handed over, in order per employee.
  Later deliveries wait behind a failed one.
- A receiver can be created before its URL is known. Its deliveries are held until the URL is added.

**Documents**
- Fetched by a queued job through `SafeHttp`/`OutboundUrlGuard`.
- Each file is checked for size, type and SHA-256.
- Files are stored as employee documents pending verification.
- Pay slips and bank documents are never taken.
- A failed transfer never blocks the joiner.

**Admin**
- A Connect-a-recruitment-system wizard.
- A connection page: health, counts, events with needs-review answers, hand-overs, deliveries, draft salary, document
  retry, settings, rotations, pause and the kit.

**Data scope**
- Hand-overs follow the reader's access scope.
- The integration's own processing reads every row.

**Docs**
- The contract, `rms-integration.md`, OpenAPI and the generated RMS connection kit.

## 4. Files created

**Domain: Employment**
- `app/Domain/Employment/Models/RecruitmentHandOver.php`
- `app/Domain/Employment/Services/RecruitmentHandOvers.php`
- `app/Domain/Employment/Services/RecruitmentMasters.php`
- `app/Domain/Employment/Services/RecruitmentDocuments.php`
- `app/Domain/Employment/Support/RecruitmentOffer.php`
- `app/Domain/Employment/Jobs/TransferRecruitmentDocuments.php`
- `app/Domain/Employment/Listeners/SyncRecruitmentHandOver.php`

**Domain: Integration**
- `app/Domain/Integration/Handlers/RecruitmentEventHandler.php`
- `app/Domain/Integration/Services/RecruitmentConnections.php`
- `app/Domain/Integration/Support/RecruitmentConnectionKit.php`
- `app/Domain/Integration/Exceptions/IntegrationNeedsReview.php`
- `app/Domain/Integration/Contracts/RestrictsSystemKinds.php`
- `app/Domain/Integration/Contracts/ReferencesSubject.php`

**Command**
- `app/Console/Commands/GenerateRmsConnectionKit.php` (`humiq:rms-kit [--check]`)

**Admin pages and views**
- `app/Filament/Pages/ConnectRecruitmentSystem.php`
- `app/Filament/Pages/RecruitmentConnection.php`
- `resources/views/filament/pages/connect-recruitment-system.blade.php`
- `resources/views/filament/pages/connect-recruitment-system/submit.blade.php`
- `resources/views/filament/pages/recruitment-connection.blade.php`

**Migration**
- `database/migrations/2027_02_16_100001_create_recruitment_hand_overs.php`

**Docs**
- `docs/architecture/rms-integration.md`
- `docs/architecture/rms-integration-gap-report.md`
- `docs/architecture/rms-integration-acceptance-report.md` (this file)
- `docs/api/rms-connection-kit.md`

**Tests**
- `tests/Feature/Integration/RecruitmentHandOverTest.php` (30 tests)
- `tests/Feature/Integration/RecruitmentConnectionTest.php` (22 tests)
- `tests/Feature/Integration/RecruitmentTestHelpers.php`
- `tests/MySql/RecruitmentHandOverConcurrencyTest.php` (3 tests)

## 5. Files modified

**Audit and employment**
- `app/Domain/Audit/Enums/AuditAction.php`: parked, answered and dismissed events; connection created; hand-over linked.
- `app/Domain/Employment/Actions/CreatePreEmployeeAction.php`: offer stays released; announce flag; `employee.created`.
- `app/Domain/Employment/Events/EmploymentEvent.php`
- `app/Domain/Employment/Services/ReturningEmployees.php`: `rehireBlocked`.
- `app/Domain/Employment/Services/UpcomingJoiners.php`: system actor; `employee.joining_date_changed`.

**Webhooks**
- `app/Domain/Enterprise/Models/WebhookEndpoint.php`: integration binding; `awaitingUrl`.
- `app/Domain/Enterprise/Models/WebhookDelivery.php`: `subject_key`.
- `app/Domain/Enterprise/Services/Webhooks.php`: integration filter, per-employee order, held deliveries.
- `app/Domain/Enterprise/Services/WebhookEventBridge.php`: reason, joining date, RMS context.

**Integration Hub**
- `app/Domain/Integration/Models/InboundEvent.php`
- `app/Domain/Integration/Models/IntegrationSystem.php`
- `app/Domain/Integration/Services/InboundEvents.php`
- `app/Domain/Integration/Services/IntegrationMappings.php`
- `app/Domain/Integration/Support/LinkableEntities.php`
- `app/Domain/Offboarding/Support/DataInventory.php`: `recruitment_hand_overs` added to exports and erasure.

**Filament admin**
- `app/Filament/Resources/InboundEvents/InboundEventResource.php`
- `app/Filament/Resources/IntegrationSystems/IntegrationSystemResource.php`
- `app/Filament/Resources/IntegrationSystems/Pages/ListIntegrationSystems.php`

**API, providers and config**
- `app/Http/Controllers/Api/V1/IntegrationController.php`
- `app/Providers/AppServiceProvider.php`
- `app/Support/Api/OpenApiGenerator.php`
- `config/humiq.php`: handlers, the `candidate_declined` reason, webhook catalogue.

**Docs**
- `docs/api/openapi.json`
- `docs/architecture/integration-contract.md`

**Not part of this work.** Four files in the same working tree were changed by someone else during the run (13:22–13:28):
- `app/Domain/Configuration/Services/SetupCatalogue.php`
- `tests/Feature/HroneParity/HappinessIndexTest.php`
- `tests/Feature/HroneParity/PolicyWizardTest.php`
- `tests/Feature/HroneParity/SetupCentreTest.php`

They were left untouched. The full run in §14 includes them.

**Changed after the owner's commit** (G18, §18 part 3; uncommitted)
- `app/Support/Http/SafeHttp.php`: Guzzle's `protocols` option replaces `CURLOPT_PROTOCOLS_STR` in the `curl` option.
- `tests/Feature/Security/OutboundSsrfTest.php`: a test through Guzzle's real cURL handler.
- `phpunit.xml`: the outbound guard's safe defaults, so a local `.env` cannot weaken the tests.

## 6. Database migrations

There is one migration: `2027_02_16_100001_create_recruitment_hand_overs`.

**New table `recruitment_hand_overs`**
- Columns:
  - tenant and integration;
  - RMS references (candidate, application, offer, requisition);
  - person and employee;
  - status and returning flag;
  - offer fields, with `offered_ctc` encrypted;
  - position names and the ids they resolved to;
  - manager, documents, field versions;
  - not-joined reason and the last event.
- Unique on (tenant, integration, application).

**Added columns**
- `inbound_events`: `subject_reference`, `employee_id`, `review`, `review_answers`.
- `integration_systems`: `last_tested_at`.
- `webhook_endpoints`: `integration_system_id`.
- `webhook_deliveries`: `subject_key`.

All constraint and index names are given explicitly, within MySQL's 64-character limit. `down()` drops foreign keys by
name on MySQL and by column on SQLite.

## 7. Event handlers

| Event | Handling |
|---|---|
| `offer.released` | Creates the upcoming joiner (pre-boarding), or keeps the offer until acceptance when the connection is set to wait for it |
| `offer.accepted` | Records the acceptance once; creates the joiner when the connection waits for acceptance |
| `offer.revised` | Corrects the planned hire in place (position, manager, date); never creates a second employee |
| `offer.withdrawn` / `offer.declined` | Not joining, with reason `offer_withdrawn` / `candidate_declined` (or RMS's own reason); someone who has joined is never touched |
| `joining.date_changed` | Moves the date through `UpcomingJoiners`; a date already past is refused |
| `candidate.updated` | Changes only the fields RMS sends; never clears a field |
| `connection.test` | Answered by the hub: 200 `connected`; nothing stored |

## 8. Employee creation workflow

1. Signed event received.
2. Tenant identified by the API key.
3. Idempotency checked.
4. Recruitment kind checked.
5. Waits if an earlier event for the same application is unfinished.
6. Known candidate? Linked, or parked.
7. Returning employee or duplicate? Parked for HR.
8. Joining date checked.
9. Masters resolved: mapping, then name or code, then applicability to the company. Anything else is parked.
10. `CreatePreEmployeeAction`: HumIQ's code series, state pre-boarding, offer recorded as released.
11. External references linked, upcoming joiner recorded, timeline entry, audit entry.
12. Documents queued.
13. `employee.created` published.

Before joining, the joiner is never eligible for payroll. HR marks them joined on the day. Offered pay becomes an HR
draft only when HR chooses ("Draft salary"); it is never approved automatically.

## 9. Webhook implementation

- Outbox written inside the HR change's own transaction; delivered by `humiq:webhooks:deliver` every minute.
- Signed with HMAC-SHA256 over `timestamp.body`. Headers: `X-HumIQ-Event`, `X-HumIQ-Delivery` (= body `id`, stable
  across retries), `X-HumIQ-Timestamp`, `X-HumIQ-Signature`, and `X-HumIQ-Signature-Previous` during a rotation.
- Retried up to 5 times with backoff, then kept as a dead letter until replayed. Later deliveries about the same
  employee wait behind it, so RMS always receives them in order.
- A failed delivery never undoes the HR change.
- Pay keys are stripped (`PayloadGuard`).
- Events: `employee.created`, `employee.joined`, `employee.not_joined`, `employee.joining_date_changed`.

## 10. Employee-code synchronisation

HumIQ owns the code. `employee.created` carries `employee_id`, `employee_code`, `source: rms`, `integration`,
`external_references {candidate, application, offer, requisition}` and `external_reference`.

External references are stored per tenant and integration. One employee is never linked to two candidates, and a
candidate never gets a second upcoming joiner.

In the live check, RMS linked every code HumIQ generated (EMP00001–EMP00004) to the right candidate.

## 11. Integration wizard status

**Built.** Steps:
- Connection (name, code)
- Companies
- Joiners (create on release or on acceptance; the pre-boarding mail preference)
- Receiver (optional)
- Review (Outcome card)

The API key, signing secret and webhook secret are shown once, and the kit can be downloaded. The connection page covers:
- Health: connected, paused, authentication failures, webhook failures, receiver URL missing.
- Counts, event history, needs-review answers, reprocess and close.
- Hand-overs, deliveries, retry, draft salary.
- Settings, rotations (API key, signing secret, webhook secret), pause and resume, Add receiver URL.

The pre-boarding invitation preference is stored but sends nothing yet. Pre-boarding sign-in waits on owner decision
WRK-7.

## 12. Security audit results (Part 13)

| # | Check | Result | Evidence |
|---|---|---|---|
| 1 | Integration belongs to the right tenant | Pass | `BelongsToTenant`; tenant decided by the key; C: "gives each organisation its own connection", "reports the event status … same organisation only" |
| 2 | API key bound to its integration | Pass | Key issued for the connection, checked per system; C: "refuses a connection test with a bad signature, an old timestamp, a wrong key …" |
| 3 | Recruitment-kind only | Pass | `RestrictsSystemKinds`; C: "takes recruitment events only from a recruitment integration" |
| 4 | Only permitted companies | Pass | Connection `company_ids` plus applicability; H: "refuses a company the connection may not hire into …", "asks HR for the company …", "checks that a location applies …" |
| 5 | Other tenants' candidates | Pass | Hand-overs tenant-scoped, unique per tenant, integration and application; C: "gives each organisation its own connection" |
| 6 | Other tenants' employees | Pass | Event status API and connection page refuse other organisations; C: "reports the event status …", "refuses the connection page for another organisation's …" |
| 7 | Other tenants' documents | Pass | Files kept on the private disk as tenant-owned employee documents; HumIQ serves nothing to RMS; C: "fetches the documents …", "never fetches a document from a private address" |
| 8 | Keys and signing secrets protected | Pass | API key hashed (SHA-256); signing secret encrypted; C: "connects a recruitment system in one step …" |
| 9 | Webhook secret protected | Pass | Encrypted, shown once, rotatable with grace; C: "connects … in one step", "runs the Connect wizard and shows the credentials once" |
| 10 | Constant-time comparison | Pass | `hash_equals` in `Signature`, `ApiKeys`, payload hash |
| 11 | Stale timestamps refused | Pass | C: "refuses a connection test with … an old timestamp …" |
| 12 | Duplicates not processed | Pass on SQLite | H: "records an acceptance … the same event twice is a duplicate"; C: "answers a signed connection test with 200, stores nothing …". MySQL race test written, **not run** (§15) |
| 13 | Admin actions audited | Pass | Connection created, settings and rotations (audited models and services), answers, reprocess, dismiss, hand-over linked |
| 14 | No secrets or PII in logs | Pass | Payload encrypted and purged; results hold references only (H: "records the audit trail … never the offered pay"); page without secrets (C: "shows the connection's health … without secrets"); document URLs redacted (C: "fetches the documents …") |

H = `RecruitmentHandOverTest`, C = `RecruitmentConnectionTest` (test names abridged).

## 13. Tenant isolation results

- Architecture tests pass, including the rules added since: tenant-scoped models, `ScopedByEmployee` on every
  employee-linked model, and no RMS dependency.
- The live checks found one gap: an `employee()` link on events without the access scope. Fixed: hand-overs now follow
  the reader's data scope, and events keep `employee_id` as a plain reference. Covered by C: "shows a data-scoped reader
  only the hand-overs and joiner codes inside their access scope".
- RMS tables, RMS connections and RMS packages: none in HumIQ.

## 14. Full test results

**Full suite** (`php artisan test --compact` on SQLite in memory, 13:28–17:32, 14,637 s)
- **3,836 passed, 0 failed, 148 skipped** (68,042 assertions); exit code 0.
- The 148 skipped are the whole `tests/MySql` suite (148 tests), which skips without a MySQL test database. That
  includes the three new RMS race tests (§15).
- The run used environment variables that bypass the cached config, routes and events (the same effect as
  `config:clear`, without touching the local app's caches).
- During the run, other work edited four files outside this change: the task inbox (`UnifiedInbox`, `TaskInbox`, its
  view) and `TwoPersonPayApprovalTest`. The suite still passed.

**Targeted runs on the final code**
- RMS files:
  - HandOverTest: 30/30 (the codes test was run alone).
  - ConnectionTest: 22/22.
- Webhooks, SSRF, enterprise, all integration tests, architecture tests and the legacy pre-employee API: 239/239.

**The 40 required scenarios** (H = HandOverTest, C = ConnectionTest, E2E = §18)

| Part 15 # | Covered by |
|---|---|
| 1–4 creation, code, `employee.created` queued, references | H "creates an upcoming joiner in preboarding …" |
| 5 duplicate event | H "records an acceptance … the same event twice is a duplicate"; MySQL race 1 (not run) |
| 6 accepted | H "records an acceptance …", H "waits for acceptance …" |
| 7 revised | H "applies a revision … never a second employee" |
| 8 withdrawn | H "marks the joiner as not joining when the offer is withdrawn …"; E2E B |
| 9 declined | H "uses the candidate's reason when the offer is declined …"; E2E C |
| 10 joining date | H "moves the joining date …", H "keeps the joining date HR moved here …"; E2E D |
| 11 candidate updated | H "updates only the candidate fields RMS sends …" |
| 12 / 13 trigger on release / on acceptance | H "creates an upcoming joiner …" / H "waits for acceptance …" |
| 14 disabled | C "changes the companies and the trigger, pauses and resumes", C "refuses a connection test … a paused connection" |
| 15 connection test | C "answers a signed connection test with 200 …" |
| 16 / 17 several companies / company not allowed | H "asks HR for the company …" / H "refuses a company the connection may not hire into …" |
| 18 / 19 names / codes | H "creates an upcoming joiner …" / H "resolves the values RMS sends as codes as well as names" |
| 20 / 21 parked / mapping and reprocessing | H "parks an unknown value for HR, never creates a master, and remembers HR's mapping …"; E2E D |
| 22 returning employees | H "parks a candidate who matches an earlier employee …", H "links a known candidate who left …" |
| 23–26 created / joined / not joined / date webhooks | C "signs the webhook …", H "follows HR …", H "marks the joiner as not joining …", H "moves the joining date …"; E2E |
| 27–29 invalid signature / stale timestamp / duplicate | C "refuses a connection test with a bad signature, an old timestamp …"; RMS receiver duplicate acknowledged once (§18) |
| 30 retry after a failure | C "delivers the events about one joiner in order, and a failure never undoes …"; E2E 503 then delivered |
| 31–35 tenant / company / API key / documents / IDOR | C "gives each organisation its own connection", H "refuses a company …", C "… a wrong key …", C "never fetches a document from a private address", C "reports the event status … same organisation only", C "refuses the connection page for another organisation's …", C "shows a data-scoped reader …" |
| 36–38 offered CTC draft / draft not approved / not payroll-eligible | C "keeps the offered pay for HR only …" |
| 39 legacy pre-employee API | `tests/Feature/Api/PreEmployeeApiTest.php` (passes) |
| 40 onboarding unaffected | Onboarding and lifecycle suites in the full run |

**Test DB guard**
`php artisan config:clear` was **not** run. The local config, route and event caches stay in place for the running app.
Every test run pointed `APP_CONFIG_CACHE`, `APP_ROUTES_CACHE` and `APP_EVENTS_CACHE` at missing files (`APP_ENV=testing`,
SQLite in memory). That has the same effect for the tests, and Pest never sees the cached MySQL configuration.

## 15. MySQL test results

**Not run.**
- `tests/MySql/RecruitmentHandOverConcurrencyTest.php` covers three races:
  - the same release delivered twice at once;
  - a release and an acceptance processed by two workers at once;
  - two applications of one candidate at once.
- It needs `HUMIQ_MYSQL_CONCURRENCY_DB` (a disposable database whose name contains "concurrency") and pcntl.
- This machine's MySQL has only `hcm`. The app user cannot create a database, and root is blocked.
- On SQLite the three tests skip, as the other MySQL suites do.

**What protects against the races on MySQL** (to be confirmed by running the suite):
- the inbound-event unique key;
- the leased claim;
- `lockForUpdate` on the hand-over;
- the unique key on (tenant, integration, application).

## 16. Migration replay results

**SQLite (scratch file database):**
- Every migration from fresh: OK.
- Rollback of the RMS migration: first failed, because SQLite cannot drop a foreign key by name. Fixed in `down()`.
- Rollback, re-apply, then rollback and re-apply again: OK. Tables, columns and foreign keys return to the same state
  each time (inbound_events 2↔3 foreign keys, webhook_endpoints 1↔2).

**MySQL:**
- Forward migration on the local development database `hcm`, after the full suite: OK (0.85 s), nothing else pending.
  That makes the new pages work in the local app. It is not a production database.
- Rollback and full replay on MySQL: not run. They need a disposable database (§15).

## 17. OpenAPI validation

- `php artisan humiq:openapi --check`: up to date, 132 operations.
- New in the spec: the events endpoint's 202/200/401/403/409/422 answers, the `InboundEventStatus` and `ConnectionTest`
  schemas, `RecruitmentOffer`, `RecruitmentJoinerData` and the `recruitmentJoiner` webhook.
- `php artisan humiq:rms-kit --check`: up to date.
- Both checks are also asserted by C: "keeps the published connection kit and the OpenAPI description in step with the code".

## 18. RMS compatibility results

Both applications ran their own code on test databases with fictional data. Evidence and scripts are in
`~/.cache/humiq-rms-compat/`, outside both repositories. Neither repository was changed by the checks.

**1. Byte-for-byte replay**
- RMS released an offer (with an offer letter and a résumé) and pressed Test.
- HumIQ accepted the exact bytes and signature:
  - Test → 200 `connected`, nothing stored.
  - Release → 202; a pre-boarding joiner was created.
  - Both documents fetched, SHA-256 matched, filed pending verification.
- HumIQ's three webhooks (created, date changed, joined) were posted byte for byte to RMS's receiver. Signature
  accepted, a duplicate acknowledged once, code linked, date recorded, joining marked joined.
- RMS read HumIQ's answers to its requests as success.

**2. End to end** (`e2e/run.sh`): two applications, two SQLite files, each request handed to the other side's real HTTP
kernel.

Setup:
- Connect and Test, in the order both admin screens allow.

Offers released (A–D):
- A, B and C were created. D was parked (unknown designation); HR mapped it and D was created.
- RMS linked all four codes.

RMS changes:
- A accepted → HumIQ recorded the acceptance.
- B withdrawn and C declined → not joining in both (`offer_withdrawn`, `candidate_declined`).
- D accepted and its date moved in RMS → the same date (2027-01-03) in both.

HR marks A joined:
- RMS's receiver failed the first delivery (503).
- HumIQ retried and delivered.
- RMS marked A joined on HumIQ's date.

End state:
- The same codes, states, dates and references on both sides.
- RMS outbox: 9/9 delivered. HumIQ deliveries: 8/8 delivered.

**Found and fixed by these checks**
- Setup-order deadlock (G17). RMS saves its connection only with the webhook secret and shows its receiver URL
  afterwards, while the wizard demanded that URL before issuing the secret. Now:
  - the wizard issues all secrets without a URL;
  - deliveries are held until the URL is added (no attempt spent, nothing sent to an empty URL);
  - the page shows "Receiver URL missing" and offers Add receiver URL;
  - the kit lists the setup order.
- Stale date on acceptance. RMS's acceptance repeats the offer's original date after HR moved it in HumIQ. HumIQ keeps
  HR's date, because an RMS value applies only when RMS changed it (H: "keeps the joining date HR moved here …").
- RMS's own joining record still shows the old date (R5, RMS-side).

**Limit of parts 1 and 2.** Both handed each request to the other application's HTTP kernel in the same process,
and so never ran Guzzle's transport. Part 3 did.

**3. Real HTTP on one machine** (after this report was first written, 2026-12-08 evening)

Setup:
- HumIQ at `http://localhost:8000` (local database `hcm`, organisation Demo Group).
- RMS at `http://rms.localhost:8001` (local database `hrms`, its one organisation, no candidates).
- Each had its own web server and workers, and was connected in the documented order.
- Local-only settings, not for production:
  - HumIQ: `HUMIQ_OUTBOUND_ALLOW_HTTP`, `HUMIQ_OUTBOUND_ALLOWED_HOSTS=rms.localhost`, port 8001.
  - RMS: `HUMIQ_ALLOW_PRIVATE_NETWORK=true`.

Two transport defects found:
- **G18 (HumIQ, fixed).** `SafeHttp` passed `CURLOPT_PROTOCOLS_STR` in Guzzle's `curl` option. Guzzle 8, in the lock
  file since the first commit, refuses that before connecting. So every outbound request failed before it left the
  server: webhooks, workflow webhook steps, SSO calls and RMS document fetches. Tests fake the HTTP client and never
  saw it.
  - Fix: the same protection, passed as Guzzle's own `protocols` option. The address pin (`CURLOPT_RESOLVE`) is
    unchanged.
  - New test, "hands Guzzle options its own cURL handler accepts …", sends through Guzzle's real cURL handler. It
    fails on the old code with the production error.
  - `phpunit.xml` now pins the outbound guard's safe defaults, so a local rehearsal's `.env` cannot weaken the tests.
- **R6 (RecruitmentEdge, fixed at the owner's request, uncommitted).** `HumiqClient::send()` asked for
  `stream => true` together with a `curl` option (`CURLOPT_RESOLVE`). With streaming on, Guzzle uses its stream
  handler, which refuses any `curl` option. So every RMS → HumIQ request (events and the Test button) failed as "Could
  not reach HumIQ (InvalidArgumentException)". RMS's general outbound webhooks (`WebhookDeliveryService`) had the same
  defect, so no RMS webhook reached any receiver.
  - Fix: both drop `stream`, keep the pin, and cap the answer with Guzzle's `progress` option
    (`SafeDestination::answerLimit()`, 1 MiB). Guzzle 8 allows neither a cURL size option nor most other `curl`
    options (it keeps an allow-list).
  - Files: `SafeDestination`, `HumiqClient`, `WebhookDeliveryService`, `phpunit.xml`, and the new
    `tests/Feature/Api/OutboundTransportTest.php`.
  - Evidence:
    - The new tests fail on the old code with the production error.
    - RMS API and unit tests: 294/294.
    - A 3 MiB answer is stopped at the limit, with and without a declared length.
  - Other uncommitted RMS changes, made by someone else on 2026-12-08 around 14:00 (a paused-HumIQ retry), were left
    untouched.

Result after both fixes (RMS on default PHP settings):
- RMS Test connection: "Connected: HumIQ accepted the API key, the integration code and the signature."
- HumIQ Send a test: HTTP 200 `{"status":"ok"}`. The test queued before the fix was then delivered too.
- No offer was released locally: RMS's organisation has no candidates, jobs or departments.

**Not covered live**
- Two deployed instances (TLS, public DNS, egress, production workers). It needs both products on test hosts after the
  G18 and R6 fixes are deployed.

## 19. Remaining dependencies

**Run on MySQL**
1. The concurrency suite and the migration replay, against a disposable database (§15, §16).

**Production setup (infrastructure)**
2. HTTPS host names for both products, outbound HTTPS allowed in both directions, and public DNS. The SSRF guards refuse
   private addresses: correct, but test hosts need public addresses or RMS's own rehearsal switch.
3. Queue worker and scheduler running in production. HumIQ: `humiq:integrations:process` and `humiq:webhooks:deliver`
   every minute, and the documents queue. RMS: its delivery job and `integrations:sweep`.

**RMS follow-ups (outside this repository)**
- **R6, blocks production until deployed:** fixed in the RecruitmentEdge working tree (§18, part 3). Commit and
  deploy it before switching any connection on.
4. R2: allow a re-link on the same application after "not joined".
5. R4: "joined" before acceptance in RMS.
6. R5: use the date RMS recorded on its link when it creates the joining.
7. R3: optionally drop the 422 branch of the Test button.

**Owner and tenant decisions**
8. WRK-7: pre-boarding sign-in for joiners. The invitation preference is stored, not acted on.
9. Each tenant: an employee code series per hiring company, active document types (OFFER, OTHER, OTHER_GOVT_ID,
   ADDRESS_PROOF, DEGREE, EXPERIENCE_LETTER, RELIEVING), and a "not joined" reason configured in RMS.
10. Review and deploy: by the owner. The owner committed this work as `13aa6b93` and pushed it to `main`, `production`
    and `test`.
    - The G18 fix came later: `app/Support/Http/SafeHttp.php`, `tests/Feature/Security/OutboundSsrfTest.php` and
      `phpunit.xml`. It is uncommitted and must be deployed. Without it, every HumIQ outbound call fails.
    - Before switching the connection on in production, run the §20 deploy steps there: the migration and the cache
      refresh.

**Release gate**
11. The programme-level release register (G1–G15, statutory verification, the open gate items in earlier reports) is
    unchanged by this work. This integration adds no production-readiness claim.

## 20. Production configuration instructions

**Deploy**
1. `php artisan migrate --force`. There is one new migration. No new permission keys; `humiq:sync-permissions` is
   harmless.
2. Refresh the caches so the new pages appear: `php artisan config:cache`, `route:cache`, `filament:cache-components`.
   The existing `deploy.sh` runs these.
3. Make sure the queue worker and scheduler are running (§19.3).

**Connect, per organisation, in this order**

4. HumIQ: Integrations → Integration hub → Connect a recruitment system.
   - Fill in name and code, the companies it may hire into, and when to create the joiner.
   - Leave the receiver URL blank if RMS has not shown it yet.
   - Copy the API key, signing secret and webhook secret. They are shown once.
5. RMS: Administration → HumIQ → Set up connection.
   - Enter the HumIQ URL, the connection code, the three values and a "not joined" reason.
   - Switch the connection on. RMS then shows its receiver URL.
6. HumIQ, connection page: Add receiver URL (RMS's URL). Any webhooks made meanwhile go out in order.
7. RMS: Test connection. The answer should be "Connected". HumIQ: Send a test; RMS answers 200.
8. Masters: names RMS uses that HumIQ does not know are parked the first time. HR maps each once on the connection
   page, and the mapping is remembered.
9. Rotation:
   - API key and signing secret: rotate in HumIQ, then paste the new value in RMS. The old one stops at once.
   - Webhook secret: rotate with a grace period of 1–72 hours, then update it in RMS.
10. Pause from either side when needed. RMS keeps its events and sends them, in order, when switched back on.
