# HumIQ — test report

Status: 2026-12-15. Branch `feature/dec_14_feature`, code at commit `6647ad76`: the full suite ran on `803c3582`, and
the one fix after it was re-run. Every number below is copied from a run log; the logs are kept outside the repository
in `~/.cache/humiq-hcm-2026-12-14/` (`full/shard-*.txt`, `focused/*.txt`).

## 1. How the tests run

| Suite | Database | Why |
|---|---|---|
| Unit + Feature (Pest) | SQLite in memory | `tests/TestCase.php` refuses any other default connection and any cached config, so a test can never wipe a real database. An attempt to run feature tests against MySQL was refused by this guard for all 609 tests before any ran |
| Concurrency (`tests/MySql`) | MySQL 8.4.13, a private server on 127.0.0.1:3308 (database `humiq_concurrency`) | Row locks, deadlocks, unique races and transactions need the real engine; the tests fork processes (pcntl) |
| Workbook volume (`tests/MySql/WorkbookMySqlTest.php`) | Same server, database `humiq_workbook` | Master workbooks at volume on MySQL |
| Migration replay | MySQL 8.4.13 (`humiq_migrate`) and an SQLite file | Fresh install, seeding twice, rollback and re-apply of this release's migrations, full reset (MySQL), schema comparison |
| RecruitmentEdge (RMS) | SQLite in memory; its migration replayed on MySQL 8.4.13 (`rms_migrate`) | See [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md) |

The test environment sends no mail, calls no external service (HTTP is faked) and uses fake storage. Outside
production, lazy loading of relations is an error (`Model::shouldBeStrict`), so every tested path is also free of
lazy-load N+1 queries.

## 2. Full suite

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

## 3. MySQL concurrency suite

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

## 4. Migration replay

| Step | MySQL 8.4.13 | SQLite |
|---|---|---|
| Fresh install (296 migrations) | Passed (113 s) | Passed |
| Production seed, twice | Passed; row counts per table identical after another seed | Passed |
| Roll back this release's 19 migrations (`--step=19`), exactly those 19 | Passed | Passed |
| Re-apply them | Passed; schema identical to the fresh install | Passed |
| Reset all 296 migrations | Passed (after fixing two older `down()` methods, section 6) | Not run: 70 older migrations drop foreign keys by name, which Laravel's SQLite driver cannot |
| Migrate again, seed | Passed; schema identical to the fresh install | Fresh install again, passed |
| Pending after replay | 0 | 0 |

Not run on MariaDB, production's engine (K31).

## 5. Focused runs

Each change was run with its own tests and the tests of the code it touched before the full suite. Final runs:

| Change | Run | Result |
|---|---|---|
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

## 6. Failures found and fixed on the way

| Found by | Failure | Cause | Fix |
|---|---|---|---|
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

## 7. Skipped tests

- Full suite: none skipped.
- MySQL suite: 3 skipped in the whole-suite run, because they need their own database (`HUMIQ_MYSQL_WORKBOOK_DB`); run
  separately with it set and passed (section 3). Nothing is reported as passed that did not run.

## 8. Not tested here

- MariaDB (production's engine): migrations and queries were not run on it.
- Browser end-to-end tests, load tests, third-party penetration tests.
- Live HTTP between two running systems (RMS ↔ HumIQ); both sides are tested against the same committed fixtures.
