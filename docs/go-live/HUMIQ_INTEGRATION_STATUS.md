# HumIQ — integration status (RecruitmentEdge RMS)

Status: 2026-12-14. Contract: [docs/api/rms-handover-contract.md](../api/rms-handover-contract.md), version 1.1;
generated partner kit: [docs/api/rms-connection-kit.md](../api/rms-connection-kit.md).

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

Built in the RecruitmentEdge repository on its own branch `feature/dec_14_feature` (commit `92c55d0`; not pushed,
not released). Record: RecruitmentEdge `docs/integrations/humiq-contract-1.1.md`.

| Item | RecruitmentEdge | Tests |
|---|---|---|
| Hand-over step | Joining record → **Hand over to HumIQ**: one confirmation listing what still blocks it; approver needs `joining.confirm` and `offers.release` and must see the candidate; reference `HO-YYYY-NNNNNN`; who approved is audited in RMS, never sent | `HumiqHandoverTest` |
| Checks before sending | Offer accepted, joining confirmed (setting, on), documents submitted or verified (setting), joining date set and not past, not already joined or closed, previous send not in flight or failed | `HumiqHandoverTest` |
| Event identity and retries | `candidate.handed_over` through the existing outbox in the approval's transaction; `event_id` fixed when written; byte-identical retries with the same `Idempotency-Key`; retried on no answer, 429 (after `Retry-After`) and 5xx; 409 `integration_inactive` = pause; other 4xx fail at once and block a new hand-over until handled | `HumiqHandoverTest` (order after the offer events, 429 and 5xx retries, other 4xx) |
| Documents | Stable opaque id (`DOC-` + 24 hex), SHA-256 of the exact bytes, signed link valid at most 24 h, MIME and size; only offer letter, résumé and joining documents (never salary slips or bank documents); production links HTTPS only | `HumiqHandoverTest`, `HumiqContractFixturesTest` |
| Acknowledgements | `handover.on_hold` (who acts: RMS or HumIQ HR), `handover.rejected`, `document.correction_requested` (the document becomes Rejected and is left out of the next send); only the latest send's acknowledgement changes the hand-over; repeats change nothing; unknown events still accepted and ignored | `HumiqHandoverTest` (signed posts of the committed fixtures) |
| Reconciliation | Reads HumIQ's status endpoint through the guarded client (HTTPS, pinned address, no redirects, size cap) once a day per open hand-over and at once after an acknowledgement it could not apply; trusts only a 200 naming the same application; never changes RMS's own joining record | `HumiqHandoverTest` |
| Boundary | No HumIQ database connection, credentials or models; HTTPS and the API key only | Reviewed (section 1) |

RecruitmentEdge test runs (SQLite, its own suite): `tests/Feature/Api` and `tests/Unit/Api` **227 passed**; tenancy,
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

## 5. What has not been done

- No live run between two deployed systems (staging or production). Before an organisation switches its connection to
  the formal hand-over, rehearse on staging: connect, send one hand-over, confirm `employee.created` arrives at RMS,
  reject one document and confirm RMS receives the correction request, reconcile through the status endpoint.
- Existing receivers are not subscribed to the three new acknowledgement events (D4): tick them on the connection's
  receiver once the RMS release is live.
