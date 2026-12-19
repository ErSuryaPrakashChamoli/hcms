# HumIQ — integration status (RecruitmentEdge RMS)

Status: 2026-12-17 (integration readiness closure; launch closure). Contract: [docs/api/rms-handover-contract.md](../api/rms-handover-contract.md), version 1.1;
generated partner kit: [docs/api/rms-connection-kit.md](../api/rms-connection-kit.md). Acceptance verdict and answers:
[HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md).

Evidence levels: **A** implemented and covered by automated tests · **B** tested between two running systems on one
machine · **C** tested between two separate staging servers · **D** verified in production.

| Level | State |
|---|---|
| A | Done on both sides (sections 2–4) |
| B | Done. The sixth rehearsal ran on both `production` branches, HumIQ `8682cefb` and RecruitmentEdge `ab1da7e`, on 2026-12-19: **83 of 83 checks passed**, 13:37 → 13:47 IST. Before it, five rehearsals (section 5); the second (2026-12-16), the third (after the dependency updates), the fourth and the fifth (launch closure, on HumIQ `59fbb4b9` and RecruitmentEdge `a4b9333`, 2026-12-17; HumIQ's final `db76ea56` changes only the entitlement observation window, D71) ran the whole 16-step journey and every failure case; the fifth added joining-date changes during outages, non-joining, an unknown department and an out-of-order event |
| C | **Not run**: no staging servers or credentials exist. Procedure: [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) |
| D | **Not done**: RecruitmentEdge's contract 1.1 is not released, and no organisation uses the formal hand-over |

HumIQ works without RMS. Manual hire, bulk import and the employee API are independent channels and are tested on
their own (`tests/Feature/Employment/*`, `tests/Feature/Imports/*`, `tests/Feature/Api/EmployeeApiTest.php`). The RMS
connection is optional per organisation.

## 1. Boundary

| Rule | State | Evidence |
|---|---|---|
| Separate databases, no shared credentials | Held: HumIQ has no RMS connection, model, migration or package; RMS reaches HumIQ only over HTTPS | `ArchitectureTest` ("carries no RecruitmentEdge namespace…") |
| RMS never reads or writes HumIQ's database; HumIQ never queries RMS's | Held | same; RMS side reviewed in its repository |
| No employee created prematurely | Held: a hand-over creates an upcoming joiner (pre-employee / pre-boarding), never an active employee; joining needs `ConfirmJoiningAction` through the joining gate | `RecruitmentFormalHandOverTest`, `JoiningReadinessTest`, `RmsContractFixturesTest` |

## 2. Contract items, HumIQ side

| Item | HumIQ | Tests |
|---|---|---|
| Authentication | API key bound to one connection; HMAC-SHA256 signature over `timestamp.body`, 300 s window, checked before parsing | `RecruitmentConnectionTest`, `RmsContractFixturesTest` (the committed RMS request, and one changed byte refused) |
| Hand-over event | `candidate.handed_over` with `handover.reference` creates or updates the upcoming joiner; refused without a reference | `RecruitmentFormalHandOverTest` |
| Identity and reference mapping | Candidate, application, offer, requisition and hand-over references stored as external references; organisation values matched by name, unknown ones parked for HR (`mapping`) | `RecruitmentHandOverTest`, `RecruitmentFormalHandOverTest` |
| Duplicates and returning people | Person matching; possible duplicates and returning employees parked for HR, never merged silently | `RecruitmentHandOverTest` |
| Idempotency and order | `event_id` idempotency per connection (same body → `duplicate: true`; different body → 409); older events never overwrite newer fields; a later event waits for an unfinished earlier one | `RecruitmentHandOverTest`, `RecruitmentFormalHandOverTest` |
| Documents | Downloaded once through `SafeHttp` (public addresses, no redirects, size limit); SHA-256 and type checked; stored privately as *pending* with origin `rms` and the sender's status kept as data | `RecruitmentFormalHandOverTest`, `RmsContractFixturesTest` (a file not matching its SHA-256 is never stored) |
| Acknowledgements | `employee.created`, `handover.on_hold` (reasons with who acts), `handover.rejected`, `document.correction_requested`, `employee.joining_date_changed`, `employee.joined`, `employee.not_joined`; signed, ordered per joiner, retried, dead-lettered, replayable; references only, no personal data | `RecruitmentFormalHandOverTest`, `RmsContractFixturesTest` (same shape as RMS's committed fixtures) |
| Rejection and corrections | Refusals carry an error code and message, never internals; HR's document rejection asks RMS for a corrected file | same |
| Retries and recovery | Inbound: queued processing with retries, lease expiry, dead letter, HR reprocess; outbound: 5 retries with backoff, then dead letter with replay | `IntegrationHubTest`, `RecruitmentHandOverTest` |
| Reconciliation | `GET /api/v1/integrations/{code}/handovers/{application_id}` (bound key only: 403 otherwise, 404 for another organisation) | `RecruitmentFormalHandOverTest` |
| Audit and monitoring | Every inbound event, decision and delivery audited; connection page counts (failed, dead-lettered, needs review); hand-over pipeline report | `RecruitmentFormalHandOverTest`, `RecruitmentConnectionTest` |

## 3. Contract items, RecruitmentEdge side

Built in the RecruitmentEdge repository on its own branch `feature/dec_14_feature`: commit `92c55d0`, then `3735b6d`
(the hand-over is read back as soon as HumIQ's employee events are applied, a lag found by the first live rehearsal),
then `dcadd96` (read-back 30 s after a re-send, D2; hand-overs needing attention on the HumIQ HRMS page, G1) and
`b05ee80` (a test read rows without an order and failed intermittently), `77875ed` (dependency security update: 130
Composer and 5 npm advisories, S21), `2b6b176` (Guzzle 8.8.1, S22) and **`0bec080`, the final RecruitmentEdge commit**
(a test that read the clock twice). All are pushed to RecruitmentEdge's `origin/feature/dec_14_feature` (owner,
2026-12-17) and merged into its `main` (`1e4b0c9`) and `production` (`ab1da7e`), read on 2026-12-19; deployment is not known here. Record: RecruitmentEdge `docs/integrations/humiq-contract-1.1.md`. HumIQ's side of
contract 1.1 is in `aaf69e5b`, which the owner pushed to `origin/main` and `origin/production` on 2026-12-15; the
closure fixes D1 and D3 are in `1f58eb3e`, on `origin/production` since the owner pushed `09b52a53` (2026-12-17).

| Item | RecruitmentEdge | Tests |
|---|---|---|
| Hand-over step | Joining record → **Hand over to HumIQ**: one confirmation listing what still blocks it; approver needs `joining.confirm` and `offers.release` and must see the candidate; reference `HO-YYYY-NNNNNN`; who approved is audited in RMS, never sent | `HumiqHandoverTest` |
| Checks before sending | Offer accepted, joining confirmed (setting, on), documents submitted or verified (setting), joining date set and not past, not already joined or closed, previous send not in flight or failed | `HumiqHandoverTest` |
| Event identity and retries | `candidate.handed_over` through the existing outbox in the approval's transaction; `event_id` fixed when written; byte-identical retries with the same `Idempotency-Key`; retried on no answer, 429 (after `Retry-After`) and 5xx; 409 `integration_inactive` = pause; other 4xx fail at once and block a new hand-over until handled | `HumiqHandoverTest` (order after the offer events, 429 and 5xx retries, other 4xx) |
| Documents | Stable opaque id (`DOC-` + 24 hex), SHA-256 of the exact bytes, signed link valid at most 24 h, MIME and size; only offer letter, résumé and joining documents (never salary slips or bank documents); production links HTTPS only | `HumiqHandoverTest`, `HumiqContractFixturesTest` |
| Acknowledgements | `handover.on_hold` (who acts: RMS or HumIQ HR), `handover.rejected`, `document.correction_requested` (the document becomes Rejected and is left out of the next send); only the latest send's acknowledgement changes the hand-over; repeats change nothing; unknown events still accepted and ignored | `HumiqHandoverTest` (signed posts of the committed fixtures) |
| Reconciliation | Reads HumIQ's status endpoint through the guarded client (HTTPS, pinned address, no redirects, size cap) once a day per open hand-over and at once after an acknowledgement it could not apply; trusts only a 200 naming the same application; never changes RMS's own joining record | `HumiqHandoverTest` |
| Boundary | No HumIQ database connection, credentials or models; HTTPS and the API key only | Reviewed (section 1) |

RecruitmentEdge test runs (SQLite, its own suite): at the final commit `0bec080`, the whole suite (`tests/Unit` and
`tests/Feature`) **3,098 passed, 0 failed (51,264 assertions)**; the same at `77875ed`. At `b05ee80`, before the dependency update, `tests/Feature/Api` and
`tests/Unit/Api` **231 passed, 0 failed** (2,933 assertions), and its tenancy, joining, documents, portal, security, governance, hardening and audit
tests **485 passed, 0 failed** (2,637 assertions). Earlier, at `3735b6d`: `tests/Feature/Api` and `tests/Unit/Api` **228 passed** (2,912 assertions); tenancy,
joining, documents, portal, security and audit regression **273 passed**. Its migration was replayed on MySQL 8.4
(fresh install of all 183 migrations, rollback and re-apply of the new one, identical schema). Two defects found while
building were fixed: the "still being sent" and "last send failed" checks compared an enum with a string and never
fired; a test helper kept the first fake answer.

## 4. Cross-repository contract check

Both repositories test against the same four JSON fixtures, generated by RecruitmentEdge
(`tests/Fixtures/humiq/*.json` there) and copied byte for byte to HumIQ (`tests/Fixtures/rms-contract-1.1/`):

| Fixture | RecruitmentEdge proves | HumIQ proves |
|---|---|---|
| `candidate.handed_over.json` (signed request) | It sends exactly this request for an approved hand-over | It accepts the request as sent, signature included, as an upcoming joiner only; one changed byte is refused |
| `handover.on_hold.json`, `handover.rejected.json`, `document.correction_requested.json` | Its receiver handles these acknowledgements | It sends acknowledgements of the same shape |

A change on either side that breaks the other fails one of the two suites. When the contract changes, regenerate the
fixtures in RecruitmentEdge, copy them to HumIQ, and run both.

## 5. Live rehearsals between two running systems (level B, 2026-12-16 and 17)

### 5.00 Fifth rehearsal: launch closure, the final commits (2026-12-17 19:38 → 19:48 IST)

HumIQ `59fbb4b9` on 127.0.0.1:8130 and RecruitmentEdge `a4b9333` on :8131; fresh databases, real HTTP, real workers, HumIQ's scheduler entry for inbound retries, no fakes; harness `~/.cache/humiq-rms-live5`. **83 checks passed, 0 failed.** Beyond the fourth run's journey and failure cases: no employee from an offer released or accepted (A and D), D's dropout to not joined with `employee.not_joined` read back, E held for an unknown department and reprocessed after mapping, an out-of-order `joining.date_changed` accepted and applied as no change, joining-date changes on both sides during outages with dead letters replayed in bulk (`WEBHOOK_REPLAYED` 0 → 2 → 4). RecruitmentEdge sent 22 events (all delivered); HumIQ applied 22 of 23 (1 refused by design) and sent 16 webhooks (all processed once); 11 of 11 documents match their SHA-256; no 5xx. Two earlier attempts on the same HumIQ code are recorded in [HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md) §E.3: a locked SQLite file in the rehearsal (not production's database) once delayed an inbound event, which HumIQ kept for retry as designed. Evidence: `~/.cache/humiq-rms-live5/evidence/` (no key or secret in it).

### 5.0 Fourth rehearsal: the final commits of both (2026-12-17)

HumIQ `97fc821b` on 127.0.0.1:8120 and RecruitmentEdge `0bec080` on :8121, after both took Guzzle 8.8.1 (S22); fresh databases, real HTTP, real workers, no fakes, the same harness (copied to `~/.cache/humiq-rms-live4`) and time stand-ins as 5.1. 2026-12-17 07:33 → 07:44 IST. **all 16 steps and every failure case passed, with no code changed and no defect found** (07:33 → 07:44 IST). Real HTTP ran in every direction on Guzzle 8.8.1: events to HumIQ, webhooks to RecruitmentEdge, document fetches, read-backs and the wrong-signature calls. Counts equal the third run: RecruitmentEdge 15 events (19 attempts); HumIQ 15 inbound (14 applied, 1 refused by design); 12 webhooks (32 attempts, 4 replays), all processed once by RecruitmentEdge; 7 documents stored with matching SHA-256. Access logs: HumIQ 15 × 202, 10 × 200, 1 × 409, 1 × 401; RecruitmentEdge 12 × 202, 7 × 200, 4 × 403 (the expired links), 1 × 401; no 5xx. D1, D2 (read back 31 s and 30 s after the re-sends) and D3 (`WEBHOOK_REPLAYED` 0 → 2 → 4) held, and the list of hand-overs needing attention (G1) was checked at five points. Evidence: `~/.cache/humiq-rms-live4/evidence/` (no key, secret or `APP_KEY` in it). The harness's checks now wait on database state between steps and record each check (`checks.log`: every one PASS).

### 5.0a Third rehearsal: after the dependency updates (2026-12-17, 01:20)

HumIQ `2cb7fb95` on 127.0.0.1:8120 and RecruitmentEdge `77875ed` on :8121, after both took the dependency update
(S21) and RecruitmentEdge its D4 and D5 fixes; fresh databases, real HTTP, real workers, no fakes, the same harness
and time stand-ins as 5.1 (01:20 → 01:36 IST). **All 16 journey steps and every failure case passed; no code was
changed and no defect found.** D1 (first re-send recovered the expired files), D2 (read back 30 s and 31 s after the
re-send) and D3 (both bulk replays audited for every delivery) held from the code itself. RecruitmentEdge: 15 events,
19 attempts, all delivered; HumIQ: 15 events (14 succeeded, 1 refused by design); HumIQ webhooks: 12 deliveries,
32 attempts, 4 replays, all delivered, RecruitmentEdge processed 12 once each; 3 employees, one per offer; all 7
stored files match their SHA-256. Evidence: `~/.cache/humiq-rms-live3/evidence/` (no key or secret in it).

### 5.1 Second rehearsal: the whole journey and every failure case

HumIQ `9aad016c` on 127.0.0.1:8120 and RecruitmentEdge `3735b6d` on :8121, fresh databases, real HTTP, real workers,
no fakes; the fixes the run found were applied to both running copies during it (now `1f58eb3e` and `dcadd96`).
**All 16 journey steps and all failure cases passed** — duplicate delivery, conflicting body, invalid signature each
way, expired document link, HumIQ unavailable, RMS unavailable, dead letter and replay on both sides, unknown
designation, joining requirements on, a joiner who fails the gate, `handover.rejected`, a re-send for an existing
joiner. Both systems showed the same hand-over status after every acknowledgement. End state: RecruitmentEdge 16 outbox
events delivered, HumIQ 12 webhook deliveries delivered, each processed once; 3 employees for 3 offers. Step-by-step
table: [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) §6–§9; evidence in
`~/.cache/humiq-rms-live2/evidence/`.

| Found | Fixed |
|---|---|
| D1 (HumIQ): a file whose link expired stayed failed even after RMS re-sent the hand-over with fresh links | `RecruitmentDocuments::queue` uses the fresh link (`1f58eb3e`) |
| D2 (RecruitmentEdge): after a re-send for an existing joiner, RMS showed "Sent to HumIQ" until its daily read | Read back 30 s after delivery (`dcadd96`) |
| D3 (HumIQ): a replay from a list could go live again without its audit entry | Endpoint loaded first in `Webhooks::replay` (`1f58eb3e`) |
| G1 (RecruitmentEdge): hand-overs needing attention visible only per candidate | Hand-overs section on the HumIQ HRMS page (`dcadd96`) |

### 5.2 First rehearsal

Both applications ran from their release branches as real servers on one machine: HumIQ on 127.0.0.1:8110 and
RecruitmentEdge on :8111, each with its own queue worker and its own throwaway SQLite database. Every request went
over real HTTP with real signatures; nothing was faked. Evidence (access logs, worker journals, every row on both
sides) is kept outside the repositories in `~/.cache/humiq-rms-live/`.

| # | Step | Result |
|---|---|---|
| 1 | RMS connection test | 200, "Connected" |
| 2 | Offer released and accepted (RMS → HumIQ) | 202 each; HumIQ waits for the hand-over (trigger: formal hand-over) |
| 3 | Formal hand-over `HO-2026-000001` | 202; HumIQ made upcoming joiner EMP00001 in pre-boarding, never active |
| 4 | Documents fetched by HumIQ through RMS's signed links | 200, SHA-256 matched, stored as pending (a first 410 came from the rehearsal's own server setup, not the product) |
| 5 | `employee.created` (HumIQ → RMS) | 202; RMS linked the application to EMP00001 |
| 6 | Reconciliation (RMS reads HumIQ's status endpoint) | 200; RMS hand-over moved to upcoming |
| 7 | HR rejects the ID proof → `document.correction_requested` | 202; RMS marked the document rejected with HumIQ's note |
| 8 | RMS down while HumIQ sends a date change | Attempt 1 failed (connection refused), attempt 2 after the backoff delivered; RMS moved its joining date |
| 9 | Second person, unknown designation | HumIQ put the hand-over on hold; `handover.on_hold` reached RMS ("waiting on HumIQ HR"); HR mapped the designation and reprocessed; EMP00002 created, `employee.created` reached RMS |
| 10 | HR marks EMP00001 joined | `employee.joined` reached RMS; RMS's joining record became joined |
| 11 | HumIQ down while RMS sends a date change | RMS retried with the same event id; HumIQ applied it once |

End state: HumIQ 7 inbound events, all succeeded, and 7 webhook deliveries, all delivered. RecruitmentEdge: 7 outbox
events, all delivered, and 7 inbound webhooks, all processed.

**Verdict: a real hand-over succeeded end to end between two running systems.** It was not a staging or production
environment. Before an organisation switches its live connection to the formal hand-over, repeat steps 1 to 10 on
staging with the production addresses (HTTPS, no private-network switches).

Found by the rehearsal:

| Finding | Action |
|---|---|
| RMS's hand-over row moved only on its daily read-back, not on `employee.created` / `employee.joined` (the screen could lag a day) | Fixed in RecruitmentEdge: the hand-over is read back from HumIQ as soon as an employee event is applied (`HumiqLifecycleHandler::readBack`, test in `HumiqHandoverTest`) |
| HumIQ's message for a document link answered with 410 said "the link may have expired"; RMS answers 410 when the file changed after the hand-over | Fixed: the message names the cause per status (`RecruitmentDocuments`) |
| HumIQ sends `employee.joining_date_changed` also for a date RMS itself sent | Kept: HumIQ confirms every date it applies (specified by `RecruitmentHandOverTest`); RMS treats an unchanged date as a no-op, so there is no loop |
| HumIQ's outbound allow-list accepts host names, not literal IP addresses | Kept: the SSRF guard checks addresses first by design; only a same-machine rehearsal needs a host name |

The cases the first rehearsal did not exercise over the wire were run in the second (5.1).

## 6. What has not been done

- **No run on staging or production addresses (level C or D).** All five rehearsals ran the two systems on one machine.
  Missing: a HumIQ staging server (`staging.humiq.one` does not resolve), a confirmed RecruitmentEdge staging server,
  credentials on both. Procedure ready: [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md).
- Both sides of contract 1.1 are on their `production` branches (HumIQ `8682cefb`, RecruitmentEdge `ab1da7e`, read on
  2026-12-19). Whether either server was deployed is not known here. HumIQ also accepts contract 1.2; RecruitmentEdge's
  side of 1.2 is not pushed.
  Each is released from its own repository, and a connection should switch to the formal hand-over only when both are
  live and a staging hand-over has succeeded.
- Live integration is **not** claimed: a real hand-over succeeded between two running systems on one machine (§5), not
  between staging or production hosts.
- Existing receivers are not subscribed to the three new acknowledgement events (D4): tick them on the connection's
  receiver once the RMS release is live.
