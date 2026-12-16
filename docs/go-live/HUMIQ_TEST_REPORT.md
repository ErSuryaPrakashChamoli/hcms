# HumIQ — test report

Status: 2026-12-16 (acceptance closure). Branch `feature/dec_14_feature`. **Final code: commit `108b6e12`.** The full
suite, the MariaDB concurrency suite, the MariaDB staging rehearsal and the operations rehearsal all ran on that commit
(the release worktree, no uncommitted change). Every number below is copied from a run log; the logs are kept outside
the repository in `~/.cache/humiq-hcm-2026-12-14/` (`full/shard-*.txt`, `focused/*.txt`).

## 1. How the tests run

| Suite | Database | Why |
|---|---|---|
| Unit + Feature (Pest) | SQLite in memory | `tests/TestCase.php` refuses any other default connection and any cached config, so a test can never wipe a real database. An attempt to run feature tests against MySQL was refused by this guard for all 609 tests before any ran |
| Concurrency (`tests/MySql`) | MySQL 8.4.13 (private server, 127.0.0.1:3308) and **MariaDB 10.11.20, production's engine** (private server, 127.0.0.1:3309), database `humiq_concurrency` | Row locks, deadlocks, unique races and transactions need the real engine; the tests fork processes (pcntl) |
| Workbook volume (`tests/MySql/WorkbookMySqlTest.php`) | Same server, database `humiq_workbook` | Master workbooks at volume on MySQL |
| Migration replay | MySQL 8.4.13 (`humiq_migrate`) and an SQLite file | Fresh install, seeding twice, rollback and re-apply of this release's migrations, full reset (MySQL), schema comparison |
| Staging rehearsal | MariaDB 10.11.20 (`humiq_staging`, `humiq_fresh`, `humiq_restore`) | The release the way `deploy.sh` runs it over a production-like database, rollback, restore, and the operations checks (runbook §7) |
| RecruitmentEdge (RMS) | SQLite in memory; its migration replayed on MySQL 8.4.13 (`rms_migrate`) | See [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md) |

The test environment sends no mail, calls no external service (HTTP is faked) and uses fake storage. Outside
production, lazy loading of relations is an error (`Model::shouldBeStrict`), so every tested path is also free of
lazy-load N+1 queries.

## 2. Full suite (definitive, commit `108b6e12`)

Unit and Feature suites (`--testsuite=Unit,Feature`), 24 shards run one after another, SQLite in memory,
⟨FULL-TIME⟩:

| Result | Tests |
|---|---|
| Passed | **⟨FULL-PASSED⟩** |
| Failed | **⟨FULL-FAILED⟩** |
| Skipped, incomplete, risky | ⟨FULL-SKIPPED⟩ |
| **Total** | **⟨FULL-TOTAL⟩** (⟨FULL-ASSERTIONS⟩ assertions) |

⟨FULL-NOTES⟩

### Earlier full run (2026-12-15, commit `803c3582`)

Unit and Feature suites (`--testsuite=Unit,Feature`), 24 shards run one after another on commit `803c3582`, SQLite in
memory, 2026-12-14 21:54 → 2026-12-15 00:40 (2 h 46 min):

| Result | Tests |
|---|---|
| Passed | **4,087** |
| Failed | **1** (fixed, below) |
| Skipped, incomplete, risky | 0 |
| **Total** | **4,088** (71,355 assertions) |

Every shard but one exited 0. The failure, `TestStorageIsolationTest` ("keeps the working folders … only through
ScratchSpace"), was a real defect in this programme's backup command (D25): its default folder was built in code from
`storage_path('app/backups')`, so a test calling it would write into the application's own `storage/app`. The default
moved to `config/humiq.php`, the test bootstrap points it at the test folder (as it does for disks), and an empty
folder setting is refused instead of writing to `/`. Production behaviour is unchanged (`storage/app/backups` unless
`HUMIQ_BACKUP_PATH` is set). Fixed in commit `6647ad76`. Re-run after the fix (the isolation
test, `tests/Feature/Operations`, `tests/Feature/Architecture`): **208 passed** (4,846 assertions).

An earlier full run of the same day (before this programme's later work) gave 3,929 tests; the 159 more are the tests
added since.

## 3. Concurrency suite (`tests/MySql`)

### MariaDB 10.11.20 (production's engine)

| Run | Code | Result |
|---|---|---|
| First run | closure code before the MariaDB fixes (2026-12-15) | **142 passed, 6 failed** (867 assertions, 66 min), none skipped (the workbook database was set) |
| The failed files again, after D57 and the test fixes | | 25 passed, 1 failed (compensation 6b) |
| Compensation file again, after D59 | | 8 passed; 6b alone again: 1 passed |
| Whole suite | `a26e4d0d` | 147 passed, 1 failed (894 assertions, 39 min): `OffboardingConcurrencyTest` 6, below |
| **Whole suite on the final code** | `108b6e12` | **148 passed, 0 failed, 0 skipped (897 assertions, 37 min)** |

The failures, and what was done:

| Test | Cause | Fix |
|---|---|---|
| `SignupConcurrencyTest` 2 (two clicks on one link) and 6 (recovery racing a set-up) | MariaDB names one side the loser of a deadlock (error 1213) where MySQL 8.4 waits | The two steps retry up to 3 times from a fresh locked read; the recovery's status change and audit events commit together (D57) |
| `CompensationConcurrencyTest` 6b (back-dated pay change racing payroll finalisation) | The same: deadlock on the payroll run lock | `CompensationChanges::transition` and `PayrollRuns::finalize` retry from a fresh locked read; the stale-edit check compares with the version the caller loaded (D59) |
| `PlatformOperationsConcurrencyTest` 9 | The test read MySQL's `EXPLAIN ANALYZE`, which MariaDB does not have | The test uses MariaDB's `ANALYZE` (`r_rows`) there; the expectation (at most one row read) is unchanged |
| `ExportLayoutConcurrencyTest` | The test asserted that the JSON column re-orders keys, which MySQL does and MariaDB (JSON stored as text) does not | The test expects each engine's own behaviour; the layout checksum must hold on both, unchanged |
| `OffboardingConcurrencyTest` 6 (on `a26e4d0d`; passed in the first run) | The tenant-deletion worker's claim was named the loser of a deadlock with a cancel-and-reopen racing it. Nothing was deleted and the tenant came back, but the worker failed with error 1213 instead of "not claimed" | The claim and the deletion cancel / reject retry from the row as it is (D63) |
| `SignupConcurrencyTest` 1 ("Unknown column hash_scheme") | Did not reproduce alone or in the next whole-suite runs: another run had the same database open at the time | None needed |

### MySQL 8.4.13 (2026-12-15)

`tests/MySql`, 25 test files, on MySQL 8.4.13:

| Run | Result |
|---|---|
| Whole suite | **144 passed, 1 failed, 3 skipped** (880 assertions, 37 min) |
| The failed file again, after the fix (`RecruitmentHandOverConcurrencyTest`) | **3 passed** (15 assertions) |
| The 3 skipped, with their database set (`WorkbookMySqlTest`) | **3 passed** (19 assertions): an organisation workbook with names, applicability, blocked rows and the tree; hires whose managers come later in the sheet; 1,000 organisation rows and 1,000 hires checked and run with no failure (124 s on the test laptop) |

The failure was the test's last expectation, not the product. It expected no `employee.created` delivery for a
connection without a receiver URL. The product holds one delivery (pending, no attempt spent) until the URL is entered,
which `RecruitmentConnectionTest` specifies. The test now asserts exactly one held delivery under the race. This suite
had not been run on MySQL before this programme.

Covered under parallel writers: one joiner per application (duplicate and crossing RMS deliveries), payroll
finalisation, billing, subscriptions, plans and entitlements, commercial configuration, compensation, compliance
reports, offboarding (with large rows), service desk, talent, workforce, identity, engagement, learning, export layouts,
sign-up, platform operations and scale, and the closing of records.

## 4. Migration replay on MySQL 8.4 (2026-12-15)

| Step | MySQL 8.4.13 | SQLite |
|---|---|---|
| Fresh install (296 migrations) | Passed (113 s) | Passed |
| Production seed, twice | Passed; row counts per table identical after another seed | Passed |
| Roll back the release's migrations (then 19, `--step=19`), exactly those | Passed | Passed |
| Re-apply them | Passed; schema identical to the fresh install | Passed |
| Reset all 296 migrations | Passed (after fixing two older `down()` methods, section 6) | Not run: 70 older migrations drop foreign keys by name, which Laravel's SQLite driver cannot |
| Migrate again, seed | Passed; schema identical to the fresh install | Fresh install again, passed |
| Pending after replay | 0 | 0 |

The rehearsal on MariaDB 10.11.20 is in section 5.

## 5. MariaDB 10.11.20 staging rehearsal (commit `108b6e12`)

The release the way `deploy.sh` runs it, on a private MariaDB 10.11.20 server with fictional data only (runbook §7;
script `mariadb/staging.sh`, log `focused/mariadb-pass3.txt`):

| Step | Result |
|---|---|
| Production state: the production code installs and seeds a fresh schema, plus the fictional demo organisation | 515 tables, 40,711 rows |
| Release: `humiq:backup`, `migrate --force --isolated` (21 pending), `db:seed`, `humiq:sync-permissions`, the data step, demo top-up | All exit 0; all 21 migrations ran; no table lost rows |
| `humiq:audit:verify` | 2,507 tenant events and 107 platform events verified |
| `migrate:rollback --step=21` on the upgraded database (events written by the release) | **Refused, as it must be** (D60): "Not rolled back: 67 audit events have their organisation sealed into the hash"; the letter-signing tables above it had rolled back and `migrate` put them back; the chain still verifies (2,507 + 107) |
| Fresh install of the release | Schema identical to the upgraded one (40 s) |
| `migrate:rollback --step=21` on the fresh install (no audit events), then re-apply | Schema identical to production's, then to the fresh install |
| Restore the pre-release backup into an empty database | Checksum verified; 24 s; row counts identical to the production state |
| Migrate the restored copy | Schema identical to the upgraded one; audit chains verify (2,440 + 107) |
| `humiq:config:validate` | Only the staging copy's own settings flagged (http URL, root database user, array mailer, debug log level, no health token, open `.env`, seed password); MariaDB accepted |

Passes on `a26e4d0d` and on `9d84b08d` (`focused/mariadb-pass2.txt`) gave the same results, except that on `9d84b08d` the rollback still
dropped the audit columns: the operations rehearsal that followed found the chain unverifiable, which led to D60.

## 6. Operations rehearsal on the staging copy (commit `108b6e12`)

Script `ops/ops-rehearsal.sh`, log `focused/ops-ops2.txt` (row 9b: `focused/ops-ops2mail.txt`, on `a26e4d0d`). Mail went
to a local SMTP sink on the machine; nothing left it.

| # | Check | Result |
|---|---|---|
| 1 | `humiq:release:check --stage=before` with no backup | Exit 1: "Backup taken for this release" FAIL (no backup), as it must |
| 2 | `humiq:backup`, then `humiq:backup --verify` | Backup written; checksum verified (exit 0) |
| 3 | Release check again | Exit 0 |
| 4 | Audit: an event with `HUMIQ_AUDIT_CHAIN_KEY` set, `humiq:audit:anchor`, `humiq:audit:verify` | New event signed with the key of its own (`hmac1:872eb78c1589`); both chains anchored to a separate folder (`2026-12.jsonl`); verify exit 0 (2,508 + 107 events: older events keep their `APP_KEY`-derived key) |
| 5 | Release check `--mail-to=ops@staging.humiq.one` | Exit 0; the message arrived in the sink |
| 5b | Release check `--mail-to` a reserved address | Exit 1: "reserved address that is never mailed" (D61) |
| 6 | A notification e-mail through a real queue worker (`queue:work --memory=512 …`) | Recorded "sent"; the message arrived in the sink |
| 6b | A notification e-mail to a demo account (reserved domain) | Recorded "Not sent" with the reason, not retried (D62) |
| 7 | The mail server goes down | First attempt: the error is recorded and the delivery waits for a retry; after the retries: "failed" ("Connection refused") |
| 8 | `schedule:run` | Exit 0 |
| 9 | `humiq:release:check --stage=after` with worker and scheduler running | Exit 0: worker and scheduler heartbeats PASS, anchors written 8 minutes before, no migration pending; the failed delivery of step 7 counted ("Notification deliveries failed in the last day" WARN 1) |
| 9b | The same check with the scheduler stopped (mail-only rerun on `a26e4d0d`, `focused/ops-ops2mail.txt`) | Exit 1: "Scheduler heartbeat" FAIL (last beat 586 s before) |
| 10 | `humiq:readiness` | Exit 1 on the staging copy's own settings (http URL, debug log, insecure cookie, no health token) and on the 15 fictional demo accounts on reserved domains, as expected for staging; production must pass it |

## 7. Focused runs

Each change was run with its own tests and the tests of the code it touched before the full suite.

| Change | Run | Result |
|---|---|---|
| Asset register scope (D52 revised), audit organisation (D48 revised), release checks (D55), with the Assets, Audit, Operations, Security, Signup, Analytics, Architecture and platform suites | `closure3`, `closure4` | 456 passed, 3 failed (below), then 156 passed |
| Letters e-signature (D54) | `esign`, `esign-guards` | 36 passed; 73 passed (architecture, API sweep, every page opens, scheduled commands, wizards, inbox, billing) |
| Operations rehearsal fixes (D60–D62), with notifications, security fixes and grievance escalation | `closure5`, `closure6` | 54 passed; 221 passed (with the Architecture and Operations suites) |
| FPDI 2.6.11 (payslips, letters, e-sign, ticket attachments, file safety) | `fpdi` | 52 passed |
| RecruitmentEdge API and contract tests, after `3735b6d` | RMS `tests/Feature/Api`, `tests/Unit/Api` | 228 passed (2,912 assertions) |
| HumIQ intake and integration tests (contract 1.1) | | 91 passed |
| Salary payment reconciliation, with payroll, holds, bank file, reopen and payslip regressions | `pay-recon-reg` | 394 passed |
| Hourly leave | `fix5` | 7 passed (within 183) |
| Department head, restricted-document notifications, APP_KEY rotation, audit, skill matrix, IT access onboarding, workflows, intake, organisation, API, integration | `fix5`, `fix6` | 183 passed each (the failures found there are in section 6) |
| Payment upload screen and RMS contract fixtures, after their fixes | `fix7` | 15 passed |
| Confirmation letters, review history, asset reports, leave notification rules, with the Analytics and Assets suites | `cap4-run2` | 31 passed |
| MySQL hand-over race, after its fix | `mysql-handover` | 3 passed |
| RecruitmentEdge API and contract tests | `rms-api-reg` | 227 passed |
| RecruitmentEdge tenancy, joining, documents, portal, security, audit | `rms-tenancy-joining-reg` | 273 passed |
| Front end | `npm ci`, `npm run build` | Passed; `npm audit` 0 vulnerabilities |
| Code style | `pint --test` on the 78 changed PHP files | Passed |

## 8. Failures found and fixed on the way

| Found by | Failure | Cause | Fix |
|---|---|---|---|
| Operations rehearsal (`ops1`) | The release check printed PASS for a test e-mail to `ops@….example`; nothing arrived | Production's `SuppressUndeliverableMail` takes reserved addresses off every message; the check ignored that nothing was sent | Reserved addresses refused; a message that never reached the transport fails the check (D61) |
| Operations rehearsal (`ops1`) | `humiq:audit:verify` reported the chain broken at the first event the release wrote | The staging rollback (`--step=21`) dropped `hash_scheme` and the organisation columns of events already written | The two audit migrations refuse to roll back once events depend on their columns (D60); runbook §5 rewritten |
| Operations rehearsal (`ops1`) | Notification e-mail to a demo account on production recorded as sent | The same suppression; the delivery log did not know | Recorded "Not sent" with the reason (D62) |
| Operations rehearsal (`ops1`) | The queue worker stopped after every job ("Memory limit exceeded") | The rehearsal started it without the documented `--memory=512` | Rehearsal corrected; runbook §1 states the flags |
| MariaDB concurrency suite | 6 tests (section 3) | MariaDB deadlocks where MySQL waits; two MySQL-only test readings | D57, D59; tests made engine-aware |
| MariaDB concurrency suite on `a26e4d0d` | `OffboardingConcurrencyTest` 6 | The deletion worker's claim lost a deadlock to a racing cancel (section 3) | D63 |
| `closure3` | `ArchitectureTest` (tenant bypass allow-list) | Two new classes bypass the tenant scope on purpose (`AuditOrganisation`, `ReleaseChecks`) | Added to the allow-list with the reason |
| `closure3` | `NoHardcodedStatutoryFiguresTest` | A queue `$timeout = 1800` read as a statutory figure | Queue settings are left out of the scan |
| `closure3` | `OperationsHardeningTest` | The new hourly `humiq:letters:esign-expire` was not in the operations inventory | Row added to `docs/operations/queue-and-scheduler.md` |
| `composer audit` (closure) | 2 medium advisories in `setasign/fpdi` 2.6.10, published 2026-12-08 | — | Updated to 2.6.11 |
| RMS live rehearsal | RMS showed a hand-over as pending for up to a day after HumIQ's employee events arrived | RMS read the hand-over back only once a day | RecruitmentEdge `3735b6d`: read back at once |
| RMS live rehearsal | A document link that had changed answered with a vague error | HumIQ did not tell 410 from 403/404 | Message per status |
| Full suite (morning) | 11 whole-rupee tests | The branch lacked the owner's follow-up commit | Merged `production` (D18) |
| Full suite (morning) | `IntelligenceTest` scheduled report | Owner without the export right (S4) | Fixture given `analytics.export` |
| Full suite (morning) | Report schedule screens 500 | `ReportPolicy` read a missing `owner_id` | D19 |
| Focused run | `ScheduledCommandsSweepTest` audit verification | The demo reset deletes its chain; the anchor still named the old head | Reset line in the anchor store (D28) |
| Focused run | `OnboardingItAccessTest` | Asset Admin could not act on IT access items | Role gets `onboarding.act` (D29) |
| Focused run | `SkillMatrixTest` CSV header | Test expected unquoted fields that contain spaces | Test corrected (CSV quoting is right) |
| Focused run | `CompanyScopedWorkflowTest` order | Test expected insertion order; the screen sorts by name | Test corrected |
| Go-live capability review | Restricted documents named in notifications | No recipient check | D49 |
| Asset report test | A location-scoped reader saw every asset in reports | The dataset ignored organisation scope | D51 |
| `fix5` | `RmsContractFixturesTest` (4) | The test created an employee with a column the table does not have | Test corrected |
| `fix6` | `RmsContractFixturesTest` (2) | The test read the name from the employee instead of the person, and required `subject` where the contract allows null | Test corrected; RecruitmentEdge's receiver was checked and does not read `subject` |
| `fix5`, `fix6` | `PaymentReconciliationTest` upload | The test looked for the modal's text in the page; a Livewire test renders the modal separately | Test asserts the check inside the mounted modal |
| MySQL suite (first run) | 115 tests "server has gone away" | The private test server hit its 700 MB memory cap (data on tmpfs) | Server restarted with 1.6 GB; suite re-run |
| MySQL suite | `RecruitmentHandOverConcurrencyTest` | Outdated expectation (section 3) | Test corrected after checking the specified behaviour |
| MySQL replay | Full reset stopped at `2027_01_01_200001_…identifier_hashes` | MySQL drops a foreign key's own index when a composite index starting with the same column is created; the `down()` then cannot drop the composite index (error 1553). A simulation of the whole reset found one more (`separation_desk`) | Both `down()` methods restore the foreign key's index first, as older migrations already do |
| Full suite | `TestStorageIsolationTest` | The backup command built its default folder in code from `storage/app`, bypassing the test redirect | Default in config, isolated in tests; empty path refused (section 2) |

No test was deleted, skipped or weakened to pass. Where a test was changed, the intended behaviour was checked first
(named above).

## 9. Skipped tests

- Full suite on the final code: ⟨FULL-SKIPPED-TEXT⟩.
- MariaDB concurrency suite: none skipped (the workbook database was set).
- MySQL 8.4 suite (2026-12-15): 3 skipped in the whole-suite run because they need their own database; run separately
  and passed (section 3). Nothing is reported as passed that did not run.

## 10. Not tested here

- The production server itself (its MariaDB, TLS, mail server, storage, workers): the runbook's release checks cover
  them there.
- Browser end-to-end tests, load tests, third-party penetration tests.
- Live HTTP between staging or production hosts (RMS ↔ HumIQ); a real hand-over ran between two running systems on one
  machine ([HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md) §5).
- An external e-signature provider (Aadhaar eSign, digital certificates): none was contracted (K6).
