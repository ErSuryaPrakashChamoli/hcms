# 14. Deployment and operations requirements

Nothing in this programme has been deployed. These are the steps when the owner approves a release.

## Release contents

| Item | Action at release |
|---|---|
| Migrations `2027_02_21_100001_record_formal_hand_overs_and_document_origin`, `2027_02_21_100002_end_leaver_sign_in_after_the_last_day` | Additive only: three nullable columns on `recruitment_hand_overs`, three nullable columns and one index on `employee_documents`, one nullable column on `exit_cases`. Run with the release (`php artisan migrate --force`) **after owner approval**; no data is changed. Rollback drops only these columns. |
| Permissions | None added (`humiq:sync-permissions` not needed for this release) |
| Settings | Four joining settings, off / empty by default (behaviour unchanged until switched on); `exit.end_access_after_last_day` **on** by default: on the first 04:00 run after release, leavers whose last working day has passed and whose exit is still open lose sign-in (list them before release: open exits with a past last working day) |
| Behaviour changes on release | SMS / WhatsApp / push deliveries recorded as "Not sent (no provider)"; API keys can no longer be given scopes beyond the issuer's rights; report exports refused for users without the export right (also scheduled runs) |
| Webhook events | `handover.on_hold`, `handover.rejected`, `document.correction_requested` added to the catalogue; existing receivers unchanged |
| Partner documents | `docs/api/rms-connection-kit.md` and `docs/api/openapi.json` regenerated (drift tests pass) |
| Caches | `deploy.sh` rebuilds config, route, view and Filament caches; no new Filament page |

## Runtime requirements (unchanged, but now essential for RMS)

- A queue worker (`queue:work`) for `ProcessInboundEvent` and `TransferRecruitmentDocuments`. Without it events wait as
  received; the scheduler's `humiq:integrations:process` (every minute) picks up retries and expired leases.
- The scheduler (`schedule:run` every minute) for `humiq:webhooks:deliver` (acknowledgements and employee webhooks) and
  `humiq:retention:purge` (event payloads).
- Outbound HTTPS from the app server to RMS's document links and receiver.

## Monitoring

| What | Where |
|---|---|
| Events failed, dead-lettered or needing review | Integrations → Integration hub → the connection (counts, answer / reprocess / close) |
| Deliveries failed or dead-lettered | Same page (retry), Webhook deliveries |
| Documents failed to transfer | The hand-over row on the connection page (retry while the link is valid) |
| Joiners not ready | Upcoming joiners → Ready to join |

Errors, failed jobs and the worker / scheduler heartbeats are now on the platform pages (next section). No external
error tracker or paid service is used.

## Error tracking, failed jobs and heartbeats (operability)

| What | Where |
|---|---|
| Errors (web, queue, console), one row per fingerprint: count, first / last seen, environment, last tenant, route / job / command, redacted sample; Mark resolved (reason, audited) | Platform → Errors (`/admin/platform-errors`) |
| Failed queue jobs: queue, job, tenant, when, exception first line; detail with the payload redacted; Retry / Forget one or many (reason, audited `FAILED_JOBS_RETRIED` / `FAILED_JOBS_FORGOTTEN`) | Platform → Failed jobs (`/admin/platform-failed-jobs`) |
| Queue worker and scheduler heartbeats (`queue_worker`, `scheduler`), open errors | Platform → Operations; `/health/ready` (`queue_worker` added, a warning, never critical) |

- **Recording** (`ErrorTracker`, registered in `bootstrap/app.php`): every reported exception; validation, authorisation
  and 404s are not reported by Laravel and so not recorded. Fingerprint = class + location (first application frame
  when thrown in `vendor/`) + normalised message. Messages are normalised and redacted (e-mails, URL paths and queries,
  secrets and the value after a secret's name, PAN / Aadhaar / long digit runs, UUIDs, hex, quoted values except
  identifiers, all numbers); query exceptions keep the SQL with placeholders, never bindings. No request body, header,
  cookie, query string, IP or user id is stored. A name written unquoted in a message is not detectable and stays.
- **Never in the way:** it never throws; a failed write pauses it for a minute; a lost database connection is not
  written; one write per fingerprint per process per `HUMIQ_ERROR_WRITE_THROTTLE_SECONDS`, repeats counted in memory (at
  most 50 fingerprints) and written after the response or between a worker's jobs; nothing is written inside an open
  transaction.
- **Alerts** (`humiq:errors:alert`, every minute): a new fingerprint, a spike (`HUMIQ_ERROR_SPIKE_THRESHOLD` within
  `HUMIQ_ERROR_SPIKE_WINDOW_MINUTES`, at most once per `HUMIQ_ERROR_ALERT_COOLDOWN_MINUTES`) or a resolved error seen
  again. In-app and e-mail to every active platform operator, and the webhook when set (generic JSON through `SafeHttp`).
  A failed channel is logged, never retried; the error stays on the screen. Alerts need the scheduler.
- **Retention:** `humiq:operations:prune` (daily 03:45) also deletes errors not seen for `HUMIQ_ERROR_RETENTION_DAYS`.
- **Release:** migration `2027_02_25_100001_create_platform_errors_table` (additive, one new table; rollback drops it).
  Run it before the code serves requests: until then the reporter pauses itself on every request that reports an
  error (no failure, nothing recorded). Two new platform pages: `deploy.sh` rebuilds the Filament caches.

| Setting | Default | Meaning |
|---|---|---|
| `HUMIQ_ERROR_TRACKING` | on (off under the test runner) | record reported exceptions |
| `HUMIQ_ERROR_RETENTION_DAYS` | 90 | errors not seen for this long are pruned |
| `HUMIQ_ERROR_WRITE_THROTTLE_SECONDS` | 10 | one write per fingerprint per process in this window |
| `HUMIQ_ERROR_SPIKE_THRESHOLD` / `HUMIQ_ERROR_SPIKE_WINDOW_MINUTES` | 50 / 10 | a spike: this many occurrences within the window |
| `HUMIQ_ERROR_ALERT_COOLDOWN_MINUTES` | 60 | at most one spike alert per error in this time |
| `HUMIQ_ERROR_ALERT_MAIL` | on | e-mail alerts to platform operators (mail failure never stops the run) |
| `HUMIQ_ERROR_ALERT_WEBHOOK_URL` | empty (off) | generic JSON POST of each alert batch; the outbound guard applies |

## Switching an organisation to the formal hand-over

1. Confirm RMS sends `candidate.handed_over` (contract 1.1).
2. On the connection, set Joiners → "When the recruitment system hands the candidate over".
3. On the receiver, tick `handover.on_hold`, `handover.rejected`, `document.correction_requested` once RMS handles them.
4. Optionally switch on the joining requirements (Setup → Workforce → Before joining).

## Restrictions honoured

No production access was used. Migrations ran only on test databases (SQLite in memory, a private MySQL 8.4 server).
Nothing was pushed, merged or deployed by the programme (the owner committed and pushed `07665cef` to the feature
branch). The release procedure for the whole programme is [docs/go-live/HUMIQ_DEPLOYMENT_RUNBOOK.md](../go-live/HUMIQ_DEPLOYMENT_RUNBOOK.md).
