# Queue, scheduler and worker requirements

Phase 14 revision (3 October 2026). This replaces the Phase 0.2 note. The rules below are enforced by
`tests/Feature/Platform/OperationsHardeningTest.php` and the architecture tests. A new job or schedule
entry that breaks them fails the build.

## Rules every job follows

| Rule | Enforcement |
|---|---|
| Implements `TenantAwareJob`, captures the tenant at dispatch, and returns `[new BindTenantContext]` from `middleware()` | Architecture test (ADR-0013) |
| A tenant-aware job without a tenant **fails**; it never runs unscoped | `BindTenantContext` (Phase 14) |
| A job for a **suspended** tenant is not run. **SaaS.8:** it is deferred (`tenant_deferred_jobs`, encrypted, log `Queued job deferred: tenant suspended`) and dispatched again, once, when the tenant is reactivated; it used to be acknowledged and lost. Jobs that record what already happened outside HumIQ (`RunsForSuspendedTenants`) still run | `BindTenantContext`, `DeferredTenantJobs` |
| Per-user organisation-scope caches are cleared before and after each job (long-running workers) | `BindTenantContext` |
| Declares `$tries` and `$timeout`; jobs with more than one try declare `$backoff` | OperationsHardeningTest |
| `$timeout` is lower than every queue connection's `retry_after` (default **3900 s**, above the 3600 s payroll calculation), so a running job is never handed to a second worker | OperationsHardeningTest + `config/queue.php` |
| Work that must happen once is claimed (conditional update or unique key) inside the job, so a duplicate or retried job does nothing | Per domain (payroll run lock, inbound event lease, delivery claim, reminder logs) |
| Failed jobs are logged (`Queue job failed`: job, connection, queue, attempts, exception class) through the redacted log channels | `AppServiceProvider::registerObservability` |

## Job inventory

| Job | Tries / timeout / backoff | Purpose |
|---|---|---|
| `Payroll\Jobs\CalculatePayrollRun` | 2 / 3600 s / 60 | Calculate a payroll run (unique per run; a run no longer editable is left alone). **HROne parity PO-4:** queued by the run's "Calculate in background" (with `notify`: the person who asked is told in the app and by e-mail when it is done, not done or failed — `failed()` binds the tenant itself) and by `humiq:payroll:auto-calculate` (no notice) |
| `Compliance\Jobs\StatutoryReturnJob` | 2 / 1800 s / 60 | Build a statutory return (unique) |
| `Notifications\Jobs\DeliverNotification` | 3 / 60 s / 60, 300 | **Phase 14.** One email / SMS / push delivery, dispatched after commit, claimed queued → sending |
| `Integration\Jobs\ProcessInboundEvent` | 1 / 120 s | Apply one inbound integration event (leased claim; the scheduler retries) |
| `Integration\Jobs\ExportIntegrationLog` | 3 / 900 s / 60, 300 | **HROne parity SV-26.** One queued CSV export of the webhook delivery log or an API key's call log (unique per export; a finished export is left alone; `failed()` marks it failed) |
| `Letters\Jobs\RunLetterSchedule` | 3 / 1800 s / 60, 300 | **HROne parity WO-13.** Run one letter schedule as its owner (one cache lock per schedule; one letter per employee and occurrence, kept in `letter_schedule_items`) |
| `Letters\Jobs\BuildLetterDownload` | 3 / 900 s / 60, 300 | **HROne parity WO-13.** Build one bulk letter download zip as the person who asked (claimed queued → running; each letter audited as a DOWNLOAD; `failed()` marks it failed) |
| `Documents\Jobs\BuildEmployeeDocumentDownload` | 3 / 900 s / 60, 300 | **HROne parity WO-4.** Build one employee's "Download all documents" zip (an upcoming joiner) as the person who asked (claimed queued → running; only documents passing their scope and `view`, archived ones never; each document audited as a DOWNLOAD; `failed()` marks it failed) |
| `Expense\Jobs\BuildExpenseDocumentDownload` | 3 / 900 s / 60, 300 | **HROne parity XO-3.** Build one expense documents zip (receipt files and / or cover letters of chosen reports) as the person who asked (claimed queued → running; only reports and receipts in their scope passing `view`; each file audited; `failed()` marks it failed) |
| `Workflow\Jobs\SendWebhook` | 3 / 300 s / 60, 300 | Workflow webhook node |
| `Communication\Jobs\ProcessCommunication`, `DeliverCommunication` | 2–3 / 300 s | Announcement publishing and recipient delivery (idempotent recipients) |
| `Engagement\Jobs\ProcessEngagement`, `SendSurveyInvitations` | 2–3 / 300 s | Survey lifecycle and invitations (idempotent log) |
| `Attendance\Jobs\ProcessAttendanceDay` | 3 / 300 s | Process one attendance day |
| `Learning\Jobs\GenerateCertificateDocument`, `SendLearningReminders` | 2–3 / 300 s | Certificates and reminders |
| `Performance`, `Talent`, `Workforce`, `Compensation` reminder jobs, `EffectDueCompensation`, `ServiceDesk\Jobs\ProcessServiceDesk` | 2 / 300 s / 60 | Per-tenant `--queue` variants of the scheduled sweeps (unique per tenant) |
| `Offboarding\Jobs\GenerateTenantExport` | 1 / 3600 s | **SaaS.9.** Generate one tenant export package (claimed; resumable from its checkpoint; runs for closed and suspended tenants) |
| `Offboarding\Jobs\ExecuteTenantDeletion` | 1 / 3600 s | **SaaS.9.** Execute one approved tenant deletion (claimed; checkpointed steps; holds re-checked per batch; only when deletion is enabled; runs for closed tenants) |
| `Employment\Jobs\RunWorkbookImport` | 3 / 3600 s / 60, 300 | **Master uploads (2026-11-23).** Check or run one approved master workbook in its tenant; a retry carries on where the previous attempt stopped (finished worksheets and rows are not run again); `failed()` marks the workbook failed. **2026-12-02:** a check carries its token (a check started again replaces it; the older job then does nothing, and its `failed()` leaves the upload alone) and notes its progress on the upload for the live status; with no worker reporting, a check is also run by the web server after the page answers (`dispatchAfterResponse`), and a check after names were matched re-checks the rows only |
| `Employment\Jobs\RunEmploymentRequirementsPreflight` | 3 / 3600 s / 30, 120 | **Remediation I.13 (2026-11-25).** One employment data requirements pre-flight of a large organisation (above `HUMIQ_PREFLIGHT_QUEUE_THRESHOLD`, default 30,000 employed people), as the person who asked, on `HUMIQ_PREFLIGHT_QUEUE` (default `default`). Claimed pending → running (a duplicate or a retry of a finished run does nothing); stops between batches of 500 when superseded or cancelled; a failed attempt goes back to pending, the last one marks the run failed (`failed()` binds the tenant itself). Completed only when the policy, the companies it reaches and their own values did not change while it ran |
| `Payments\Jobs\ApplyProviderEvent` | 1 / 120 s | **SaaS.7.** Apply one verified payment-provider event to its payment (unique per event, leased claim, idempotent; runs for suspended tenants) |

In-app notifications are **no longer queued**. Phase 14 stores them at once (`notifyNow`), so a
delivery marked `sent` is really in the bell. Email and the other external channels go through
`DeliverNotification` after the business transaction commits.

## Scheduler inventory

Every entry runs `withoutOverlapping()->onOneServer()`. Each command that iterates tenants goes through
`App\Support\Tenancy\TenantRunner`:

- **Suspended tenants are skipped.** There are two scheduled exceptions, plus one queued one. Retention purge runs because purging is an obligation. Subscription settlement (SaaS.6) runs because commercial dates do not stop for a technical suspension, and it never changes the tenant's status. Payment reconciliation (`ApplyProviderEvent`, SaaS.7, marked `RunsForSuspendedTenants`) runs because a provider already moved the money; it touches only commercial records.
- **One tenant's failure is isolated.** It is reported and logged with the tenant id and exception class, the
  next tenant still runs, and the command exits non-zero.
- **Every run gets a correlation id** (`request_id` in Context), carried by its logs, audit rows and notifications.

| Command | Frequency | Idempotency | Purpose |
|---|---|---|---|
| `humiq:scheduler:heartbeat` | every minute | overwrite | Heartbeat read by `/health/ready` and `humiq:readiness` |
| `humiq:configuration:publish-due` | daily 00:05 | per change status | Publish approved configuration changes whose date arrived |
| `humiq:subscriptions:settle` | daily 00:15 | tail comparison under the tenant's commercial lock (a second run writes nothing) | **SaaS.6.** Record the expiry of subscriptions whose explicit trial, term or grace end has passed with no successor, effective the day after the end however late it runs (runs for suspended tenants too) |
| `humiq:compensation:effect` | daily 00:20 | per change lock | Make scheduled compensation changes / structure versions effective |
| `humiq:recruitment:assign-salaries` | daily 00:25 | employee row lock; only somebody with no salary and no request | Assign the salary approved in recruitment to joined employees who have none (`--dry-run` lists them) |
| `humiq:leave:accrue` | daily 01:00 | ledger keys | Post leave accruals; close leave years |
| `humiq:leave:expire-comp-off` | daily 01:15 | ledger keys (`comp-off-{claim}-expiry`) | Lapse unused comp-off credits past their validity (HROne parity HP-1) |
| `humiq:lifecycle:retirement-due` | daily 06:20 | once per employee and retirement date (`metadata.retirement_alerted_for`) | Raise `employee.retirement_due` 60 days ahead from the separation policy retirement age (HROne setup parity) |
| `humiq:contracts:expiry-alerts` | daily 06:30 | once per contract and end date (scheduler claim) | Tell HR (`employee.contract_extend`, in scope) and the line manager that a contract ends within `employee.contract.expiry_alert_days`; raise `employee.contract_expiring`. Nobody is exited automatically |
| `humiq:security:login-status` | daily 00:40 | status compare (only accounts whose state disagrees with the rule change; `users.disabled_by_rule` marks the rule's own suspensions) | Turn sign-in off for employees in the lifecycle states listed in `security.disable_login_states`, and back on for those the rule suspended once they leave them (HROne setup parity, Security → Disable login) |
| `humiq:access:role-rules` | daily 00:45 | compare and change (only `role_user` rows tagged `source = rule` that differ from what the rules give; a second run writes nothing; serialised per tenant by a cache lock) | Grant and remove roles by each tenant's role membership rules, for moves effective today, tenure conditions and accounts activated or suspended since; hires, moves and exits apply the rules at once through the queued `SyncRoleMemberships` job (HROne parity SV-7, Automation → Role) |
| `humiq:inbox:archive` | daily 01:30 | one archive row per person and item (an item the person restored is never archived again; tenants not on automatic archiving are skipped) | Archive each person's Approval Center items waiting longer than `inbox.archive.after_days`, except the excluded request types; archiving hides them from the queue and counts, never decides them (HROne setup parity P4, Inbox → Archive inbox) |
| `humiq:lifecycle:confirmation-reviews` | daily 06:15 | one review per employee and probation end date | Open confirmation reviews ahead of probation ends (HROne setup parity, confirmation policy) |
| `humiq:onboarding:start-due` | daily 06:25 | one plan of each kind per employee | Start the onboarding checklists and induction programmes whose template starts N days before joining, once the joiner is within those days (HROne setup parity 08.2; templates without the setting start as before, when the person enters preboarding); also removes expired "Download all documents" zips of employees (HROne parity WO-4; the row stays) |
| `humiq:expense:expire` | daily 01:25 | status (only `unreported` expenses change; expired ones are never touched again; a zip already removed is not touched) | Expire unreported expense receipts past the tenant's expense expiry period (`expense.expiry.*`; tenants with no period are skipped) (HROne setup parity EX-C); remove expense document zips past `humiq.expense.documents.download_hours` (the row stays, HROne parity XO-3) |
| `humiq:assets:acknowledgement-reminders` | daily 08:30 | once every `asset.acknowledgement.reminder_days` per assignment (`asset_assignments.acknowledgement_reminded_at`) | Remind employees to acknowledge assets whose sub type needs an acknowledgement (HROne setup parity AS-A) |
| `humiq:attendance:device-alerts` | hourly | once per silence (`settings.alerted_at`, cleared by the next punch) | E-mail when an attendance device or sync server sends nothing for longer than its alert window (HROne setup parity TO-8) |
| `humiq:attendance:easytime-sync` | every five minutes | yes (`sync_state.cursor`, device + external id unique; a lock per device) | Read EasyTime Pro punches into attendance for the organisation EasyTime is switched on for (Platform → Tenants → EasyTime; none = nothing); at most `HUMIQ_EASYTIME_MAX_ROWS` a run; `--check` reads without storing (2026-12-22) |
| `humiq:attendance:absence-alerts` | daily 07:30 | fires once per run of absences (the working day before must not be absent) | Absenteeism alerts for employees absent N working days in a row (attendance policy `absence_alert_days`; HROne setup parity TO-4) |
| `humiq:attendance:process` | daily 02:00 | recompute (deterministic) | Compute attendance records |
| `humiq:learning:tick` | daily 03:00 | per enrolment state | Rule assignments, overdue, certificate expiry |
| `humiq:audit:verify` (`--scheduled`) | daily 02:30 | append-only results | **SaaS.8.** Recompute every tenant chain and the platform chain; one `audit_verification_runs` row per chain. The readiness and operations pages read the latest results (STALE after `HUMIQ_AUDIT_VERIFICATION_MAX_AGE_HOURS`, 48). Exit code non-zero on a broken chain |
| `humiq:audit:anchor` | daily 03:10 | append-only file (one line per chain) | **HCM programme M6.** Write every audit chain's head (last event id, hash, count) to `HUMIQ_AUDIT_ANCHOR_DISK` / `HUMIQ_AUDIT_ANCHOR_PATH` (monthly `.jsonl`), the log, and `HUMIQ_AUDIT_ANCHOR_URL` when set; `humiq:audit:verify` reports a chain that no longer matches its anchors. Keep the anchor folder outside database backups' reach (another disk or a write-once store) |
| `humiq:backup` (`--scheduled`) | daily 01:30; does nothing unless `HUMIQ_BACKUP_SCHEDULED=true` | one gzip dump + `.sha256` + manifest line | **HCM programme (operations).** `mysqldump --single-transaction` (password in a private defaults file, never on the command line) or a SQLite file copy into `HUMIQ_BACKUP_PATH` (default `storage/app/backups`); verifies the dump, prunes this command's dumps older than `HUMIQ_BACKUP_KEEP_DAYS` (35). `--verify=<file>` checks a dump, `--list` lists them. Copying dumps off the host, encrypted, stays an operator task |
| `humiq:retention:purge` | daily 03:30 | delete-by-age (**batched, SaaS.8**) | Purge operational logs past retention, and (**SaaS.8**) warehouse snapshots past `warehouse.retention_days` (runs for suspended tenants too) |
| `humiq:documents:retention` (`--dry-run`, `--tenant=`) | daily 03:35 (acts only while `documents.retention.enabled`; off by default, no rule = keep) | state (an archived document is not archived again; a deleted file has `file_deleted_at`); documents on legal hold skipped; deletions stop while an organisation legal hold covers documents (`LegalHolds::heldUnderLock`, re-read per document) | **Documents governance 2026-12-14.** Apply each document type's retention rule (N months after expiry, a newer version or upload; archive or delete the file, keeping the record and its audit trail); every action audited plus one `BULK_OPERATION` summary per tenant; `--dry-run` lists what is due. Runs for suspended tenants too |
| `humiq:operations:prune` | daily 03:45 | delete-by-age | **SaaS.8.** `queue:prune-failed` and `queue:prune-batches` older than `HUMIQ_FAILED_JOBS_RETENTION_HOURS` (720); (**operability**) recorded errors not seen for `HUMIQ_ERROR_RETENTION_DAYS` (90), at most 1,000 rows per statement |
| `humiq:chat:tidy` | every minute | call status (only calls not yet ended change) | Messages and calls: end calls whose browsers have gone away (`TidyCalls`) |
| `humiq:errors:alert` | every minute | **conditional claim** per error (`alert_pending` cleared with `alerted_at` set before sending), so an alert is sent once | **Operability.** Alerts active platform operators (in-app, e-mail unless `HUMIQ_ERROR_ALERT_MAIL=false`, and `HUMIQ_ERROR_ALERT_WEBHOOK_URL` when set) to new, spiking and recurring errors recorded by the error reporter (Platform → Errors). Platform-level: reads `platform_errors` only, no tenant. A failed channel is logged, not retried |
| `humiq:offboarding:tick` | every 15 min | **conditional claims (SaaS.9)**: an export is claimed queued → generating (or a stale generating one), a deletion approved → in_progress | Exports whose worker stopped are dispatched again (resume from the checkpoint) or failed after `HUMIQ_EXPORT_MAX_ATTEMPTS`; ready packages past `HUMIQ_EXPORT_EXPIRY_DAYS` are deleted; approved tenant deletions past their cooling-off are dispatched and a stalled run is marked failed (**only when `HUMIQ_TENANT_DELETION_ENABLED=true`**). Platform-level: each export and deletion runs in a job bound to its own tenant |
| `humiq:signups:tick` | every minute | **conditional claims with a fencing token (SaaS.10)**: an application is claimed approved / failed_retryable → provisioning; the core re-checks the token under the row lock | Expires applications whose link or completion window passed (kept, never deleted); a set-up interrupted before its commit (lease `HUMIQ_SIGNUP_LEASE_MINUTES`) is retried; approved applications and failed ones past their backoff are provisioned (no operator: console only); a refused owner invitation is sent again (limited attempts); applications whose owner chose a password become active and lose the contact's name and address. Platform-level: no tenant before provisioning, so this is a scheduled command, not a queued job (invariant 25). Runs whether or not `HUMIQ_PUBLIC_SIGNUP_ENABLED` is on |
| `humiq:exit:tick` | daily 04:00 | per exit state | Start clearance inside the lead window |
| `humiq:letters:tick` | daily 06:50 | per schedule, employee and occurrence (`letter_schedule_items`); one `letter_on_effect` letter per transfer | Queue due letter schedules (`RunLetterSchedule`; one-time schedules delayed to their publish time), draft transfer letters on the effective date, expire bulk letter downloads (HROne parity WO-13) |
| `humiq:letters:esign-expire` | hourly at :10 | per signing request (only one still out for signature moves; the row is locked and re-checked) | Signing requests past their expiry date become expired and their open steps close (Documents and letters, e-signature) |
| `humiq:warehouse:export` | daily 05:00 | overwrite per day | Warehouse feed (non-sensitive fields unless enabled). **SaaS.8: only tenants with `warehouse.export_enabled`** |
| `humiq:demo:reset --force` | daily 03:00 **Asia/Kolkata** (`HUMIQ_DEMO_RESET_AT` / `_TIMEZONE`), only while `humiq.demo.nightly_reset` is on (unset: production only) | cache lock `humiq:demo:reset`; the wipe is one transaction; the rebuild tops up (re-run after a failed rebuild) | **2026-12-02.** The demo organisation (Demo Group, `deploy.sh --demo`) emptied and built again in the same tenant, so what visitors changed is gone by morning. Nothing to do on a server without one; refuses without `HUMIQ_DEMO_PASSWORD`, for an unmarked, closed or held tenant, or while a kept record references the demo. Recorded on the platform chain (`DEMO_ORGANISATION_RESET`). `docs/operations/deploy-commands.md` §3 |
| `humiq:lifecycle:reminders` | daily 06:00 | **`scheduler_claims` per tenant per day (Phase 14)**; `--force` to re-run | Joining, probation and document-expiry reminder events; reminders before a password expires (once per user and expiry date, `scheduler_claims` `password_expiring:{user}`; HROne setup parity) |
| `humiq:birthdays:send` | hourly (each tenant after 06:00 on its own clock) | `scheduler_claims` per tenant per day (`birthdays.day`) and per month (`birthdays.month`); `--force` to re-send | Birthday greetings, team reminders, the day's list and the month's list for celebration managers; `employee.birthday` for tenant rules (`docs/architecture/birthdays.md`) |
| `humiq:performance:reminders` | daily 07:00 | reminder log | Performance reminders |
| `humiq:performance:check-in-prompts` | hourly (each tenant once its clock reaches `performance.checkin.send_at`) | `scheduler_claims` per tenant per day (`performance.check_in_prompts`) + reminder log per person, scope and day; `--force` to re-run | **HROne setup parity HP-8b.** Goal check-in prompts (company / team / employee) on the days set in Setup → Performance; nothing is sent while every interval is "None" (the default) |
| `humiq:performance:feedback-rounds` | daily 06:40 | round status (a closed round is never closed again); one automatic round per policy and period (`feedback_rounds.auto` + period start) | **HROne setup parity HP-8h.** Closes 360 feedback rounds whose window has passed (clients' links stop, linked appraisals are scored again, employees told when their results may be read) and launches the current period's round of 360 policies that ask for automatic launch once its window opens |
| `humiq:performance:periodic-reviews` | daily 06:45 | review status (scheduled → open / missed once) | **HROne setup parity HP-8i.** Opens periodic reviews (performance policy review cycle) whose window has started, unless the policy asks for manual initiation, and marks unrated reviews whose window has passed as missed; nothing runs without such a policy |
| `humiq:learning:send-reminders` | daily 07:30 | reminder log | Learning reminders |
| `humiq:talent:send-reminders` | daily 07:45 | reminder log | Talent / succession reminders |
| `humiq:workforce:send-reminders` | daily 08:00 | reminder log | Workforce reminders |
| `humiq:compensation:send-reminders` | daily 08:15 | reminder log | Compensation reminders |
| `humiq:payroll:claim-reminders` | daily 08:40 | `scheduler_claims` per tenant and reminder month (`payroll.claim_reminders`) | Remind employees with a pay-on-claim reimbursement balance to claim it, in the months `payroll.claims.reminder_task` names (every month, quarter end, year end; off by default) (HROne setup parity BP-9) |
| `humiq:payroll:variable-pay-tasks` | daily 08:45 (acts only on `payroll.variable.task_day`; 0 = never, the default) | `scheduler_claims` per plan and month (`variable_pay_plan:{id}`) | Ask each employee's manager for the month's payout of their variable pay plan (`payroll.variable_pay_due`); the payout entered becomes a variable pay request (HROne setup parity BP-9) |
| `humiq:payroll:auto-calculate` | daily 05:15 (acts only on `payroll.auto_calculate_day`; 0 = never, the default; a day past the month's end runs on its last day) | `scheduler_claims` per tenant and month (`payroll.auto_calculate`) | Queue `CalculatePayrollRun` for every payroll run still open (draft, calculated, validated) — never approved, finalized or paid runs; nothing is validated, approved or finalized and no run is opened; each run audited `SCHEDULED` (`calculation = automatic`) (HROne parity PO-4) |
| `humiq:engage:credit-points` | daily 01:30 (acts only while `engage.points.enabled`; off by default) | ledger dedupe keys per employee and cycle (`credit:{employee}:{cycle}`), lapse and expiry per day | Credit each employee of a reward points policy their points for the cycle from the points budget (those the budget cannot cover wait for a deposit and are credited by a later run), lapse unused points of earlier cycles without carry forward, expire received points past the policy's expiry (HROne setup parity HP-9d) |
| `humiq:compliance:sync` | weekly Mon 00:30 | upsert by rule key | Load statutory rule packs (rules stay unverified; see statutory readiness) |
| `humiq:workflows:tick` | every 5 min | per instance state | Resume waiting workflows, escalate tasks |
| `humiq:communication:process` | every 5 min | recipient rows | Publish / deliver announcements |
| `humiq:engagement:process` | every 15 min | reminder log | Survey open / close, invitations, campaigns |
| `humiq:service-desk:process` | hourly | reminder log | SLA warnings / escalations, auto-close, catalogue promotion |
| `humiq:reports:run-due` | hourly | **conditional claim of `next_run_at` (Phase 14)**; runs as the report owner; HROne parity CA-10: also the shared dashboard views' notices (conditional claim of `dashboards.email_next_run_at`; a link only, recipients who could not open the view skipped, audited) | Scheduled report exports, dashboard view notices |
| `humiq:integrations:process` | every minute | leased claim | Apply due inbound integration events, retries, expired leases |
| `humiq:webhooks:deliver` | every minute | leased claim | Outbound webhook deliveries, retries, dead letters |
| `humiq:notifications:recover` | every 5 min | **conditional updates (SaaS.8)**: `sending` → `failed` only past the lease; a lost `queued` delivery is touched before it is dispatched again (the delivery claim prevents a double send) | Deliveries stuck in `sending` past `HUMIQ_NOTIFICATIONS_SENDING_LEASE_MINUTES` (15) are marked failed with an unknown outcome and never resent automatically; async deliveries left `queued` past `HUMIQ_NOTIFICATIONS_REQUEUE_AFTER_MINUTES` (60) are dispatched again. Suspended tenants wait |
| `humiq:billing:provider-events` | every 5 min | **leased claim per provider event; the reconciler ignores outcomes already recorded (SaaS.7)** | Retry payment-provider events that arrived before their payment was known, failed, or were left by a crashed worker. Platform-level: it iterates events, not tenants; each event is applied in a tenant-aware job bound to the tenant resolved from the verified provider reference |
| `humiq:billing:run` | daily 00:45, **only when `HUMIQ_BILLING_RUN_ENABLED=true`** (off by default: no price exists until B-4) | **unique billing period per subscription, kind and start; the period and its draft invoice are created in one transaction (SaaS.7 completion)**; `TenantRunner` (suspended tenants included) | Calculate the billing periods that are due (monthly in arrears on the monthly peak, annual in advance on the commitment, monthly true-up) and draft their invoices. Drafts only: issue stays an operator step gated by a verified tax rule. Manual run: `php artisan humiq:billing:run --tenant=<slug> --as-of=YYYY-MM-DD` |

## Configuration

| Setting | Development | Tests | Production requirement |
|---|---|---|---|
| `QUEUE_CONNECTION` | `database` | `sync` (phpunit.xml) | `redis` (Horizon) or `database` with supervised workers |
| `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` | 3900 | — | ≥ 3900 (longest job timeout + margin) |
| `CACHE_STORE` | `database` | `array` | `redis` or `database` (the scheduler heartbeat lives in the cache) |
| `SESSION_DRIVER` | `database` | `array` | `redis` or `database` |

## Operational requirements

1. **Workers.** At least one worker per environment where email, webhooks, integrations or queued sweeps are expected:
   ```bash
   php artisan queue:work --sleep=3 --tries=3 --timeout=3700 --memory=512 --max-time=3600
   ```
   Production readiness closure, the relationship that prevents a running job from being picked up
   by a second worker:

   | Value | Setting | Rule |
   |---|---|---|
   | Job timeout | `$timeout` per job (60–3600 s) | The worker kills a job that exceeds it |
   | Worker `--timeout` | 3700 s | Above the longest job timeout |
   | `retry_after` | 3900 s (`DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER`) | Above the worker timeout, so a job is re-delivered only after its worker has given up |
   | Backoff | `$backoff` per retried job (60 / 300 / 900 s) | Retries are spaced |
   | `--memory` / `--max-time` | 512 MB / 3600 s | The worker restarts cleanly (the supervisor brings it back) |

   Run workers under a supervisor (systemd / Supervisor, `autorestart=true`, `stopwaitsecs=3720`) and
   restart them on deploy (`php artisan queue:restart`). With Redis, use Horizon with the same limits.
   `humiq:config:validate` refuses `retry_after` ≤ 3600; work that must happen once is claimed
   inside the job, so a duplicate delivery does nothing.
2. **Scheduler.** It runs every minute; `onOneServer()` requires a shared cache (database or Redis) when more than one node runs cron:
   ```
   * * * * * cd /path/to/humiq && php artisan schedule:run >> /dev/null 2>&1
   ```
   `/health/ready` reports `scheduler: warn` when the heartbeat is older than `HUMIQ_HEARTBEAT_MAX_AGE` (180 s).
3. **Failed jobs.** `/health/ready` and `humiq:readiness` warn on any failed job. Inspect them with `php artisan queue:failed` and retry with `queue:retry` once the cause is fixed.
4. **Dead letters.** Inbound integration events and webhook deliveries that exhaust their retries become `dead_letter` (audited). Reprocess them or replay from the Integration Hub screens.

## Production topology (target)

```
Web / API (php-fpm) ──dispatch (after commit)──► Redis / DB queue ──► supervised workers ──► Job (tenant re-bound, scopes reset) ──► Audit / result
Scheduler (cron, one node + shared cache lock) ──► humiq:* commands ──► TenantRunner (active tenants, isolated failures)
Probes: /health/live (process)  /health/ready (database, cache, storage critical; queue, failed jobs, scheduler, dead letters warn)
```
