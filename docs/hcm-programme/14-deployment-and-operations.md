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

There is no external error tracker or alerting yet (roadmap M6): check these pages daily until then.

## Switching an organisation to the formal hand-over

1. Confirm RMS sends `candidate.handed_over` (contract 1.1).
2. On the connection, set Joiners → "When the recruitment system hands the candidate over".
3. On the receiver, tick `handover.on_hold`, `handover.rejected`, `document.correction_requested` once RMS handles them.
4. Optionally switch on the joining requirements (Setup → Workforce → Before joining).

## Restrictions honoured

No production access was used. No migration was run outside the in-memory test database. Nothing was committed, pushed,
merged or deployed.
