# HumIQ — launch review pack

Status: 2026-12-19, after the launch closure ([HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md)) and the owner's push. For the owner and anyone reviewing HumIQ before launch. It answers one question, "is HumIQ ready
for launch?". It gives the go/no-go sheet, cross-checks every roadmap milestone against its commits and tests, and says
how to verify each claim yourself, on the code, in the app and on the production server.

Code on GitHub, tested on 2026-12-19: HumIQ **`8682cefb`** on all four branches (the closure's `db76ea56` and five later
commits) and RecruitmentEdge **`ab1da7e`** on `production` (contract 1.1 included). Results: closure report [section K](HUMIQ_LAUNCH_CLOSURE_REPORT.md#k-update-2026-12-19-the-pushed-version).

## 1. The answer

**HumIQ is not yet completely ready for launch.** The software is.

- **Ready:** the agreed scope (modules A–O and the product-wide requirements) is built and tested on the final code:
  - 4,225 tests passed, 0 failed, 0 skipped;
  - 149 concurrency tests on MariaDB 10.11, production's database engine;
  - the release rehearsed on a production-like copy;
  - three hands-on journeys in a browser, 57 of 57 checks;
  - the RecruitmentEdge journey between two running systems, 83 of 83 checks;
  - no open critical or high security finding;
  - dependency audits clean.
- **Not ready yet:** the production steps in section 2 (gates G6–G11) are not done or not verified. Nobody here has access to the production server.
- **Not part of HumIQ's launch:** the RecruitmentEdge connection. It is optional per organisation; HumIQ's hire form,
  bulk upload and API work without it.

When gates G6–G11 pass, HumIQ is ready for a **controlled launch**. "Controlled" means three things:
- organisations that run India payroll wait for the statutory verification (G13) before their first payroll is
  finalised; HumIQ enforces this itself;
- a load test (G14) comes before the first large organisation;
- a penetration test (G15) comes before a broad public launch.

## 2. Go / no-go sheet

**B** = blocks launch · **U** = needed before a specific use · **R** = recommended before a broad launch.

| # | Gate | Kind | State on 2026-12-19 | How to check | Who |
|---|---|---|---|---|---|
| G1 | Final code on GitHub | B | **Pass.** All four branches hold `8682cefb` (pushed by the owner) | `git ls-remote origin production` | Done |
| G2 | Automated tests on the final code | B | **Pass.** Full suite 4,225 passed, 0 failed, 0 skipped (72,883 assertions) on `8682cefb` | Section 6; closure report section K | Done |
| G3 | Production's database engine | B | **Pass** on a private MariaDB 10.11.20 copy: release (23 migrations), rollback guard, backup, restore, operations checks, 149 concurrency tests | [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §3, §5, §6 | Done |
| G4 | Dependency advisories | B | **Pass** on 2026-12-19: `composer audit` none, `npm audit` 0, in both repositories | Re-run both on release day (new advisories appeared daily this week) | Operator |
| G5 | Security findings | B | **Pass.** S1–S25 fixed or built closed; S12 (CSP covers framing only) accepted as low | [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md) | Done |
| G6 | Production runs the final code | B | **Not verified.** `origin/production` is `8682cefb`; whether the server was deployed from it cannot be seen from here | Run `deploy.sh` on the server; its last step must print "OK: … serves release …" | Operator |
| G7 | Audit key and anchors | B | **Not verified.** `HUMIQ_AUDIT_CHAIN_KEY` from a secret store; `HUMIQ_AUDIT_ANCHOR_DISK` on storage the application cannot rewrite | `php artisan humiq:release:check --stage=before` | Operator |
| G8 | Mail | B | **Failing when last tried.** The SMTP credentials were rejected locally and on production in December 2026 (K41) | `humiq:release:check --stage=before --mail-to=<operations mailbox>` exits 0 **and** the message arrives | Owner + operator |
| G9 | Queue worker and scheduler | B | **Not verified.** Production had no queue worker running in December | A worker with `--memory=512` under a supervisor; cron runs `schedule:run` every minute; `humiq:release:check --stage=after` shows both heartbeats | Operator |
| G10 | Verified backup | B | **Not done** | `php artisan humiq:backup`, then `humiq:backup --verify=<dump file>`; within 12 hours of the release; copied off the host (K40) | Operator |
| G11 | Production settings | B | **Not run on production** | `humiq:config:validate --as-production` with no errors; `humiq:readiness` reviewed; `humiq:audit:verify` exit 0 | Operator |
| G12 | Seven regulatory notices | U | Open by design until an administrator resolves them; each maps to EPF v4 or TDS v5 | Compliance → Regulatory notices; runbook §2.6 | Platform administrator, after the release |
| G13 | India statutory verification (M14) | U | **Not done.** The rule versions are in force but unverified; HumIQ refuses to finalise a payroll that uses an unverified version | Rule verification page, following [the worksheet](../compliance/india-statutory-verification-worksheet-2026-12.md) | A second platform administrator, before the first India payroll |
| G14 | Load test | R | Not done (K33) | On staging, at the size of the first large organisation | Owner |
| G15 | Penetration test | R | Not done (K33) | Third party | Owner |
| G16 | RecruitmentEdge formal hand-over | U | Proved between two running systems on one machine (level B); not on staging (level C) | [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md); runbook §8 | Owner, before an organisation switches to it |

**Launch decision:** go when G1–G11 pass (the launch closure report, section I, gives each decision separately). G12 follows the release, G13 comes before the first India payroll, and G14–G16
follow the plan above.

## 3. Roadmap cross-check

The plan of record is [HUMIQ_MASTER_ROADMAP.md](HUMIQ_MASTER_ROADMAP.md). The "Tests" column gives the tests each
milestone added and how many passed in the final full suite on `db76ea56`. Decisions (D…) are in
[decision-log.md](../hcm-programme/decision-log.md); D30–D35 are unused, as the log records.

| M | Scope | Status | Commits | Decisions | Tests (passed on `db76ea56`) | See it in the app |
|---|---|---|---|---|---|---|
| M0 | Audit, capability matrix, decision log; suite loads again | Done | `15a7ab62` | D1–D5 | The whole suite loads and runs (4,183) | — |
| M1 | One joining rule for every intake channel | Done | `15a7ab62`, `1f58eb3e` | D1, D2, D5 | `JoiningReadinessTest` 12, `IntakeChannelsIndependenceTest` 3 | Journey J1, J2 |
| M2 | Formal RecruitmentEdge hand-over, HumIQ side (contract 1.1) | Done | `15a7ab62`, `803c3582`, `1f58eb3e` | D3–D5 | `RecruitmentFormalHandOverTest` 10, `RmsContractFixturesTest` 4 | J13 |
| M3 | Security fixes S1–S5 | Done | `15a7ab62` | D14–D17 | `ProgrammeSecurityFixesTest` 5 | API keys |
| M4 | Intake follow-ups; automatic joining-approval start | Done | `15a7ab62`, `07665cef` | D24 | `JoiningApprovalStartTest` 3 | Report library |
| M5 | Half-day holidays; notice buy-out and waiver | Done | `07665cef` | D20 | `HalfDayHolidayTest` 5, `NoticeBuyoutTest` 6, `FnfStatementTest` 3 | J9 |
| M6 | Operability: errors, failed jobs, heartbeats, keyed audit chain, API deprecation, backups | Done | `07665cef`, `6647ad76` | D22, D25, D26 | `ErrorTrackingTest` 9, `FailedJobsScreenTest` 5, `KeyedAuditChainTest` 6, `ApiDeprecationTest` 3, `DatabaseBackupTest` 3 | J11, J12 |
| M7 | Manager self-service: promotion, transfer and manager change, with approval | Done | `07665cef` | — | `EmploymentChangeRequestsTest` 7 | J8 |
| M8 | Documents governance: restricted types, retention, legal holds | Done | `07665cef` | — | `RestrictedDocumentTypesTest` 10, `DocumentRetentionTest` 8 | J7 |
| M9 | Hourly leave; per-employee payment reconciliation (weekly pay deferred) | Done | `96aa8dc0`, `acb266f2` | D27, D36–D47 | `HourlyLeaveTest` 7, `PaymentReconciliationTest` 11 | J4 |
| M10 | Talent and service depth | Done | `07665cef` | — | `InternalMobilityTest` 5, `SkillMatrixTest` 3, `AssetLiabilityTest` 7, `GrievanceEscalationTest` 9, `GrievanceHistoryTest` 5, `ContractExtensionsTest` 7, `OnboardingItAccessTest` 4, `AlumniFeedbackTest` 3, `TeamAttendanceRegisterTest` 4, `ServiceAnalyticsSlaTest` 3 | Internal openings, Skill matrix, Asset desk, Alumni feedback, Team attendance |
| M10a | Go-live review fixes | Done | `9a209464` | D28, D29, D48–D51 | `DepartmentHeadApproverTest` 3, `AssetReportsTest` 3, `LeaveNotificationRulesTest` 2, `ConfirmationLetterTest` 3, `ReviewHistoryTest` 1 | J10 |
| M11 | Pre-boarding sign-in | Done | `07665cef`, `9c4c7871` | D21, D69 | `PreboardingAccessTest` 4, `PreJoinerProfileJourneyTest` 4 | J3 |
| M12 | RecruitmentEdge side of contract 1.1 | Done (levels A, B) | RecruitmentEdge `92c55d0` … `a4b9333` | — | RecruitmentEdge whole suite 3,098 passed on `a4b9333` | J13 |
| M13 | Verification: full suite, concurrency suite, migration replay | Done | `57d29c22` | — | Section 6 | — |
| M14 | India statutory verification by a second administrator | **Owner action** | — | — | `StatutoryClosureTest` 15 proves the corrected versions | G13 |
| M15 | Production release | **Owner / operator action** | — | — | — | G6–G11 |
| M16 | Acceptance closure | Done | `aaf69e5b`, `9d84b08d`, `b609e1de`, `a26e4d0d`, `108b6e12` | D52–D63 | `AssetAccessScopeTest` 10, `AuditOrganisationSnapshotTest` 4, `LetterSigningTest` 10, `ExternalSigningDriverTest` 4, `ReleaseCheckTest` 5, `NoHardcodedStatutoryFiguresTest` 2, `AuditMigrationRollbackGuardTest` 1, `ReservedAddressDeliveryTest` 2 | J6, J10, J11 |
| M17 | RecruitmentEdge readiness closure; statutory fixes; dependency updates | Done (levels A, B) | `1f58eb3e`, `91244880`, `520eed09`, `2cb7fb95`, `97fc821b` | D64–D66 | `StatutoryClosureTest` (11 of its 15), `RulePackColumnLimitsTest` 2, `IntakeChannelsIndependenceTest` 3; live journey 16 of 16 | J5, J13 |
| M19 | Launch closure: hands-on journeys, the defects they found, statutory dates from gazettes, column limits in tests | Done | `b67bef84`, `1d60dbbc`, `92f1ad4e`, `9c4c7871`, `e46054db`, `335c792a`, `7ac6b606`, `59fbb4b9`, `db76ea56`; RecruitmentEdge `a4b9333` | D67–D71 | `ExternalCertificatesTest` 6, `ColumnLimitsTest` 4, `PreJoinerProfileJourneyTest` 4, `AppointmentLetterJourneyTest` 3, `AuditTimesOnViewerClockTest` 3, `ThemeWrappingTest` 1, `StatutoryClosureTest` (4 of its 15), `ShadowModeTest` (1 of its 9), `ColumnLimitsFixtureTest` 1 (MariaDB); journeys 57 of 57; live journey 83 of 83 | J3, J14 |
| M20 | After the closure: leave balance sheets and opening balances, payroll-month calendar, employee status upload, hand-over 1.2 | Done | `ad722bb6`, `7877eda9`, `4f291199`, `6c3fa5c3`, `8682cefb` | — | `LeaveBalanceSheetUploadTest`, `OpeningLeaveBalanceUploadTest`, `SetOpeningBalancesTest`, `AccrualRoundingTest`, `EmployeeStatusUploadTest`, `RecruitmentMastersTest` | Leave balances; attendance calendar; Data import |
| M18 | RecruitmentEdge staging rehearsal and switch-on | **Owner / operator action** | — | — | — | G16 |

Commits by others on the same branch are part of the final code and were tested with it (none since `97fc821b`). They are `51ac33b3`,
`eaf32fcd`, `39c459ca` and `1e3d1c50` (upload approvals, attendance upload undo, upload workflows), and the owner's
document commits `07665cef`, `aaf69e5b`, `bb5838d4`, `50f44373` and `43de6c15`.

The integration reports number their own defects D1–D5 (for example "D1: a document whose link had expired"). These
are not decision-log entries D1–D5.

## 4. Scope cross-check

[HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md) maps the scope to 288 rows: 271 scope bullets plus 17 requirement
rows. Each row names its code and its tests.

| Status | Rows | Which |
|---|---|---|
| Complete and verified | 282 | All modules A–O and the product-wide requirements |
| Partially implemented | 2 | A-04 plans observed, not enforced (by design); G-07 monthly pay periods only (D27) |
| Blocked by an external dependency | 1 | PW-NTF-13 SMS, WhatsApp and push need a paid provider |
| Requires authorised production action | 3 | G-12, G-22, G-23: statutory verification (G13) |
| Implemented but not verified, or not implemented | 0 | — |

**Mechanical check, run on 2026-12-18 against `db76ea56` and the final full-suite results:**
- all 288 rows cite at least one test;
- the 266 test files they cite all exist, ran and passed: no failure, error or skip;
- the 270 classes they cite as code evidence are all declared in the code.

To repeat it, see section 7.5. It fails and names the row when a cited test is missing, did not run or did not pass.

The three parts of complete rows that no test proved before the launch closure (external learning certificates, a
pre-joiner editing their own profile, the default Appointment letter) now have tests, and each was also done by hand
(J14).

## 5. Hands-on review in the app

Use a staging copy or the fictional Demo Group, never real employee data. Screen names are as the menu shows them.
Each journey names the automated test that proves the same behaviour.

| # | Journey | What to do | What must happen | Proven by |
|---|---|---|---|---|
| J1 | One joining rule | Add a joiner with the hire form. In Setup ("What do you want to configure?", search "joining"), require verified documents. Open the joiner under **Upcoming joiners** and choose **Mark as joined** | The joiner is an upcoming joiner, not an employee. Mark as joined is refused with the unmet items until HR verifies the documents (the person who uploaded a document cannot verify it); then it succeeds | `JoiningReadinessTest` |
| J2 | Bulk upload, same rule | **Data import** → employees, with a future joining date | Rows become upcoming joiners under the same rule; a direct hire on or after the joining day is exempt and the exemption is recorded | `IntakeChannelsIndependenceTest` |
| J3 | Pre-boarding sign-in | Invite the joiner; sign in as them | They see **My joining**, a menu of Home and My work, and **My profile**; nothing confidential | `PreboardingAccessTest` |
| J4 | Leave, attendance and pay | An hourly leave type (unit Hours) → **Leave requests** → **Run attendance** → **Run payroll** (checklist, publish) → **My payslips** → **Payments and reconciliation** | Hours flow into the balance; the run publishes; each payment line reconciles or is flagged | `HourlyLeaveTest`, `PaymentReconciliationTest` |
| J5 | Statutory gate | **Compliance rules**, **Rule verification**, **Regulatory notices**; try to finalise an India payroll | India versions show unverified; finalising with an unverified version is refused; seven notices are open; September 2026 PF splits at the 17th | `StatutoryClosureTest`, `ComplianceControlRoomTest` |
| J6 | Letters with e-signature | **Letter templates** → issue a letter → the employee opens **Sign letter** | The signed letter carries an evidence certificate; the signing is audited | `LetterSigningTest` |
| J7 | Restricted documents | Give a user document rights without the restricted right; open a medical document type | They cannot see it or its notifications; **Retention policies** show per-type retention and legal holds | `RestrictedDocumentTypesTest`, `DocumentRetentionTest` |
| J8 | Manager requests | As a manager, **Team HR requests** → a transfer or promotion → approve in **Inbox** | Approval runs through the workflow; a promotion goes through the promotion action; letters are drafted only if switched on | `EmploymentChangeRequestsTest` |
| J9 | Exit | **Offboarding** → notice buy-out or waiver → final settlement | The buy-out amount appears in the final settlement | `NoticeBuyoutTest`, `FnfStatementTest` |
| J10 | Access scope | Sign in as a location-scoped user; open **Asset desk** and asset reports | Only their location's assets and rows | `AssetAccessScopeTest`, `AssetReportsTest` |
| J11 | Audit | Change a record; open the **Platform audit trail**; run `php artisan humiq:audit:verify` | The event shows who, what, and the company, department and location at the time; verification exits 0 | `KeyedAuditChainTest`, `AuditOrganisationSnapshotTest` |
| J12 | Operations | **Failed jobs**, **Errors**, **Platform readiness** | Failed jobs are listed; a platform operator can retry or forget them, with a reason, audited. Readiness lists what production still needs | `FailedJobsScreenTest`, `ErrorTrackingTest` |
| J13 | RecruitmentEdge (staging only) | **Connect a recruitment system**, then the staging procedure | All 16 steps of [the procedure](HUMIQ_RMS_STAGING_REHEARSAL.md) pass on two separate servers | `RecruitmentFormalHandOverTest`; live journey (level B) |
| J14 | The three closure journeys | Record and verify an external learning certificate, then revoke another; a pre-joiner edits the sections HR opened (one change applies at once, one waits for HR); generate, approve, issue and download the default Appointment letter | Each works, the audit trail shows who and when (with the zone), other people and the other organisation are kept out. Done on `59fbb4b9`: 57 of 57 checks (closure report A.2) | `ExternalCertificatesTest`, `PreJoinerProfileJourneyTest`, `AppointmentLetterJourneyTest` |

## 6. Evidence

**On the pushed code `8682cefb`, 2026-12-19** (details: closure report section K):

| Run | Result |
|---|---|
| Full suite | **4,225 passed, 0 failed, 0 skipped** (72,883 assertions) |
| Concurrency suite, MariaDB 10.11.20 | **149 passed, 0 failed, 0 skipped** |
| Release rehearsal | **Passed**: 23 migrations, no table lost rows |
| Operations rehearsal | **Passed**, 13:48 → 13:57 IST: every check had the same outcome as `ops4` |
| Live journey with RecruitmentEdge `ab1da7e` (level B) | **83 of 83 checks passed**, 13:37 → 13:47 IST |
| Capability evidence check | 288 rows, no problem |
| Dependency audits | Clean |

**On the closure's code, 2026-12-17/18:**

| Run | Code | Result | Where |
|---|---|---|---|
| Full suite (Unit + Feature, 24 shards, SQLite) | `db76ea56` | **4,183 passed, 0 failed, 0 skipped** (72,514 assertions), 2026-12-18 00:45 → 04:10 | [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §2 |
| Concurrency suite, MariaDB 10.11.20 | `db76ea56` | **149 passed, 0 failed, 0 skipped** (900 assertions, 33 min) | Test report §3 |
| Staging rehearsal (release as `deploy.sh` runs it, rollback, backup, restore) | `db76ea56` | **Passed**: 515 tables, 41,290 rows, 22 migrations, no table lost rows | Test report §5; runbook §7 |
| Operations rehearsal (audit key and anchors, mail, worker, scheduler, outage) | `db76ea56` | **Passed** | Test report §6 |
| Hands-on journeys in a browser (certificate, pre-joiner, Appointment letter) | `59fbb4b9` (`db76ea56` changes no page) | **57 of 57 checks** | Closure report A.2 |
| Live journey with RecruitmentEdge (level B) | HumIQ `59fbb4b9` (`db76ea56` changes no response), RecruitmentEdge `a4b9333` | **83 of 83 checks: the 16 steps and every failure case** | [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md); closure report E |
| RecruitmentEdge whole suite | `a4b9333` | **3,098 passed, 0 failed, 0 skipped** (51,264 assertions) | Closure report E.4 |
| Dependency audits | `db76ea56`, `a4b9333` | Clean (2026-12-18 00:06) | [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md) |
| Capability evidence check | `db76ea56` | 288 rows, 266 test files, 270 classes, no problem | Section 4 |
| The same on the previous final code | `97fc821b`, `0bec080` | Full suite 4,157 passed; MariaDB 148; live journey 16 of 16; RecruitmentEdge 3,098 | Test report |

The run logs are on the build machine, outside the repository, under `~/.cache/humiq-hcm-2026-12-14/`:
- `full/`: the shard logs and JUnit files of the final run (`full-97fc821b/`: the previous one);
- `focused/`: the rehearsals, the MariaDB suite and the RecruitmentEdge suite;
- `demo/evidence/`: the hands-on journeys, step by step with screenshots.

The live journey's evidence is under `~/.cache/humiq-rms-live5/` (`~/.cache/humiq-rms-live4/` for `97fc821b`). Earlier runs, and why some were stopped, are in the
test report.

**How the numbers were kept honest:**
- every result names the commit it ran on;
- runs that did not finish are listed with the reason;
- no test was deleted, skipped or weakened to pass;
- where a test changed, the intended behaviour was checked first, and the reason is in test report §8. Every existing
  test corrected in the last three days was a test defect or an intended change, not a product defect; the product
  defects of the launch closure were found by the hands-on journeys and fixed with new tests.

## 7. Verify it yourself

### 7.1 Versions

```
git fetch origin
git ls-remote origin production main test feature/dec_14_feature   # 8682cefb, or a document commit after it
git diff --stat 8682cefb origin/production -- app bootstrap config database resources routes tests   # no output
```

### 7.2 Dependency audits

```
composer audit
npm audit
```

### 7.3 Automated tests

Tests run on SQLite in memory. A guard in `tests/TestCase.php` refuses a cached configuration or any other database, so
a test can never wipe a real one. Never run tests on the production server.

```
php artisan test tests/Feature/Intake                                    # one area, minutes
mkdir -p junit
vendor/bin/pest --testsuite=Unit,Feature --shard=1/24 --log-junit junit/shard-1.xml   # one of 24 parts
for n in $(seq 1 24); do vendor/bin/pest --testsuite=Unit,Feature --shard=$n/24 --log-junit junit/shard-$n.xml; done
```

The whole suite takes about 3½ hours on one process.

### 7.4 Concurrency suite (needs a disposable MariaDB or MySQL server)

Use a server that holds nothing of value. Create two empty databases whose names contain "concurrency" and "workbook":
the suite wipes and rebuilds them (`migrate:fresh`), and refuses other names. PHP needs the `pcntl` extension (the tests
fork processes). The default connection stays SQLite.

```
DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_HOST=127.0.0.1 DB_PORT=<port> DB_USERNAME=<user> DB_PASSWORD=<password> \
HUMIQ_MYSQL_CONCURRENCY_DB=humiq_concurrency HUMIQ_MYSQL_WORKBOOK_DB=humiq_workbook \
vendor/bin/pest tests/MySql
```

### 7.5 Capability evidence check

After running the 24 shards with `--log-junit` (7.3):

```
python3 -I docs/go-live/review-tools/matrix_evidence_check.py db76ea56 junit
```

It prints the rows, test files and classes checked, with a list of problems. It exits 1 if a cited test is missing,
did not run or did not pass, or if a cited class does not exist.

### 7.6 On production (operator, in this order)

```
php artisan humiq:backup
php artisan humiq:backup --verify=<the dump it wrote>
php artisan humiq:release:check --stage=before --mail-to=<operations mailbox>   # exit 0, and the e-mail arrives
./deploy.sh                                                                    # last step: "OK: … serves release …"
php artisan humiq:release:check --stage=after                                 # worker and scheduler heartbeats pass
php artisan humiq:config:validate --as-production
php artisan humiq:audit:verify
php artisan humiq:readiness
```

The full procedure, with rollback, is in [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) §3–§5.

## 8. What is open, and whose it is

| Item | Blocks | Owner | Record |
|---|---|---|---|
| Push the closure (G1) | Launch | Owner | Closure report H, X1 |
| Deploy the final code; production settings, mail, worker, scheduler, backup, release checks (G6–G11) | Launch | Operator, owner for SMTP | Runbook §1–§4; closure report H, X2–X7 |
| Resolve the seven regulatory notices | Nothing (after the release) | Platform administrator | Runbook §2.6 |
| India statutory verification (M14) | First India payroll finalisation | Second platform administrator | [Worksheet](../compliance/india-statutory-verification-worksheet-2026-12.md); K2 |
| Official sources still missing for some figures: a gratuity ceiling notification under the Code (or a legal reading), the start dates of LWF Maharashtra, Gujarat, Chhattisgarh, Madhya Pradesh, Odisha, Delhi and Telangana, the final West Bengal PT schedule on a government site, the Manipur PT start notification. The bonus ceiling gazette and the Punjab and Tamil Nadu LWF dates were found and attached in the launch closure | Verification of those versions | Compliance reviewer | Worksheet §6; closure report F |
| Load test; penetration test | First large organisation; broad launch | Owner | K33 |
| RecruitmentEdge: push and merge `a4b9333` into its `main` and `production`, release, staging rehearsal, production pair, written approval | An organisation switching to the formal hand-over | Owner | [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) §13 |
| Weekly or fortnightly pay; plan enforcement; live payments; SMS / WhatsApp / push; regulated e-signature; split shifts; matching people to openings | Specific customers | Owner decision or paid provider | [HUMIQ_MASTER_ROADMAP.md](HUMIQ_MASTER_ROADMAP.md) §2; [HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md) |
| A nonce-based Content-Security-Policy | Nothing (accepted low, S12) | Engineering, after go-live | K13 |

## 9. Documents, and the order to read them

| Read | Document | What it is for |
|---|---|---|
| 1 | [HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md) | The last pass: what it did, every result on the final code, the external dependencies and the launch decisions |
| 2 | This pack | Go/no-go, cross-checks, how to verify |
| 3 | [HUMIQ_PRODUCT_READINESS_REPORT.md](HUMIQ_PRODUCT_READINESS_REPORT.md) | The whole programme: what was asked, built and changed, and where it stands |
| 4 | [HUMIQ_OWNER_ACCEPTANCE_REPORT.md](HUMIQ_OWNER_ACCEPTANCE_REPORT.md) | The two closure reviews, item by item, with commits |
| 5 | [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) | Release steps, checks, rollback, the staging rehearsal record |
| 6 | [HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md) | Every limitation and what it means for a customer |
| — | [HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md) | 288 scope rows with code and tests |
| — | [HUMIQ_MASTER_ROADMAP.md](HUMIQ_MASTER_ROADMAP.md) | Milestones M0–M19 and what comes after go-live |
| — | [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) | Every run, its commit and result, and every test changed |
| — | [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md) | Findings S1–S25 |
| — | [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md), [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md), [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) | The RecruitmentEdge connection |
| — | [HUMIQ_ARCHITECTURE.md](HUMIQ_ARCHITECTURE.md), [HUMIQ_TECHNICAL_DECISIONS.md](HUMIQ_TECHNICAL_DECISIONS.md), [decision-log.md](../hcm-programme/decision-log.md) | How it is built and why |
| — | [HUMIQ_FINAL_ACCEPTANCE_REPORT.md](HUMIQ_FINAL_ACCEPTANCE_REPORT.md) | The record of 2026-12-15 (superseded where the owner report differs) |

## 10. Sign-off

| Role | Decision (go / no-go / go with conditions) | Name | Date |
|---|---|---|---|
| Owner | | | |
| Operator (production gates G6–G11 checked) | | | |
| Compliance reviewer (G13, before the first India payroll) | | | |
| Reviewer of this pack | | | |
