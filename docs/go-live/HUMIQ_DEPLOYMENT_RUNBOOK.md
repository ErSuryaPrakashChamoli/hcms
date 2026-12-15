# HumIQ — deployment runbook (HCM programme release)

Status: 2026-12-15 (acceptance closure). For the operator who releases branch `feature/dec_14_feature` to production.
**Nothing here has been run on production.** The whole sequence was rehearsed on a private MariaDB 10.11.20 staging copy
(section 7). Each step below needs the owner's authorisation; the commands are exact.

The standing procedure is in `docs/operations/`: [deploy-commands.md](../operations/deploy-commands.md) (what
`deploy.sh` does, first install), [production-configuration.md](../operations/production-configuration.md) (every
setting), [queue-and-scheduler.md](../operations/queue-and-scheduler.md) (workers, cron, every scheduled command),
[backup-and-disaster-recovery.md](../operations/backup-and-disaster-recovery.md) (backups and restore). This runbook
adds what this release changes.

## 1. Environment requirements

Every requirement has a check the operator runs on the server. `php artisan humiq:release:check --stage=before` runs
the checks marked *release check* in one go (exit code 1 on any failure); `--stage=after` repeats them once
`deploy.sh` is done.

| Component | Requirement | Executable check |
|---|---|---|
| PHP | 8.3 or later (tested on 8.5), extensions `pdo_mysql`, `zlib`, `pcntl`, `mbstring`, `intl`, `openssl` | release check: "PHP 8.3 or later", "PHP extensions the release needs" |
| Database | MySQL 8.0+ or MariaDB 10.11+ (InnoDB, REPEATABLE READ), a dedicated schema and user (not root, password of 12+ characters). Production runs MariaDB; the release was rehearsed on MariaDB 10.11.20 (section 7) | release check: server version, isolation level, engine; `humiq:config:validate --as-production`: `DB_USERNAME`, `DB_PASSWORD` |
| Client tools on the app server | `mysqldump` or `mariadb-dump` (`HUMIQ_BACKUP_MYSQLDUMP`), gzip through PHP `zlib` | release check: "Dump tool runs", "Backup folder is writable" |
| Node | 20+ for `npm run build` (`deploy.sh` builds the assets on the server) | release check: "Node 20 or later" |
| Cache / session / queue | Shared stores (Redis recommended, database works), real queue, `retry_after` over 3,600 s | `humiq:config:validate --as-production`: `CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION`, `QUEUE_RETRY_AFTER` |
| Processes | One or more supervised `queue:work` workers; `schedule:run` every minute (cron) | release check `--stage=after`: worker and scheduler heartbeats; `humiq:readiness` |
| Storage | Private documents disk; **a separate disk for audit anchors**: `HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors` with `HUMIQ_AUDIT_ANCHOR_ROOT` on another volume or host, or its S3 settings (object lock) | release check: "Audit anchors on a disk of their own" (fails for the application's own disks and for a folder inside `storage/`) |
| Secrets | `APP_KEY`; `HUMIQ_AUDIT_CHAIN_KEY` (64 random characters) | `humiq:config:validate`: `APP_KEY`; release check: "Audit chain key of its own" |
| Mail | A working SMTP server and a monitored sender | `humiq:config:validate`: `MAIL_MAILER`, `MAIL_FROM_ADDRESS`; release check `--mail-to=<operations mailbox>` sends a test e-mail and reports the server's answer |
| Outbound | HTTPS to RecruitmentEdge (document links, webhook receiver) when an organisation connects it | The connection's **Test** button (Integrations → the connection); release check: "Webhook deliveries given up in the last day" |

## 2. What this release contains

### 2.1 Migrations (21, all additive)

Nullable columns, new tables and indexes only; no data is rewritten, nothing is dropped.

| Migration | Change |
|---|---|
| `2027_02_21_100001_record_formal_hand_overs_and_document_origin` | Hand-over reference and acknowledgement columns; document origin, SHA-256 and source status |
| `2027_02_21_100002_end_leaver_sign_in_after_the_last_day` | Exit case: when sign-in was ended |
| `2027_02_21_100003_record_which_half_of_a_half_day_holiday_is_off` | Holiday: which half is off |
| `2027_02_21_100004_key_the_audit_chain` | Audit event: hash scheme (`hmac1:<key id>`) |
| `2027_02_22_100001_create_exit_notice_decisions` | Notice buy-out / waiver decisions |
| `2027_02_22_100002_create_asset_liabilities` | Asset loss / damage liabilities and recovery |
| `2027_02_23_100001_escalate_grievances_and_record_their_history` | Grievance escalation level and transition history |
| `2027_02_23_100002_add_escalation_levels_to_sla_policies` | SLA escalation levels |
| `2027_02_24_100001_add_access_and_retention_rules_to_document_types` | Allowed roles, retention per document type |
| `2027_02_24_100002_add_legal_hold_and_file_removal_to_employee_documents` | Legal hold, archived / removed file markers |
| `2027_02_25_100001_create_platform_errors_table` | Error tracking |
| `2027_02_26_100001_create_employment_change_requests` | Promotion / manager change requests |
| `2027_02_27_100001_create_internal_openings_table`, `…100002_create_internal_applications_table` | Internal job postings and applications |
| `2027_02_28_100001_create_contract_extensions` | Fixed-term contract extensions |
| `2027_02_28_100002_add_it_access_to_onboarding_items` | IT access onboarding items |
| `2027_02_28_100003_create_alumni_feedback` | Alumni feedback |
| `2027_03_02_100001_create_payroll_payment_lines_table` | Per-employee salary payment lines |
| `2027_03_03_100001_add_head_to_departments` | Department head (an employee) |
| `2027_03_05_100001_add_organisation_to_audit_events` | Audit event: the organisation at the time (company, department, location), two indexes. Existing events are not rewritten (D48 revised) |
| `2027_03_10_100001_create_letter_signing_tables` | E-signature requests and signers for issued letters |

Rollback of this release's schema: `php artisan migrate:rollback --step=21` (drops only these columns and tables;
the data recorded in them since the release is lost — export it first if the release ran for a while).

### 2.2 Permissions and roles

New permission keys: `payroll.payments`, `employee.team_changes`, `employee.contract_extend`, `asset.liability`,
`document.legal_hold`, `career.openings`, `career.openings_hire`, `skills.export`, `alumni.feedback`,
`attendance.team_register`, `attendance.team_export`, plus the role-template top-ups (Asset Admin gets
`onboarding.act`, D29) and two new system roles, Finance and Department Head (D50). Workflows can name the new
approver "Head of the subject employee's department"; set the head on each department (Organisation → Departments →
Head) before a workflow uses it, or the step falls to the workflow's fallback. `deploy.sh` runs `php artisan db:seed --force`, whose `ProductionSeeder` syncs the catalogue
and tops up every organisation's system roles (additive). Custom roles get nothing automatically.

### 2.3 Behaviour that changes on release (on by default)

Tell each organisation's HR administrators before the release.

| Change | Setting (default) | Effect on day one |
|---|---|---|
| Leavers lose sign-in after the last working day (D17) | `exit.end_access_after_last_day` (on) | At the first 04:00 run, everyone with an open exit and a past last working day loses sign-in. List them first: open exits with `last_working_day < today` |
| Half-day holidays count as half days (D20) | `attendance.half_day_holidays` (on) | Attendance processed from release pays the holiday half and expects work in the other half. Days already processed are not re-run |
| Promotions and manager changes need someone else's approval when no workflow decides them | `employee.changes.without_workflow` (`approval`) | HR's "Transfer / promote" with type Promotion raises a request. One-person HR teams set "Applied at once when HR…" in Setup |
| API key scopes limited to the issuer's rights (D14) | — | New keys only; existing keys keep their scopes (review them) |
| SMS / WhatsApp / push recorded "Not sent (no provider)" (D15) | — | Nothing was ever sent; now the record says so |
| Report exports check the export right, including scheduled runs (D16) | — | A schedule whose owner cannot export fails with the reason |
| New audit events are keyed (D22) | `HUMIQ_AUDIT_KEYED_CHAIN` (on) | Uses `HUMIQ_AUDIT_CHAIN_KEY`, or a key derived from `APP_KEY` when unset |
| Salary payment lines (D41) | — | Runs closed from release get one payment line per employee; older runs get theirs when first opened (already-paid runs as paid). `payroll.payments` holders record outcomes |
| Legacy `POST/GET /api/v1/pre-employees` deprecated (D26) | `humiq.api.deprecations` | Answers carry `Deprecation` / `Sunset: 2027-12-31` headers; still works |

Everything else new is **off** until an organisation turns it on (joining requirements, automatic joining approval,
retention runs, letters on promotion / revision, alumni feedback, payment separation of duties, notice decision
approval, contract extension approval).

### 2.4 New environment variables (all optional)

| Variable | Default | Set in production? |
|---|---|---|
| `HUMIQ_AUDIT_CHAIN_KEY` | empty (derived from `APP_KEY`) | **Yes**: a random 64-character secret in the secret store. Keep the derived key verifiable: nothing to do, keys derived from `APP_KEY` / `APP_PREVIOUS_KEYS` are always accepted |
| `HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS` | empty | Only after rotating `HUMIQ_AUDIT_CHAIN_KEY` (comma-separated old keys) |
| `HUMIQ_AUDIT_ANCHOR_DISK` / `HUMIQ_AUDIT_ANCHOR_PATH` / `HUMIQ_AUDIT_ANCHOR_URL` | `local` / `audit-anchors` | **Yes**: a disk the database user and the web server cannot rewrite (separate bucket with object lock, or another host) |
| `HUMIQ_BACKUP_PATH`, `HUMIQ_BACKUP_KEEP_DAYS`, `HUMIQ_BACKUP_SCHEDULED` | `storage/app/backups`, 35, false | Turn the nightly dump on only if the host has no provider snapshots; copy dumps off the host |
| `HUMIQ_ERROR_*` | see `docs/hcm-programme/14-deployment-and-operations.md` | Optional alert webhook |
| `HUMIQ_API_DEPRECATION_POLICY_URL` | empty | Optional public link to the API policy |

## 3. Release steps

Precondition: the owner approved the release, the branch is merged into `main` and pushed (this programme did not
push or merge).

1. **Announce** the behaviour changes in 2.3 to organisation administrators.
2. **List leavers** who will lose sign-in (read-only):
   `php artisan tinker --execute="use App\Domain\Exit\Models\ExitCase; echo ExitCase::query()->withoutGlobalScopes()->whereIn('status', ExitCase::OPEN)->whereNull('access_ended_at')->whereDate('last_working_day','<',today())->count();"`
   (or the Exits screen filtered by last working day).
3. **Backup** (mandatory, before maintenance mode):
   `php artisan humiq:backup` then `php artisan humiq:backup --verify=<file printed>`; copy the dump off the host.
   Provider snapshots are an alternative; record which was used.
4. **Set the new secrets** in `.env`: `HUMIQ_AUDIT_CHAIN_KEY`, `HUMIQ_AUDIT_ANCHOR_DISK` (+ its disk in
   `config/filesystems.php` / env).
5. **Deploy**: `./deploy.sh --yes` (maintenance mode, code, `composer install`, assets, `migrate --force --isolated`,
   `db:seed --force`, caches, `queue:restart`, `up`).
6. **Verify** (section 4). If a check fails, see section 5.

RecruitmentEdge is released separately from its own repository (see
[HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md)); HumIQ works without it.

## 4. Checks after release

| Check | Command / place | Expected |
|---|---|---|
| Configuration | `php artisan humiq:config:validate --as-production` | No error |
| Readiness | `php artisan humiq:readiness`, `GET /health/ready` | Database, cache, queue worker, scheduler green |
| Migrations | `php artisan migrate:status \| grep -c Pending` | 0 |
| Audit chain | `php artisan humiq:audit:verify` then `php artisan humiq:audit:anchor` | Every chain valid; anchors written to the anchor disk |
| Scheduler | Platform → Operations | `scheduler` and `queue_worker` heartbeats recent |
| Errors | Platform → Errors | No new error after a click-through of Home, Employees, Payroll, Leave, Attendance |
| Dependencies | `composer audit --locked`, `npm audit --omit=dev` | No advisories |
| Payroll | Open the latest closed run → Payments tab | One line per employee with net pay |

## 5. Rollback

| Situation | Action |
|---|---|
| Deploy failed mid-way | `deploy.sh` leaves the site in maintenance mode: fix the cause and run it again |
| Code defect, data fine | Check out the previous release tag / commit, `./deploy.sh --yes` on it. The new columns and tables are ignored by older code; leave them |
| Schema must go | `php artisan down`, export the new tables if they hold data (`payroll_payment_lines`, `employment_change_requests`, `asset_liabilities`, `internal_applications`, `contract_extensions`, `alumni_feedback`), `php artisan migrate:rollback --step=21`, previous code, `up` |
| Data damaged | Restore the backup from step 3 (`backup-and-disaster-recovery.md` §5). Every change since the backup is lost |
| Audit verification fails after release | Do not delete anything. Check `HUMIQ_AUDIT_CHAIN_KEY` / `APP_KEY` match the values events were signed with (`HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS` for rotated keys); a key change, not tampering, is the usual cause |

## 6. Not done here, needs production access

- Running the migrations on production MariaDB, and a restore rehearsal on the production host.
- The production checks in section 4.
- Second-administrator verification of the India statutory packs (owner + compliance reviewer).
- Connecting a live payment provider, SMS / WhatsApp / push providers (paid services, owner decision).
