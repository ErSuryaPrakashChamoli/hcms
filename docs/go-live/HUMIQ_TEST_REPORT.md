# HumIQ — test report

**Update, 2026-12-19.** The pushed code is `8682cefb`, five code commits after `db76ea56`. On it: full suite **4,225 passed, 0 failed,
0 skipped** (72,883 assertions, 608 files); MariaDB concurrency suite **149 passed**; the release and operations rehearsals and the live
journey ran again. Results and logs: launch closure report, [section K](HUMIQ_LAUNCH_CLOSURE_REPORT.md#k-update-2026-12-19-the-pushed-version). The rest of this report is the record of `db76ea56`.

Status: 2026-12-18 (launch closure). Branch `feature/dec_14_feature`. **Final code of the closure: commit `db76ea56`.** The MariaDB
staging rehearsal, the operations rehearsal, the MariaDB concurrency suite and the full suite all ran on it, one after
another, in the release worktree with no uncommitted change (from 2026-12-17 23:59). `db76ea56` fixes the one failure of
the full suite on `59fbb4b9` (section 2, D71). RecruitmentEdge's final commit is `a4b9333`; its whole suite ran on it,
and the live journey between the two systems on HumIQ `59fbb4b9` and RecruitmentEdge `a4b9333` (section 7). The three
hands-on journeys ran on `59fbb4b9` in a browser (section 7); `db76ea56` changes no page, form or response. The earlier
final codes, `59fbb4b9` and `97fc821b`, and their runs are kept below as history. Every number below is copied from a
run log; the logs are kept outside the repository in `~/.cache/humiq-hcm-2026-12-14/` (`full/shard-*.txt`,
`focused/*.txt`; the `59fbb4b9` full run in `full-59fbb4b9/`, the `97fc821b` one in `full-97fc821b/`).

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

## 2. Full suite (definitive, commit `db76ea56`)

Unit and Feature suites (`--testsuite=Unit,Feature`), 24 shards run one after another, SQLite in memory,
2026-12-18 00:45 → 04:10 (3 h 25 min):

| Result | Tests |
|---|---|
| Passed | **4,183** |
| Failed | **0** |
| Skipped, incomplete, risky | 0 |
| **Total** | **4,183** (72,514 assertions) |

Every shard exited 0. The totals are summed from the 24 JUnit files (4,183 test cases; no failure, error or skip
element) and match each shard's own summary line; the runner recorded the release worktree at `db76ea56` with no
changed file (`full/COMMIT`; logs `full/`). Against `59fbb4b9` there is one more test, the window test in
`ShadowModeTest` (D71).

### Full run on `59fbb4b9` (2026-12-17 evening)

The same suite on `59fbb4b9`, 20:27 → 23:51 (3 h 24 min): **4,181 passed, 1 failed, 0 skipped** (4,182 tests, 72,511
assertions; logs `full-59fbb4b9/`). The failure was `ServiceDesk/ServiceDeskScaleTest`: the service desk API read 9
queries with 15 requests and 11 with 150. Alone it passed three times (`focused/sdscale-1` … `-3`: 9 and 9). The two
extra queries were the API request's two entitlement observations: their write gate opened a new ten-minute window on
the wall clock (`time()`) while the test froze the application's clock, and the test ran from about 22:09:53 to
22:10:02 (shard 12 started 22:02:34, about 439 s of tests before it), across 22:10:00. The gate now follows `now()`
(D71, `db76ea56`); `ShadowModeTest` gained a test that fails on the old gate (`focused/shadow-oldcode`: "Failed
asserting that 1 is identical to 2") and passes on the new (`focused/shadow-fix`: 81 passed, 854 assertions, with the
entitlement tests and the scale test).

### Full run on `97fc821b` (2026-12-17 morning)

Unit and Feature suites (`--testsuite=Unit,Feature`), 24 shards run one after another, SQLite in memory,
2026-12-17 07:56 → 11:29 (3 h 33 min):

| Result | Tests |
|---|---|
| Passed | **4,157** |
| Failed | **0** |
| Skipped, incomplete, risky | 0 |
| **Total** | **4,157** (72,205 assertions) |

Every shard exited 0. The totals are summed from the 24 JUnit files and match each shard's own summary line;
the release worktree was at `97fc821b` with no uncommitted change (logs `full-97fc821b/`).

### Full run on `41b5ed58` (2026-12-17)

The same suite on `41b5ed58`, 03:15 → 06:39 (3 h 24 min): **4,156 passed, 1 failed, 0 skipped** (4,157 tests, 72,202
assertions; logs `full-41b5ed58/`). The failure was `ComplianceControlRoomTest`: its expectation predated the stored
evidence of EPF v4 (section 8), fixed in `7b7e1894`. `97fc821b` then took the Guzzle security update (S22).

### Full run on `108b6e12` (2026-12-16)

The same suite on commit `108b6e12`, 2026-12-16 15:35 → 19:08 (3 h 34 min):

| Result | Tests |
|---|---|
| Passed | **4,133** |
| Failed | **1** (a test defect, below) |
| Skipped, incomplete, risky | 0 |
| **Total** | **4,134** (71,876 assertions) |

The failure was `NamedEmployeeStructuresTest` ("adds employees from codes pasted out of a spreadsheet"). Its employees
had generated names, and one came out as "O'Conner". The employee field writes its option labels as JSON, so the
apostrophe appears in the page source as `\u0027`, and the test's text match missed it. The page itself shows the name
correctly: reproduced with a fixed apostrophe name and checked in the rendered HTML. The test now gives its three
employees fixed names (commit `9aad016c`); the file then passed (8 tests).

The run was repeated because the branch moved while it ran: besides the test fix, another session committed
`50f44373` (sign-in page and website links) and `1e3d1c50` (upload workflows, attendance uploads, `deploy.sh`).

### Runs that did not finish, and why

| Code | What happened |
|---|---|
| `9aad016c` | The MariaDB staging rehearsal, the operations rehearsal and the MariaDB concurrency suite passed (148 passed, 899 assertions, 36 min). The full suite was stopped after 2 of 24 shards on purpose: the integration closure was about to change code (statutory fixes), so its result would not have described the final code |
| `91244880` | The MariaDB staging rehearsal stopped at seeding: "Data too long for column 'source'" for two new rule versions (section 8). The chain was stopped and the defect fixed in `520eed09` |
| `520eed09` | The MariaDB staging rehearsal and the operations rehearsal passed (2026-12-16 23:40 → 23:52; logs `*-520eed09.txt`). The chain was then stopped before the concurrency suite: the dependency audit found 34 advisories published that week (S21), fixed in `2cb7fb95`, and everything ran again on `2cb7fb95` |
| `2cb7fb95` | The MariaDB staging rehearsal, the operations rehearsal and the MariaDB concurrency suite passed (148 passed, 897 assertions; logs `*-2cb7fb95.txt`). The full suite was stopped after 5 of 24 shards: shard 4 had 1 failure (`NamesFirstTest`, section 8) and 203 passed; shards 1–3 and 5 passed (logs `full-2cb7fb95-partial/`). The test was fixed in `6f3d4dee` and the full suite ran again from the start |
| `6f3d4dee` | The full suite was stopped during shard 6 of 24: shard 5 had 1 failure (`Ux15WorkTest`, section 8) and 138 passed; shards 1–4 passed (logs `full-6f3d4dee-partial/`). The test and one other with the same defect were fixed in `2c4799ef` |
| `2c4799ef` | Stopped during shard 1: a scan for the same defect found three more tests, fixed in `41b5ed58`; the full suite then ran again from the start |
| `7b7e1894` | Stopped during shard 1: a Guzzle advisory published that morning (S22) meant one more dependency update (`97fc821b`); the whole chain then ran again on `97fc821b` |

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
| Whole suite | `108b6e12` | 148 passed, 0 failed, 0 skipped (897 assertions, 37 min) |
| Whole suite | `9aad016c` | 148 passed, 0 failed, 0 skipped (899 assertions, 36 min) |
| Whole suite | `2cb7fb95` | 148 passed, 0 failed, 0 skipped (897 assertions, 34 min) |
| Whole suite | `97fc821b` | 148 passed, 0 failed, 0 skipped (899 assertions, 38 min) |
| Whole suite | `59fbb4b9` | 149 passed, 0 failed, 0 skipped (899 assertions, 34 min), 2026-12-17 19:26 → 20:01; log `focused/mariadb-rel-suite4.txt`. The 149th is `ColumnLimitsFixtureTest` (`92f1ad4e`): the column-limit fixture still matches MariaDB's schema |
| **Whole suite on the final code** | `db76ea56` | **149 passed, 0 failed, 0 skipped** (900 assertions, 33 min), 2026-12-18 00:12 → 00:45; log `focused/mariadb-rel-suite5.txt`. The same 149 tests as on `59fbb4b9`. The assertion count moves between runs because some race tests check the winner's side or the loser's, whichever happens |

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

## 5. MariaDB 10.11.20 staging rehearsal (commit `db76ea56`)

The release the way `deploy.sh` runs it, on a private MariaDB 10.11.20 server with fictional data only (runbook §7;
script `mariadb/staging.sh`, log `focused/mariadb-pass5.txt`):

| Step | Result |
|---|---|
| Production state: the production code installs and seeds a fresh schema, plus the fictional demo organisation | 515 tables, 41,290 rows |
| Release: `humiq:backup`, `migrate --force --isolated` (22 pending), `db:seed`, `humiq:sync-permissions`, the data step, demo top-up | All exit 0; all 22 migrations ran; no table lost rows |
| `humiq:audit:verify` | 2,529 tenant events and 137 platform events verified |
| `migrate:rollback --step=22` on the upgraded database (events written by the release) | **Refused, as it must be** (D60): "Not rolled back: 68 audit events have their organisation sealed into the hash"; the two migrations above it (the certificate-number widening and the letter-signing tables) had rolled back and `migrate` put them back; the chain still verifies |
| Fresh install of the release | Schema identical to the upgraded one (38 s) |
| `migrate:rollback --step=22` on the fresh install (no audit events), then re-apply | Schema after the rollback identical to production's; re-apply exit 0 |
| Restore the pre-release backup into an empty database | Checksum verified; 6 s; row counts identical to the production state |
| Migrate the restored copy | Schema identical to the upgraded one; audit chains verify (2,461 + 107) |
| `humiq:config:validate` | Only the staging copy's own settings flagged (11 errors, 3 warnings: http URL, root database user, array mailer, debug log level, no health token, open `.env`, seed password); MariaDB accepted |
| `humiq:readiness` | Not declared: 4 configuration checks failing (the staging copy's settings), statutory gate blocked (67 rules, 0 verified, 7 open notices), as expected for staging |

Run on `db76ea56` (2026-12-17 23:59 → 2026-12-18 00:04). Every step and figure was the same on `59fbb4b9` (19:12 → 19:18,
`focused/mariadb-pass4.txt`; fresh install 42 s, restore 24 s). The same steps passed on `97fc821b` (07:01 → 07:09, 21 migrations,
`focused/mariadb-pass3.txt`), and before that passed on `2cb7fb95` (finished 00:46, 40,711 rows; log
`focused/mariadb-pass3-2cb7fb95.txt`) and on `520eed09` (2026-12-16 23:40 → 23:44). Row counts differ between runs because the demo
organisation is generated afresh. On `91244880` the seed stopped (two rule pack source texts too long for
their column, fixed in `520eed09`, section 8). Passes on `9aad016c`, `a26e4d0d` and `9d84b08d`
(`focused/mariadb-pass2.txt`) gave the same results, except that on `9d84b08d` the rollback still
dropped the audit columns: the operations rehearsal that followed found the chain unverifiable, which led to D60.

## 6. Operations rehearsal on the staging copy (commit `db76ea56`)

Script `ops/ops-rehearsal.sh`, log `focused/ops-ops4.txt`, run on `db76ea56`, 2026-12-18 00:04 → 00:12; the same checks passed on
`59fbb4b9` (2026-12-17 19:18 → 19:26, `focused/ops-ops3.txt`), `97fc821b` (07:09 → 07:17, `focused/ops-ops2.txt`), `2cb7fb95` (00:46 → 00:55, `focused/ops-ops2-2cb7fb95.txt`) and `520eed09` (2026-12-16 23:44 → 23:52) (row 9b:
`focused/ops-ops2mail.txt`, on `a26e4d0d`). Mail went
to a local SMTP sink on the machine; nothing left it.

| # | Check | Result |
|---|---|---|
| 1 | `humiq:release:check --stage=before` with no backup | Exit 1: "Backup taken for this release" FAIL (no backup), as it must |
| 2 | `humiq:backup`, then `humiq:backup --verify` | Backup written; checksum verified (exit 0) |
| 3 | Release check again | Exit 0 |
| 4 | Audit: an event with `HUMIQ_AUDIT_CHAIN_KEY` set, `humiq:audit:anchor`, `humiq:audit:verify` | New event signed with the key of its own (`hmac1:872eb78c1589`); both chains anchored to a separate folder (`2026-12.jsonl`); verify exit 0 (2,530 + 137 events: older events keep their `APP_KEY`-derived key) |
| 5 | Release check `--mail-to=ops@staging.humiq.one` | Exit 0; the message arrived in the sink |
| 5b | Release check `--mail-to` a reserved address | Exit 1: "reserved address that is never mailed" (D61) |
| 6 | A notification e-mail through a real queue worker (`queue:work --memory=512 …`) | Recorded "sent" (delivery 169); the message arrived in the sink |
| 6b | A notification e-mail to a demo account (reserved domain) | Recorded "Not sent" with the reason, not retried (D62) |
| 7 | The mail server goes down | First attempt: the error is recorded and the delivery waits for a retry; after the retries: "failed" ("Connection refused") |
| 8 | `schedule:run` | Exit 0 |
| 9 | `humiq:release:check --stage=after` with worker and scheduler running | Exit 0: worker and scheduler heartbeats PASS, anchors written 7 minutes before (8 on `59fbb4b9`), no migration pending; the failed delivery of step 7 counted ("Notification deliveries failed in the last day" WARN 1) |
| 9b | The same check with the scheduler stopped (mail-only rerun on `a26e4d0d`, `focused/ops-ops2mail.txt`) | Exit 1: "Scheduler heartbeat" FAIL (last beat 586 s before) |
| 10 | `humiq:readiness` | Exit 1, "not declared": 3 configuration checks failing and 4 warnings, all the staging copy's own settings and its fictional demo accounts, and the statutory gate blocked (67 rules, 0 verified, 7 open notices), as expected for staging; production must pass it. On `97fc821b`: 65 rules (the two LWF corrections of `59fbb4b9` add two) |

## 7. Focused runs

Each change was run with its own tests and the tests of the code it touched before the full suite.

| Change | Run | Result |
|---|---|---|
| Asset register scope (D52 revised), audit organisation (D48 revised), release checks (D55), with the Assets, Audit, Operations, Security, Signup, Analytics, Architecture and platform suites | `closure3`, `closure4` | 456 passed, 3 failed (below), then 156 passed |
| Letters e-signature (D54) | `esign`, `esign-guards` | 36 passed; 73 passed (architecture, API sweep, every page opens, scheduled commands, wizards, inbox, billing) |
| Operations rehearsal fixes (D60–D62), with notifications, security fixes and grievance escalation | `closure5`, `closure6` | 54 passed; 221 passed (with the Architecture and Operations suites) |
| FPDI 2.6.11 (payslips, letters, e-sign, ticket attachments, file safety) | `fpdi` | 52 passed |
| Tenant-deletion deadlock retry (D63), with the offboarding suite; then the MariaDB race file three times | `offb`, `mariadb-rel-offb1..3` | 87 passed; 12 passed each time |
| Named-employee structures test with fixed names | `named` | 8 passed |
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
| Intake channels without RMS (`IntakeChannelsIndependenceTest`), with intake, integration, upcoming joiners and employee import | `intake-channels` | 113 passed (1,125 assertions) |
| RMS closure fixes D1 (re-sent links) and D3 (replay), with intake, integration, webhook operations, upcoming joiners, enterprise, outbound guards | `rmsclose-d1`, `rms-close-d2`, `rms-close-regress` | 10 passed (D1 test fails without the fix); 8 passed; 130 passed (1,419 assertions) |
| RecruitmentEdge D2 (read-back after a re-send) and G1 (hand-overs needing attention) | `HumiqHandoverTest` | 29 passed (223 assertions); D2 test fails without the fix |
| Statutory closure (EPF v4, TDS v5, PT AS v2), with `tests/Feature/Compliance` and `tests/Feature/Architecture` | `stat-final-a` | 380 passed (7,880 assertions) |
| The same, with `tests/Feature/Payroll`, `tests/Feature/Website` and the tax and declaration tests | `stat-final-b`, `stat-final-c` | 261 passed, 1 failed (intended change, section 8); the file again: 7 passed |
| Rule pack column limits, with the statutory closure and verification tests | `pack-limits` | 23 passed (299 assertions) |
| RecruitmentEdge final: `tests/Feature/Api`, `tests/Unit/Api` | `rms-final-api` (`dcadd96`), `rms-final2-api` (`b05ee80`) | 230 passed, 1 failed (a test defect, section 8); at `b05ee80`: **231 passed** (2,933 assertions) |
| RecruitmentEdge final: tenancy, joining, documents, portal, security, governance, hardening, audit | `rms-final-regression` (`dcadd96`), `rms-final2-regression` (`b05ee80`) | 485 passed; at `b05ee80`: **485 passed** (2,637 assertions) |
| HumIQ dependency security update (S21: Symfony 8.2.2, nette/php-generator 4.2.5), with `tests/Unit` and the Security, Notifications, Letters, Api, Website and Operations suites | `deps-update` | **344 passed** (3,558 assertions) |
| RecruitmentEdge whole suite after its dependency update (S21), in a clean worktree of `77875ed` | `rmswt-deps-full2` (the first run, `rmswt-deps-full`, before D4, D5 and the test changes: section 8) | **3,098 passed, 0 failed (51,264 assertions)** |
| Names-first test fix (`6f3d4dee`) | `names-first` | 13 passed (915 assertions) |
| Generated-name test fix (`2c4799ef`): copies of the two tests with the names forced to "May O'Kon" and "Ann O'Hara" (deleted after), then the two files | `apostrophe-unfixed`, `apostrophe-fixed`, `apostrophe-files` | Without the change both fail; with it both pass; the two files: 13 passed (378 assertions) |
| The same for the three found by the scan (`41b5ed58`): names forced to "Ravi O'Kon", "Asha O'Hara" and "O'Kon Pvt Ltd" | `apos2-unfixed`, `apos2-fixed`, `apos2-files` | Without the change all three fail; with it all pass; the three files: 28 passed (471 assertions) |
| Live journey between the two systems (level B), before the last updates: HumIQ `2cb7fb95`, RecruitmentEdge `77875ed`, real HTTP and workers | `~/.cache/humiq-rms-live3/evidence` | 16 of 16 steps and every failure case passed; no code changed |
| Compliance control room test after its fix (`7b7e1894`), with `ProductionGateTest` | `control-room` | 11 passed (33 assertions) |
| Tests that use September 2026 payroll, EPF or tax sections outside the Compliance, Payroll, Website and Architecture folders, not yet run in that pass (32 files) | `stat-scout` | 224 passed (4,925 assertions) |
| Guzzle 8.8.1 (S22): `tests/Unit` and every test of HTTP, webhooks and integrations (42 files) | `guzzle-881` | **318 passed** (8,083 assertions) |
| RecruitmentEdge on Guzzle 8.8.1 (`2b6b176`), whole suite | `rmswt-guzzle-full` | 3,097 passed, 1 failed (a test's clock, section 8) |
| RecruitmentEdge entitlement test fix (`0bec080`): copies with a one-second step between the two calls (deleted after), then the file | `rmswt-endproof-A`, `rmswt-endproof-B`, `rmswt-entitlement-file` | Old form fails, new form passes; the file: 11 passed (53 assertions) |
| **RecruitmentEdge whole suite on its final commit `0bec080`** | `rmswt-final-full` | **3,098 passed, 0 failed (51,264 assertions)** |
| **Live journey between the two systems (level B) on the final commits: HumIQ `97fc821b`, RecruitmentEdge `0bec080`**, real HTTP and workers | `~/.cache/humiq-rms-live4/evidence` | **16 of 16 steps and every failure case passed; no code changed; no 5xx on either side** |
| **Launch closure (2026-12-17 afternoon)**: external certificates, before and after the fix (`1d60dbbc`) | `extcert-before`, `extcert-after` | Before: 4 failed, 2 passed (the column-limit guard, then uncommitted, refused a 40-character number for the 32-character column, three times; recording a longer number failed); after: **6 passed** (51 assertions) |
| Column-limit guard (`92f1ad4e`) with the certificate tests; the fixture against MariaDB | `colguard`, `mariadb-colfixture` | 10 passed (66 assertions); 1 passed |
| Pre-joiner journey test written before the fix | `prejoiner` | 2 failed, 2 passed: My profile answered 403 (no Employee role), the menu listed closed areas; fixed in `9c4c7871` |
| New journey and statutory tests, written before their code | `journeys`, `journeys3` | 18 failed, 4 passed; then 7 failed, 249 passed with `tests/Feature/Compliance` (41 files): the audit-time and letter tests before their fixes, and two compliance tests whose figures the statutory change moves (section 8) |
| After the fixes: audit times, letters, verification, pre-boarding, intelligence | `fix1` | 3 failed, 24 passed (a test called an action object instead of its name; the invitation test, section 8) |
| The closure's tests with intake, letters, audit, compliance, theme and the screens that build the menu (30 files) | `fix3` | 2 failed, **245 passed** (3,865 assertions): two test defects (section 8) |
| The two files again | `fix4`, `fix5` | Letters 3 passed, invitation 1 failed; then the invitation file **4 passed** (52 assertions) |
| MariaDB concurrency suite on `59fbb4b9` | `mariadb-rel-suite4` | 149 passed, 0 failed, 0 skipped (899 assertions), section 3 |
| The service desk scale test alone on `59fbb4b9`, three times (it failed in the full suite) | `sdscale-1` … `sdscale-3` | 1 passed each time; the API read 9 and 9 queries |
| The new window test against the old gate (D71) | `shadow-oldcode` | 1 failed, as it must: "Failed asserting that 1 is identical to 2" |
| `tests/Feature/Entitlements`, the scale test and `SubscriptionEntitlementTest` on the new gate | `shadow-fix` | **81 passed** (854 assertions) |
| **MariaDB concurrency suite on the final code `db76ea56`** | `mariadb-rel-suite5` | **149 passed, 0 failed, 0 skipped** (900 assertions), section 3 |
| **RecruitmentEdge whole suite on its final commit `a4b9333`** | `rmswt-final2-full` | **3,098 passed, 0 failed, 0 skipped** (51,264 assertions), 24 min |
| **Live journey between the two systems (level B): HumIQ `59fbb4b9`, RecruitmentEdge `a4b9333`** (HumIQ's final `db76ea56` changes only the observation window, D71), real HTTP, workers and HumIQ's retry scheduler | `~/.cache/humiq-rms-live5/evidence` | **83 checks passed, 0 failed: the 16 steps and every failure case; no code changed; no 5xx on either side** (two earlier attempts stopped on the harness's shared SQLite file, section 8) |
| **Three hands-on journeys on `59fbb4b9`**, in Chromium driven by Playwright, on a fresh fictional demo on MariaDB | `~/.cache/humiq-hcm-2026-12-14/demo/evidence` | **57 of 57 checks passed**: external certificate 13, pre-joiner 21 + 7, Appointment letter 16 (one earlier certificate attempt timed out waiting for a button while another suite ran; rerun passed) |
| Code style on the final code | `vendor/bin/pint --test` (whole repository, HumIQ `db76ea56`; RecruitmentEdge `a4b9333`) | Passed (RecruitmentEdge after `a4b9333`) |
| Front end | `npm ci`, `npm run build` | Passed; `npm audit` 0 vulnerabilities (HumIQ; RecruitmentEdge after its lock fix; both again on the final commits) |
| Code style | `pint --test` on the 78 changed PHP files (acceptance closure) | Passed |

## 8. Failures found and fixed on the way

| Found by | Failure | Cause | Fix |
|---|---|---|---|
| Hands-on journey 1 on `92f1ad4e` (launch closure) | A 43-character external credential number was refused, and a revoked certificate could still be verified | The column held 32 characters (SQLite does not enforce lengths, so no test saw it); verification did not check the status | `1d60dbbc` (S23); the column-limit guard (`92f1ad4e`, D67) now holds every test insert to MariaDB's limits |
| Hands-on journey 2 on `92f1ad4e` | The invited pre-joiner got 403 on My profile, and the menu listed areas closed to them | The invitation gave no role; the menu did not apply the pre-boarding page limit | `9c4c7871` (D69) |
| Hands-on journeys 2 and 3 | Audit times without a zone (UTC shown as local); names in the Upcoming joiners table one letter per line; Approve offered to the letter's requester | Display defects; the letter service already refused the requester | `335c792a` (D70, S25), `7ac6b606`, `e46054db` (S24) |
| `journeys3` | `ComplianceReportCalculationTest` (bonus version refused while a parameter is not confirmed) and `RuleVerificationTest` (count of evidence submissions) | Intended change: `59fbb4b9` gives BONUS v2 its gazette (every parameter now confirmed) and adds two LWF corrections | The refusal is shown on LWF Punjab v2, whose amounts the 2025 Bill may change; the count includes the new submissions; both with the reason in a comment |
| Full suite on `59fbb4b9` (shard 12) | `ServiceDeskScaleTest` (the API read 11 queries at 150 requests, 9 at 15) | The entitlement observation's write gate counted its ten-minute window on the wall clock while the test froze the application's; the wall clock passed 22:10:00 between the two measurements, so the two observations were written again (section 2). Not a scaling fault; invisible in production | The gate follows `now()` (D71, `db76ea56`); a new `ShadowModeTest` test fails on the old gate |
| `fix1` | `AppointmentLetterJourneyTest` (TypeError) | The test passed an action object where Filament's test helper takes the action's name | The test passes the name |
| `fix3` | `AppointmentLetterJourneyTest` (MultipleRecordsFoundException) | Every audited model writes its field changes, and the letter service writes a named event too: two CREATE rows (K19) | The test picks the named one (it carries the template) |
| `fix3`, `fix4` | `PreboardingAccessTest` (invitation, 302 instead of 200) | The test signed the joiner in without choosing a password (unverified e-mail, temporary password), then reused the session that the password change ends (session epoch, as designed) | The test chooses the password through `TemporaryPasswords::replace` and signs in again with a new session |
| Live journey, first final attempt (`59fbb4b9`, `0bec080`) | One inbound event stayed "retrying"; later steps waited on it | The rehearsal's shared SQLite file was locked for a moment ("database is locked"); HumIQ kept the event for retry as designed, but the harness ran no scheduler, so the retry never ran. Production uses MariaDB and a scheduler | Harness: HumIQ's `humiq:integrations:process` runs every minute, as `routes/console.php` schedules it |
| Live journey, second final attempt | 82 passed, 1 failed: a harness read of D's state came back empty | The harness's own `sqlite3` read hit the same lock; HumIQ's audit trail shows D's employee pre-boarding at that moment | Harness reads wait up to 5 s for a lock; third attempt 83 passed |
| RecruitmentEdge `pint --test` | One comment `//testing` in the base Controller (since `7cbc668`) | Style only; RecruitmentEdge's CI style job failed on it | `a4b9333` |
| Operations rehearsal (`ops1`) | The release check printed PASS for a test e-mail to `ops@….example`; nothing arrived | Production's `SuppressUndeliverableMail` takes reserved addresses off every message; the check ignored that nothing was sent | Reserved addresses refused; a message that never reached the transport fails the check (D61) |
| Operations rehearsal (`ops1`) | `humiq:audit:verify` reported the chain broken at the first event the release wrote | The staging rollback (`--step=21`) dropped `hash_scheme` and the organisation columns of events already written | The two audit migrations refuse to roll back once events depend on their columns (D60); runbook §5 rewritten |
| Operations rehearsal (`ops1`) | Notification e-mail to a demo account on production recorded as sent | The same suppression; the delivery log did not know | Recorded "Not sent" with the reason (D62) |
| Operations rehearsal (`ops1`) | The queue worker stopped after every job ("Memory limit exceeded") | The rehearsal started it without the documented `--memory=512` | Rehearsal corrected; runbook §1 states the flags |
| MariaDB concurrency suite | 6 tests (section 3) | MariaDB deadlocks where MySQL waits; two MySQL-only test readings | D57, D59; tests made engine-aware |
| MariaDB concurrency suite on `a26e4d0d` | `OffboardingConcurrencyTest` 6 | The deletion worker's claim lost a deadlock to a racing cancel (section 3) | D63 |
| `closure3` | `ArchitectureTest` (tenant bypass allow-list) | Two new classes bypass the tenant scope on purpose (`AuditOrganisation`, `ReleaseChecks`) | Added to the allow-list with the reason |
| `closure3` | `NoHardcodedStatutoryFiguresTest` | A queue `$timeout = 1800` read as a statutory figure | Queue settings are left out of the scan |
| `closure3` | `OperationsHardeningTest` | The new hourly `humiq:letters:esign-expire` was not in the operations inventory | Row added to `docs/operations/queue-and-scheduler.md` |
| Full suite on `108b6e12` | `NamedEmployeeStructuresTest` (1 test) | A generated name with an apostrophe appears JSON-escaped in the page source; the test's text match missed it. The page is right | The test uses fixed names (`9aad016c`) |
| `composer audit` (closure) | 2 medium advisories in `setasign/fpdi` 2.6.10, published 2026-12-08 | — | Updated to 2.6.11 |
| RMS live rehearsal | RMS showed a hand-over as pending for up to a day after HumIQ's employee events arrived | RMS read the hand-over back only once a day | RecruitmentEdge `3735b6d`: read back at once |
| RMS live rehearsal | A document link that had changed answered with a vague error | HumIQ did not tell 410 from 403/404 | Message per status |
| MariaDB staging rehearsal on `91244880` | Seeding stopped: "Data too long for column 'source'" | EPF v4's and TDS v5's source texts (275 and 292 characters) exceeded the 255-character column; SQLite does not enforce lengths, so every test passed. `deploy.sh`'s seeding would have stopped on production | Texts shortened, citations kept; `RulePackColumnLimitsTest` checks every pack and notice field against its column (`520eed09`) |
| RecruitmentEdge API run at `dcadd96` | `HumiqConnectionTest` ("salary slips, bank details … never handed over") | The test compared the documents sent with transfer rows read without an order; SQLite returned them in an index's order. The product orders by id | The test reads in id order (`b05ee80`) |
| Dependency audit (2026-12-16 night) | `composer audit`: HumIQ 34 advisories (8 high), RecruitmentEdge 130 (19 high); RecruitmentEdge `npm audit` 5 (2 critical) | Published 2026-12-10 → 16, after the earlier audits | Patch and minor updates within the existing constraints: HumIQ `2cb7fb95`, RecruitmentEdge `77875ed` (S21); every suite ran again on them |
| RecruitmentEdge whole suite after its dependency update (`rmswt-deps-full`) | 8 failed, 3,090 passed | 1 was already failing at `b05ee80` (shown by the same files on a `b05ee80` worktree with the old packages: 55 passed, 1 failed): the read-back job lacked the backoff and `failed()` the queue contract requires (D5). 1 was a product defect from Filament 5.12: a wrong MFA code at sign-in ended in a server error (D4). 6 were tests reading framework internals that changed: notices moved from the session to a cache mailbox, lazy placeholders accept only their own load, the bell lists notifications only while open, the MFA limiter key was renamed | D4 and D5 fixed in RecruitmentEdge; the 6 tests read the new mechanisms with unchanged assertions; the 7 files: 56 passed |
| Full suite on `2cb7fb95` (shard 4) | `NamesFirstTest` ("every upload column asks for a name, not a code") | The attendance upload's column "Employee name (checked against the code)" (`1e3d1c50`, the owner's decision of 2026-12-16) asks for a name and explains in brackets how it is checked; the test read any mention of "code" as asking for a code. The upload is right | The test reads a name column's heading only; "Department (code)" still fails it (`6f3d4dee`) |
| Full suite on `6f3d4dee` (shard 5) | `Ux15WorkTest` ("puts the next decision first, with its person") | The generated name "May O'Kon": the page prints the apostrophe escaped (`&#039;`), as it must; the test looked for it unescaped. A scan of every test that compares a generated name with escaped output found four more: `AdvanceDeskTest` (requester's name), `LeaveFormsTest` (team-away list), `RecognitionBadgesTest` (HTML letter body), `LetterStudioTest` (Word header, `&apos;`). The output is right | Each compares the escaped name (`2c4799ef`, `41b5ed58`); proved with forced apostrophe names |
| Full suite on `41b5ed58` (shard 10) | `ComplianceControlRoomTest` (the production gate for the September 2026 EPF return) | It expected "evidence complete" to fail. September 2026 is now filed on EPF v4 (D64), which was given stored official evidence for every parameter on purpose; the gate stays closed on the unverified rule, records and layout. The tests run after the statutory closure had not included `tests/Feature/Admin` | The expectation follows EPF v4; `ProductionGateTest` keeps the evidence gap (August, EPF v3) (`7b7e1894`) |
| Dependency audit, 2026-12-17 morning | `composer audit`: 1 high advisory in Guzzle < 8.8.1 (GHSA-jxpx-53gf-mvvw), published 00:48 UTC that day, in both repositories | On CLI application servers a request's `Proxy` header became Guzzle's proxy; both systems run on PHP-FPM, so neither was reachable (S22) | Guzzle 8.8.1: HumIQ `97fc821b`, RecruitmentEdge `2b6b176` |
| RecruitmentEdge whole suite on `2b6b176` | `EntitlementEvaluationTest` ("a whole set applied again … writes no new override") | The test built the override end twice with `now()->addMonth()`; ends are compared to the second, so a clock tick between the two calls made the second call a change. The product is right | One end for both calls (`0bec080`); proved with a one-second step |
| RecruitmentEdge live journey | A document whose link expired stayed failed after RMS re-sent the hand-over with fresh links (D1) | HumIQ skipped a file it already knew, whatever its state | A failed or unused file takes the re-sent event's fresh link (`1f58eb3e`) |
| RecruitmentEdge live journey | RMS showed "Sent to HumIQ" for a re-sent hand-over until its next daily read (D2) | No read-back after a re-send | Read back 30 s after delivery (RecruitmentEdge `dcadd96`) |
| RecruitmentEdge live journey | A replay from a list went back to pending without its audit entry (D3, S20) | The endpoint was loaded lazily after the reset; strict mode refused it | Loaded before anything changes (`1f58eb3e`) |
| `stat-final-b` | `StructureFormulasTest` (breakup preview equals payroll) | Intended change: September 2026 PF is now split (D64), so payroll (₹2,281) is below the one-version preview (₹2,830) | The test compares on October 2026, a whole month on EPF v4, and a new check asserts the September split |
| Statutory closure | Version-pinned tests (`ComplianceRulesByLawTest`, `LocationBasedApplicabilityTest`, `ProductionGateTest`, `RuleVerificationTest`, `StatutoryEvidence*`, `StatutoryP1RemediationTest`, `Payroll/StatutoryTest`, `Website/StatutoryCalculatorsTest`), September figures (`EpfReturnTest`, `StatutoryUpdatesTest`), `TaxStatutoryTest` | The versions in force are now EPF v4 and TDS v5; September is split; home-loan interest counts; the 2026-27 form is Form No. 124 | Each updated with the reason in a comment, after checking the rule; a pre-existing assertion that a comment had swallowed in `StatutoryUpdatesTest` restored |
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

- Full suite on the final code: none skipped, incomplete or risky (4,183 test cases in the JUnit files, no skip element).
- MariaDB concurrency suite: none skipped (the workbook database was set).
- MySQL 8.4 suite (2026-12-15): 3 skipped in the whole-suite run because they need their own database; run separately
  and passed (section 3). Nothing is reported as passed that did not run.

## 10. Not tested here

- The production server itself (its MariaDB, TLS, mail server, storage, workers): the runbook's release checks cover
  them there.
- Load tests and third-party penetration tests. There is no automated browser suite in CI; the three hands-on
  journeys ran in a real browser on a local demo (section 7).
- Live HTTP between separate staging or production hosts (RMS ↔ HumIQ, level C / D): no staging servers exist. The
  whole journey and every failure case ran between two running systems on one machine (level B,
  [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md)).
- An external e-signature provider (Aadhaar eSign, digital certificates): none was contracted (K6).
