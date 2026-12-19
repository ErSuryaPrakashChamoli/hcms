# HumIQ — deployment runbook (HCM programme release)

Status: 2026-12-17 (launch closure; sections 9–10 added). For the operator who releases branch `feature/dec_14_feature` to production.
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
| Processes | One or more supervised `queue:work` workers, with the documented flags (`--tries=3 --timeout=3700 --memory=512 --max-time=3600`: at the default 128 MB a worker stops after every job, seen in the staging rehearsal); `schedule:run` every minute (cron) | release check `--stage=after`: worker and scheduler heartbeats; `humiq:readiness` |
| Storage | Private documents disk; **a separate disk for audit anchors**: `HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors` with `HUMIQ_AUDIT_ANCHOR_ROOT` on another volume or host, or its S3 settings (object lock) | release check: "Audit anchors on a disk of their own" (fails for the application's own disks and for a folder inside `storage/`) |
| Secrets | `APP_KEY`; `HUMIQ_AUDIT_CHAIN_KEY` (64 random characters) | `humiq:config:validate`: `APP_KEY`; release check: "Audit chain key of its own" |
| Mail | A working SMTP server and a monitored sender | `humiq:config:validate`: `MAIL_MAILER`, `MAIL_FROM_ADDRESS`; release check `--mail-to=<operations mailbox>` sends a test e-mail and reports the server's answer |
| Outbound | HTTPS to RecruitmentEdge (document links, webhook receiver) when an organisation connects it | The connection's **Test** button (Integrations → the connection); release check: "Webhook deliveries given up in the last day" |

## 2. What this release contains

### 2.1 Migrations (22)

Nullable columns, new tables and indexes, and one column widened (learning certificate number, 32 → 100
characters); no data is rewritten, nothing is dropped.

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
| `2027_03_12_100001_widen_learning_certificate_numbers` | Learning certificate number 32 → 100 characters (an external credential or a course code made longer numbers, which MariaDB refused). Rolling back refuses while any number is longer than 32 |

Rollback of this release's schema: `php artisan migrate:rollback --step=22` (drops only these columns and tables;
the data recorded in them since the release is lost — export it first if the release ran for a while). Once the
release has written audit events (`deploy.sh`'s permission sync already does), the two audit migrations refuse to roll
back (`Not rolled back: … audit events …`): their columns are the only record of how those events were hashed, and
dropping them left the chain unverifiable in the staging rehearsal. Keep the schema (older code ignores it) or restore
the pre-release backup (section 5).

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
| Pre-boarding invitations give the organisation's default role (D69) | — | New invitations from Upcoming joiners only. A joiner invited before the release has no role and sees 403 on My profile: invite them again, or give them the Employee role (Users). Pre-boarding still limits them until joining |
| Audit history shows times on the reader's clock, with the zone (D70) | the user's time zone, else the organisation's | Audit trail, audit history tabs and Change intelligence read in IST (or the user's zone) instead of UTC; nothing stored changes |

Everything else new is **off** until an organisation turns it on (joining requirements, automatic joining approval,
retention runs, letters on promotion / revision, alumni feedback, payment separation of duties, notice decision
approval, contract extension approval).

### 2.4 New environment variables

| Variable | Default | Set in production? |
|---|---|---|
| `HUMIQ_AUDIT_CHAIN_KEY` | empty (derived from `APP_KEY`) | **Yes**: a random 64-character secret in the secret store (`openssl rand -base64 48`). Events signed with the derived key stay verifiable: keys derived from `APP_KEY` / `APP_PREVIOUS_KEYS` are always accepted |
| `HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS` | empty | Only after rotating `HUMIQ_AUDIT_CHAIN_KEY` (comma-separated old keys) |
| `HUMIQ_AUDIT_ANCHOR_DISK` | `local` | **Yes**: `audit_anchors` (a disk defined for this, below) |
| `HUMIQ_AUDIT_ANCHOR_DRIVER` / `HUMIQ_AUDIT_ANCHOR_ROOT` | `local` / `storage/app/audit-anchors` | **Yes**: either `local` with a root on another volume or a mounted remote folder the web server user cannot rewrite, or `s3` with the keys below |
| `HUMIQ_AUDIT_ANCHOR_S3_KEY`, `_SECRET`, `_REGION`, `_BUCKET`, `_ENDPOINT`, `_PATH_STYLE` | empty | With `HUMIQ_AUDIT_ANCHOR_DRIVER=s3`: a bucket of its own with object lock (compliance mode), keys that can write but not delete |
| `HUMIQ_AUDIT_ANCHOR_PATH` | `audit-anchors` | Optional folder on that disk |
| `HUMIQ_BACKUP_PATH`, `HUMIQ_BACKUP_KEEP_DAYS`, `HUMIQ_BACKUP_SCHEDULED` | `storage/app/backups`, 35, false | Turn the nightly dump on only if the host has no provider snapshots; copy dumps off the host |
| `HUMIQ_ERROR_*` | see `docs/hcm-programme/14-deployment-and-operations.md` | Optional alert webhook |
| `HUMIQ_API_DEPRECATION_POLICY_URL` | empty | Optional public link to the API policy |

### 2.5 Letters e-signature

| Variable | Default | Set in production? |
|---|---|---|
| `HUMIQ_ESIGN_DRIVER` | `humiq` (HumIQ e-sign: the signer types their full name and agrees to the consent text; an evidence certificate is added to the signed copy) | Leave as is. `none` hides e-signing; `rest` sends new requests to an external provider |
| `HUMIQ_ESIGN_REST_BASE_URL`, `HUMIQ_ESIGN_REST_API_TOKEN`, `HUMIQ_ESIGN_REST_WEBHOOK_SECRET` | empty | Only with a contracted provider (HTTPS base URL), after testing the provider's sandbox: the generic adapter has not been run against a live provider. The provider calls back to `POST /webhooks/esign/rest`, signed with the webhook secret |

The scheduler runs `humiq:letters:esign-expire` hourly; nothing else to set up.

### 2.6 Statutory rule versions (D64–D66, launch closure)

`deploy.sh` loads them with the production baseline (`humiq:compliance:sync`); nothing to set.

| Version | Effect |
|---|---|
| EPF v4 (from 17 Sep 2026, corrects v3) | A September 2026 run (or a re-run, or arrears into it) splits PF: 1–16 Sep at the ₹15,000 ceiling, 17–30 Sep at ₹25,000, on day-proportionate wages. Runs already finalised are not changed. Other months as before |
| TDS v5 (from 1 Apr 2026, corrects v4) | Tax year 2026-27 shows the Income-tax Act, 2025 sections (s.123 for the old 80C …) on Declare investments, declarations, Form No. 124, payslips and the website calculator; declared home-loan interest now counts (up to ₹2,00,000) |
| PT Assam v2 (from 2 Apr 2025) | The 2025 slabs; above-60 exemption within ₹5 lakh a year |
| LWF Punjab v2 (from 15 Dec 2014) and LWF Tamil Nadu v2 (from 2 Dec 2022), launch closure | Correct only the start dates of v1 (placeholders) from the official gazettes; amounts unchanged, so no deduction changes |
| BONUS v2, evidence revision `launch-closure-2026-12-17` | The ₹21,000 ceiling now rests on the gazette S.O. 4711(E); no figure changes |

After the release a platform administrator resolves the seven open regulatory notices (Compliance → Regulatory
notices → Resolve, with EPF v4 or TDS v5), then a second administrator verifies the versions in use:
[india-statutory-verification-worksheet-2026-12.md](../compliance/india-statutory-verification-worksheet-2026-12.md).

## 3. Release steps

Precondition: the owner approved the release, the branch is merged into `main` and pushed (this programme did not
push or merge). Rehearse steps 3 to 6 on a staging copy first (section 7): never let production be the first run of
these migrations.

1. **Announce** the behaviour changes in 2.3 to organisation administrators.
2. **Pre-flight** on the server, with the new code checked out but not deployed:
   `php artisan humiq:release:check --stage=before --mail-to=<operations mailbox>`.
   Every line must read pass (or info). It counts the leavers who lose sign-in at the next 04:00 run ("Leavers who lose
   sign-in at the next 04:00 run"); the people are on the Exits screen filtered by last working day.
3. **Backup** (mandatory, before maintenance mode):
   `php artisan humiq:backup` then `php artisan humiq:backup --verify=<file printed>`; copy the dump off the host.
   Provider snapshots are an alternative: then run the pre-flight with `--snapshot=<snapshot id>`, and record which
   was used. Re-run step 2: "Backup taken for this release (12 h, verified)" must now pass.
4. **Set the new secrets** in `.env` (2.4): `HUMIQ_AUDIT_CHAIN_KEY`, `HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors` and its
   root or S3 keys. Re-run step 2: "Audit chain key of its own" and "Audit anchors on a disk of their own" must pass.
5. **Deploy**: `./deploy.sh --yes` (maintenance mode, code, `composer install`, assets, `migrate --force --isolated`,
   `db:seed --force`, caches, `queue:restart`, reload of PHP-FPM / Apache, `up`, then a live check that the website
   serves this release). The PHP reload needs root or passwordless `sudo systemctl reload`; without it the script says
   so, and the operator reloads PHP by hand (its opcode cache otherwise keeps serving the previous release).
6. **Verify**: `php artisan humiq:release:check --stage=after`, then section 4. If a check fails, see section 5.

RecruitmentEdge is released separately from its own repository (see
[HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md)); HumIQ works without it, and this release does not wait for
it. Switching an organisation to the formal hand-over is a separate step (section 8).

## 4. Checks after release

`humiq:release:check --stage=after` covers the rows from Migrations to Webhooks in one run (exit code 1 on any failure); the rest are by hand.

| Check | Command / place | Expected |
|---|---|---|
| Website serves this release | `deploy.sh`'s last step "Live check", or the `X-HumIQ-Release` header of `GET /up` | "OK: … serves release …"; the header equals the fingerprint `deploy.sh` printed |
| Migrations | release check "Every migration ran" (or `php artisan migrate:status \| grep -c Pending`) | 0 pending |
| Workers and scheduler | release check "Queue worker heartbeat", "Scheduler heartbeat" | Both within the last few minutes |
| Audit chain | `php artisan humiq:audit:verify`, then `php artisan humiq:audit:anchor`; release check "Audit anchors written in the last day" | Every chain valid; a new anchor line on the anchor disk |
| Mail | release check `--mail-to=<mailbox>`: "Test e-mail delivered to the mail server" | Pass; the message arrives in the mailbox |
| Notifications | release check "Notification deliveries failed in the last day", "… queued for over an hour" | None failed in the last day, none waiting over an hour |
| Webhooks | release check "Webhook deliveries given up in the last day" | None |
| Configuration | `php artisan humiq:config:validate --as-production` | No error |
| Readiness | `php artisan humiq:readiness`, `GET /health/ready` | Database, cache, queue worker, scheduler green |
| Errors | Platform → Errors | No new error after a click-through of Home, Employees, Payroll, Leave, Attendance, Letters |
| Dependencies | `composer audit --locked`, `npm audit --omit=dev` | No advisories |
| Payroll | Open the latest closed run → Payments tab | One line per employee with net pay |

## 5. Rollback

| Situation | Action |
|---|---|
| Deploy failed mid-way | `deploy.sh` leaves the site in maintenance mode: fix the cause and run it again |
| Code defect, data fine | Prefer fixing forward. Otherwise check out the previous release tag / commit, `./deploy.sh --yes` on it. The new columns and tables are ignored by older code; leave them. The older code cannot read keyed audit hashes: its `humiq:audit:verify` reports the chain broken at the first event this release wrote, and back on this release the check reports "unkeyed event after keyed events" where the older code started writing. Record the rollback window in the release record: that boundary is the rollback, not tampering |
| Schema must go | Only before this release has written audit events, so not once `deploy.sh` has finished: the two audit migrations then refuse to roll back and the rollback stops there (the newer migrations above them are already rolled back; `migrate --force` puts them back). Before that point: `php artisan down`, export the new tables if they hold data (`payroll_payment_lines`, `employment_change_requests`, `asset_liabilities`, `internal_applications`, `contract_extensions`, `alumni_feedback`, `letter_signing_requests`, `letter_signers`), `php artisan migrate:rollback --step=22`, previous code, `up`. After it: keep the schema (row above) or restore the backup (row below) |
| Data damaged | Restore the backup from step 3 (`backup-and-disaster-recovery.md` §5). Every change since the backup is lost |
| Audit verification fails after release | Do not delete anything. Check `HUMIQ_AUDIT_CHAIN_KEY` / `APP_KEY` match the values events were signed with (`HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS` for rotated keys); a key change, not tampering, is the usual cause |

## 6. Not done here, needs production access

- The release on production MariaDB, and a restore rehearsal on the production host. `origin/production` is
  `8682cefb` (pushed by the owner, read on 2026-12-19), which holds 23 migrations: the 22nd widens the certificate number, the 23rd
  adds two optional columns to recruitment hand-overs. Which version the server runs is not known here. If it was deployed
  from `d07b4d45`, two migrations are pending; `humiq:release:check --stage=before` lists them.
- The production checks in section 4.
- Resolving the seven regulatory notices and the second-administrator verification of the India statutory packs (owner +
  compliance reviewer), following the worksheet (2.6).
- Connecting a live payment provider, SMS / WhatsApp / push providers, an external e-sign provider (paid services, owner
  decision).

## 7. Staging rehearsal (done, 2026-12-17/18, final release `db76ea56`)

Repeated on 2026-12-19 on the pushed `8682cefb` with the same outcome and 23 migrations (launch closure report, section K).

A private MariaDB 10.11.20 server (production's engine and line), on the build machine, with fictional data only.
Scripts and logs are kept outside the repository (`~/.cache/humiq-hcm-2026-12-14/mariadb/staging.sh`,
`ops/ops-rehearsal.sh`, `focused/mariadb-pass5.txt`, `focused/ops-ops4.txt`; the run on `59fbb4b9` in
`focused/mariadb-pass4.txt`, `focused/ops-ops3.txt`; on `97fc821b` in `focused/mariadb-pass3.txt`, `focused/ops-ops2.txt`,
`focused/ops-ops2mail.txt`). Run 2026-12-17 23:59 → 2026-12-18 00:12 IST, in the release worktree with no uncommitted
change. The results match the runs on `59fbb4b9` and `97fc821b`; the counts below are the new run's.

| Step | Result |
|---|---|
| Production state: the production code (the database folder of `origin/production` before this release) installs and seeds a fresh schema, plus the fictional demo organisation | 515 tables, 41,290 rows |
| Release `db76ea56`, as `deploy.sh` runs it: `humiq:backup`, `migrate --force --isolated` (22 pending), `db:seed`, `humiq:sync-permissions`, the data step, demo top-up | All exit 0; all 22 migrations ran; no table lost rows |
| `humiq:audit:verify` after the release | 2,529 tenant events and 137 platform events verified |
| `humiq:config:validate` | Only the staging copy's own settings flagged (11 errors, 3 warnings: http URL, root database user, array mailer, debug log level, no health token, open `.env`, seed password); MariaDB accepted |
| Roll back the 22 migrations on the upgraded database | Refused once the release had written audit events (D60): the two newest rolled back, then the rollback stopped at `add_organisation_to_audit_events` ("68 audit events have their organisation sealed into the hash"); `migrate` put the two back; the chain still verifies (2,529 + 137) |
| Roll back the 22 migrations on a fresh install (no events), re-apply | Schema after the rollback identical to production's; re-apply exit 0 |
| Fresh install of the release | Schema identical to the upgraded one (38 s) |
| Restore the pre-release backup into an empty database | Checksum verified; restored in 6 s; row counts identical to the production state |
| Migrate the restored copy | Schema identical to the upgraded one; audit chains verify (2,461 + 107) |
| Concurrency suite (`tests/MySql`) on the same server | See HUMIQ_TEST_REPORT.md §3 |

Operations rehearsal on the staging copy, after the release (mail went to a local SMTP sink; nothing left the machine):

| # | Check | Result |
|---|---|---|
| 1 | `humiq:release:check --stage=before` with no backup | Exit 1: "Backup taken for this release" FAIL (no backup), as it must |
| 2 | `humiq:backup`, then `humiq:backup --verify` | Backup written; checksum verified (exit 0) |
| 3 | Release check again | Exit 0 |
| 4 | Audit: an event with `HUMIQ_AUDIT_CHAIN_KEY` set, `humiq:audit:anchor`, `humiq:audit:verify` | New event signed with the key of its own (`hmac1:872eb78c1589`); both chains anchored to a separate folder (`2026-12.jsonl`); verify exit 0 (2,530 + 137 events: older events keep their `APP_KEY`-derived key) |
| 5 | Release check `--mail-to=ops@staging.humiq.one` | Exit 0; the message arrived in the sink |
| 5b | Release check `--mail-to` a reserved address | Exit 1: "reserved address that is never mailed" (D61) |
| 6 | A notification e-mail through a real queue worker (`queue:work --memory=512 …`) | Recorded "sent"; the message arrived in the sink |
| 6b | A notification e-mail to a demo account (reserved domain) | Recorded "Not sent" with the reason, not retried (D62) |
| 7 | The mail server goes down | First attempt: the error is recorded and the delivery waits for a retry; after the retries: "failed" ("Connection refused") |
| 8 | `schedule:run` | Exit 0 |
| 9 | `humiq:release:check --stage=after` with worker and scheduler running | Exit 0: worker and scheduler heartbeats PASS, anchors written 7 minutes before, no migration pending; the failed delivery of step 7 counted ("Notification deliveries failed in the last day" WARN 1) |
| 9b | The same check with the scheduler stopped (mail-only rerun on `a26e4d0d`, `focused/ops-ops2mail.txt`; not repeated) | Exit 1: "Scheduler heartbeat" FAIL (last beat 586 s before) |
| 10 | `humiq:readiness` | Exit 1 on the staging copy's own settings (http URL, debug log, insecure cookie, no health token; validator 9 errors, 3 warnings), on the 15 fictional demo accounts on reserved domains, and on the statutory gate (67 rules, 0 verified, 7 open notices), as expected for staging; production must pass it |

Found by the first operations rehearsal and fixed before this one: the release check's false mail pass (D61), the
schema rollback that left the audit chain unverifiable (D60), demo e-mail logged as sent (D62), and a worker started
without `--memory=512` (section 1).

## 8. Switching an organisation to the RecruitmentEdge formal hand-over

Not part of the HumIQ release. Do it only when every row holds, in this order:

| # | Step | Done when |
|---|---|---|
| 1 | RecruitmentEdge `0bec080` (contract 1.1 with the closure fixes and the dependency security updates) pushed and deployed, staging first | Its `git rev-parse HEAD` on the server is `0bec080` or later |
| 2 | HumIQ's final commit deployed (it holds fixes D1 and D3) | Section 4 passes |
| 3 | Staging rehearsal between two separate staging servers on HTTPS ([HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md)) | Every journey row and failure case passes; result recorded in [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md) |
| 4 | Production pair created as in the procedure §3 (HumIQ connection, RecruitmentEdge values, receiver URL, all seven subscriptions, mappings) | Both connection tests pass; HumIQ health connected |
| 5 | Owner's written approval | Recorded with the date |
| 6 | The organisation's trigger set to "When the recruitment system hands the candidate over" | The first real hand-over is watched on both sides: upcoming joiner, documents stored with matching SHA-256, `employee.created` received |

Undo: set the trigger back to "on acceptance"; hand-overs already received stay as upcoming joiners.


## 9. From the first sign-in to the first payroll

After a first install (`docs/operations/deploy-commands.md` §2) or the release above. Each step names the screen or
the command as the code has it; none of it has been run on production.

| # | Step | Who | Where / command | Done when |
|---|---|---|---|---|
| 1 | First platform operator | Server operator | `.env`: `HUMIQ_BOOTSTRAP_OPERATOR_EMAIL`, `HUMIQ_BOOTSTRAP_OPERATOR_NAME`, then `php artisan db:seed --force` (ProductionSeeder: created once, sent a password-reset link; no password is ever set by the seeder) | The operator signs in and enrols MFA |
| 2 | Platform checks | Platform operator | `php artisan humiq:readiness` and **Platform → Platform readiness** | No FAIL line other than the statutory gate (step 9) |
| 3 | Commercial set-up (optional for a pilot) | Two platform operators | **Platform → Plans**, Billing catalogue, Tax & invoicing (maker and checker): `docs/operations/commercial-configuration-runbook.md` | Only if invoices are issued from HumIQ |
| 4 | First organisation (tenant) | Platform operator | **Platform → Tenants → New** with a reason (or `HUMIQ_BOOTSTRAP_TENANT_*` with `db:seed --force`): `docs/operations/tenant-operations-runbook.md` §1–2 | The organisation's first administrator receives the invitation (valid `HUMIQ_INVITATION_HOURS`, 72) |
| 5 | Organisation set-up | Organisation administrator | **Getting started**; **Configuration → Setup** (each area); **Organisation → Companies** (locale step: country, state, city, time zone, currency), **Organisation → Establishments**, departments, designations, locations | Getting started shows every set-up step done |
| 6 | Statutory and pay set-up | Organisation administrator | **Compliance → Statutory profiles** (PF, ESI, PT and LWF state per establishment; gratuity in or over CTC); **Compensation → Salary structures** (builder, approval by someone else); **Payroll → Payment banks** | One approved structure per population; every establishment has a profile |
| 7 | People | Organisation administrator / HR | **People → Employees → New** (hire wizard) or **Data import** (employees workbook, names not codes; staged check, then run); joiners appear on **Upcoming joiners**; **Invite to pre-boarding** sends the sign-in link | Data import run shows no errors; each employee has a salary (Current salary on the 360 view) |
| 8 | Joining | HR | Pre-joiners see only My joining, My profile and the task inbox until joining day; **Mark as joined** checks the joining requirements set in Setup (`employee.joining.*`) | Joined employees are active; nobody is active before joining |
| 9 | Statutory verification (blocks payroll finalisation) | Two platform administrators | Resolve the seven notices (**Compliance → Regulatory notices**), then verify each version payroll uses (**Compliance → Rule verification**), following [india-statutory-verification-worksheet-2026-12.md](../compliance/india-statutory-verification-worksheet-2026-12.md) | `humiq:readiness` statutory gate passes; with `payroll.enforce_verified_rules` on (default), finalising a month that uses an unverified version is refused with the list of versions |
| 10 | First payroll | Payroll team (two people) | **Payroll → Run payroll**: Pay month, Attendance (process, close), **Pre-payroll checks**, Run payroll, Review and approve (someone else), Close payroll, Publish payslips, Pay (bank file, journal voucher, mark as paid) | Payslips published; **Payments** shows one line per employee |

Run the first payroll in parallel with the previous system for at least one month and compare net pay, PF, ESI, PT,
LWF and TDS per employee before relying on it.

## 10. Incidents and recovery

| Situation | First action | Command / place | Then |
|---|---|---|---|
| Site down or 500 everywhere | `GET /up` (200 and `X-HumIQ-Release`), `GET /health/live`, `GET /health/ready` | `php artisan humiq:readiness`; Platform → Errors; `storage/logs` | A stale PHP opcode cache after a deploy serves the old release: reload PHP-FPM / Apache (deploy.sh step) |
| Nothing goes out (mail, notifications, exports) | Worker heartbeat | `php artisan humiq:release:check --stage=after` ("Queue worker heartbeat"); `supervisorctl status` / `systemctl status` of the worker | Restart the worker (`php artisan queue:restart` after a fix); failed jobs: Platform → Failed jobs; stuck notifications: `php artisan humiq:notifications:recover {--tenant=}` |
| Nothing runs on time (accruals, reminders, attendance) | Scheduler heartbeat | release check "Scheduler heartbeat"; the website account's crontab | Put the `schedule:run` cron back; jobs that missed their minute run at the next due time |
| Mail rejected by the server | release check `--mail-to=<mailbox>` | The answer of the mail server in the check's output | Fix `MAIL_*` in `.env`, `php artisan config:cache` (deploy only), re-run the check; a failed mail never stops the action that sent it (one "Mail could not be sent." warning) |
| Webhooks to RecruitmentEdge failing | Integrations → the connection's health | release check "Webhook deliveries given up in the last day" | After the receiver is back: **Replay** / **Replay selected** on the recruitment connection page or **Enterprise → Webhook deliveries** (audited); nothing is applied twice (event ids) |
| A user locked out of MFA | Confirm identity out of band | `php artisan humiq:mfa:reset {email} --reason="…"` (or `humiq:mfa:off` to switch MFA off for that person) | Both are audited with the reason |
| Audit verification fails | Do not delete anything | `php artisan humiq:audit:verify {--tenant=}` | Check `HUMIQ_AUDIT_CHAIN_KEY` / `APP_KEY` against the keys events were signed with (`HUMIQ_AUDIT_CHAIN_PREVIOUS_KEYS`); compare with the anchors on the anchor disk (`humiq:audit:anchor` lines); a key change, not tampering, is the usual cause |
| Data damaged or lost | Stop writes: `php artisan down` | `php artisan humiq:backup --list`, `--verify=<file>` | Restore per `docs/operations/backup-and-disaster-recovery.md` §5; then `humiq:audit:verify`, `humiq:release:check --stage=after`; record what was lost since the backup |
| A deletion or export stuck | Tenant operations | `docs/operations/runbooks/recovery.md` | `php artisan humiq:deletions:reconcile` after any restore |
| Payroll month finalised with wrong data | Do not edit rows | **Run payroll → Reopen month** (guided, audited) | Arrears or a corrected run, never a database edit |

Record each incident (what, when, who, commands run, outcome) in the release record.
