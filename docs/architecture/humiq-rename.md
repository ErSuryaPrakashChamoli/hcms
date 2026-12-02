# Product rename: PeopleOS → HumIQ (2026-11-30)

The product is HumIQ (trademark and domain held under that name). Every PeopleOS name went with it, in what people
see and in the code.

## What changed

| Before | After |
|---|---|
| PeopleOS (screens, e-mails, website, documents, decks) | HumIQ (wordmark: Hum + accented IQ) |
| `config/peopleos.php`, `config/peopleos_setup.php`, `config('peopleos.…')` | `config/humiq.php`, `config/humiq_setup.php`, `config('humiq.…')` |
| `PEOPLEOS_…` settings | `HUMIQ_…` |
| `php artisan peopleos:…` | `php artisan humiq:…` |
| `PeopleOsText`, `PeopleOsUi` | `HumIqText`, `HumIqUi` |
| `resources/js/peopleos.js`, `resources/svg/peopleos` (icons `peopleos-…`) | `resources/js/humiq.js`, `resources/svg/humiq` (icons `humiq-…`) |
| Columns `parallel_payroll_lines.peopleos_value`, `integration_mappings.peopleos_type` / `peopleos_id` | `humiq_value`, `humiq_type`, `humiq_id` |
| Parallel-payroll status `missing_peopleos` | `missing_humiq` |
| API fields `peopleos_id`, `peopleos_code`; webhook headers `X-PeopleOS-Signature`, `X-PeopleOS-Timestamp` | `humiq_id`, `humiq_code`; `X-HumIQ-Signature`, `X-HumIQ-Timestamp` |
| Cookie `peopleos_workspace`, browser key `peopleos.device`, session key `peopleos.last_activity` | `humiq_workspace`, `humiq.device`, `humiq.last_activity` |
| `database/data/statutory/peopleos-statutory-*.json` | `humiq-statutory-*.json` |
| `docs/presentations/peopleos/`, `PeopleOS-*` documents and decks | `docs/presentations/humiq/`, `HumIQ-*` |

The `pos-` CSS prefix, `x-pos.*` components and `--pos-*` tokens are internal abbreviations, not the name, and stay.

## How existing installations move over

- **Server `.env`**: the first `deploy.sh` run after the rename renames `PEOPLEOS_…` settings to `HUMIQ_…` and the name in
  `APP_NAME` / `MAIL_FROM_NAME` (old file kept as `.env.before-humiq`), and deletes the last release's cached config
  before anything reads it ([deploy-commands.md](../operations/deploy-commands.md)). The application reads only the new names.
- **Migration `2027_02_14_100001_rename_product_to_humiq`**: renames the columns and status; moves the in-app
  notifications to the new key and name; renames the name in permission descriptions, every public-website revision,
  compliance verification notes and requirement excerpts, and the one regulatory notice that carried it (its checksum
  is recomputed from the pack, so the pack sync still finds it instead of adding a second notice).
- **Browsers**: the remembered-organisation cookie and the web check-in device id have new names. Each browser shows the
  plain sign-in page until its next sign-in, and its next web check-in registers it as a new device (approved
  automatically for someone with no approved device, otherwise waiting for approval like any new device).
- **Machine**: the local branches are `feature/humiq-enterprise-configuration-imports` and `feature/oct_20_humiq_phase_1`;
  working folders outside the repository are `~/.cache/humiq-…`, `~/Documents/hrms/humiq-…` and
  `~/Documents/humiq-internal-training`.

## History on existing databases

- The migration does not touch audit events or the log of messages already sent: on a server it cannot tell test
  records from genuine business history. Audit events are hash-chained, so renaming text inside them means re-sealing
  the chain from the first changed event (owner decision, 2026-11-30: only where every affected record is test data).
- Local development database (2026-11-30): its 13 audit events and 6 sent messages were all Demo Group or system test
  data, so they were renamed and the platform chain and the Demo Group chain re-sealed; both verify. Backup of the
  tables before the change: `~/.cache/humiq-db-backups/before-history-rename-2026-11-30.sql`.
- Anything an organisation wrote itself (announcements, letters, templates) keeps its own words.
- Screenshots inside the decks, handbook and course still show the old wordmark until they are captured again.
