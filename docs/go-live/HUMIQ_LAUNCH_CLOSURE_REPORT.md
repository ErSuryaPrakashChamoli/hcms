# HumIQ — launch closure report

Status: 2026-12-18. For the owner. It closes the "final autonomous development closure and launch preparation"
assignment and starts from [HUMIQ_LAUNCH_REVIEW_PACK.md](HUMIQ_LAUNCH_REVIEW_PACK.md). Everything that can be done
without production access, staging servers, paid providers or a second person is done; sections H and I list what is
left and whose it is.

Final code: HumIQ **`db76ea56`** (branch `feature/dec_14_feature`; documents after it change no code).
RecruitmentEdge **`a4b9333`** (branch `feature/dec_14_feature`; one comment changed since `0bec080`).

**Update, 2026-12-19:** the owner pushed the closure, and five later HumIQ commits with it. GitHub holds `8682cefb`. The
suites and rehearsals ran again on it; the browser journeys did not. Section K has the results and replaces the Git status in
sections E.5, H (X1) and J.

Categories used throughout, never mixed:

| Category | Means |
|---|---|
| Dev complete | Built and committed |
| Automated tests passed | The tests ran on the final commit and passed |
| Local integration passed | HumIQ and RecruitmentEdge ran as two systems on one machine, real HTTP, and the journey passed (level B) |
| Staging passed | Passed between two separate staging servers (level C) |
| Production verified | Checked on production |
| External pending | Waits on something outside the code: a server, credentials, a provider, a third party |
| Owner-operator pending | Waits on an owner decision or an operator's production step |
| Compliance pending | Waits on a compliance reviewer or a second platform administrator |

**In one line:** development is complete and tested; HumIQ can launch as a controlled standalone product once the
operator passes the production gates G6–G11; India payroll waits for the statutory verification, the RecruitmentEdge
connection waits for its staging rehearsal, and broad launch waits for a load test and a penetration test.

## A. Development status

### A.1 What this closure did

| Commit | What | Category |
|---|---|---|
| `b67bef84` | CI green again: Pint style on four files; the compliance catalogue specs carry the 2026-11-28 edits | Dev complete, automated tests passed |
| `1d60dbbc` | Learning certificate number 32 → 100 characters (an external credential or a long course code was refused by MariaDB); a revoked certificate cannot be verified (S23); `ExternalCertificatesTest` (6 tests) | Same |
| `92f1ad4e` | Tests hold every insert and update to production's column limits (D67): `tests/Support/ColumnLimits.php`, a fixture of 5,129 columns in 525 tables exported from MariaDB, and a MariaDB test that keeps the fixture true | Same |
| `9c4c7871` | Pre-boarding invitation gives the Employee role (My profile answered 403 without it); a pre-joiner's menu lists only the pages they may open (D69); `PreJoinerProfileJourneyTest` (4 tests) | Same |
| `e46054db` | The requester of a letter is not offered Approve (S24); `AppointmentLetterJourneyTest` (3 tests) | Same |
| `335c792a` | Audit history shows times on the reader's clock with the zone; the date filter uses the reader's days (D70, S25); `AuditTimesOnViewerClockTest` (3 tests) | Same |
| `7ac6b606` | Person names in tables wrap between words again (the Upcoming joiners name column showed one letter per line); `ThemeWrappingTest` | Same |
| `59fbb4b9` | Statutory: LWF Punjab v2 and Tamil Nadu v2 dated from their gazettes; bonus ₹21,000 ceiling on the gazette S.O. 4711(E); four official copies with SHA-256 (section F) | Same; verification is compliance pending |
| `db76ea56` | The entitlement observation's write window follows the application clock, not the wall clock (D71). Found by the full suite on `59fbb4b9`: one test failed when the wall clock passed a ten-minute mark mid-test (section D). One line in `ShadowRecorder`, and a test in `ShadowModeTest` that fails on the old line | Same |
| RecruitmentEdge `a4b9333` | Pint: one comment in the base Controller, so its CI style job passes (the job failed on it since the owner's `7cbc668`) | Same |
| Documents (after `db76ea56`) | This report; decision log D67–D71; capability matrix, known limitations (K18, K19), security audit (S23–S25), roadmap (M19), runbook (22 migrations, §7 rehearsal on the final code), test report, integration documents | Dev complete |

### A.2 The three manual journeys

Done in a real browser on the running application (Chromium driven step by step by Playwright scripts, every step
screenshotted), on a disposable fictional demo:
HumIQ on `127.0.0.1:8140`, its own MariaDB 10.11.20 database `humiq_demo`, the fictional Demo Group plus a second
fictional organisation for the boundary checks, mail written to the log. No real data, no real mail. Then each was
turned into automated tests.

Final run on HumIQ `59fbb4b9` (the demo worktree had no uncommitted change), on a demo seeded fresh for it,
2026-12-17 20:08 → 20:16 IST. Evidence: `~/.cache/humiq-hcm-2026-12-14/demo/evidence/` (`steps.md` and screenshots
per journey, `SUMMARY.txt`).

| Journey | What was done | Checks | Automated test |
|---|---|---|---|
| 1. External learning certificate | Priya records an AWS certificate as the holder (Employee offers only "Me"), with a 43-character credential number; another employee does not see it; the holder has no Verify or Revoke; HR (Kavya Menon) verifies it; the audit trail shows the creation by Priya and the verification by Kavya, times in IST; HR records one for Rahul and revokes it, after which Verify is gone; the second organisation's administrator sees no certificate and gets 404 on the audit event | **13 / 13 passed** | `ExternalCertificatesTest` (6) |
| 2. Pre-joiner edits their profile | HR hires Ishaan through Hire employee (joining 4 Jan 2027) and sends the invitation; the e-mail carries the temporary password and link; the joiner chooses a password and lands on My joining, the menu showing only Home and My work; only the two sections HR opened offer Edit; the joiner's contact change applies at once (PCR-000001); the address change waits for HR (PCR-000002) and is not applied before approval; 10 closed pages (Employees, an employee record, People, Run payroll, My payslips, My compensation, certificates, audit, letters, Setup) all return the joiner to My joining. Then HR sees PCR-000002 in the Inbox with the change shown, approves it, and the audit trail shows the joiner's own change, the request raised by the joiner and decided by Kavya, the address created on approval with the request's reason, times in IST | **21 / 21 and 7 / 7 passed** | `PreJoinerProfileJourneyTest` (4), `PreboardingAccessTest` |
| 3. Default Appointment letter | HR generates Rahul's Appointment letter from the default template (LTR-2026-00002), pending approval; the rendered letter names the employee and the company, has no unfilled placeholder and carries the CTC annexure; the requester is not offered Approve or Issue; the approver (Neha Kapoor) approves and issues it; Rahul sees it on My letters, with no one else's letters, and downloads it; a colleague and the other organisation get 404; the audit trail shows the request, the approval and the employee's download | **16 / 16 passed** | `AppointmentLetterJourneyTest` (3) |

**57 of 57 checks passed.** One earlier attempt of journey 1 on the same demo stopped after 9 passed checks: the
browser gave up waiting 60 s for the Submit button of the second certificate while the RecruitmentEdge suite ran on
the same machine. Stepping through that wizard by hand reached Review with Submit, and the rerun passed every check.
The attempt is kept (`j1-attempt1-timeout/`). The first run of the journeys, on `92f1ad4e`, is what found the defects
fixed in `9c4c7871`, `e46054db`, `335c792a` and `7ac6b606`; its evidence is in `demo/evidence-92f1ad4e/`. The final
code, `db76ea56`, differs from `59fbb4b9` only in the entitlement observation's write window and its test (D71): no
page, form, permission or response changed, so the journeys were not repeated.

Defects the journeys found, all fixed with tests: the certificate number refused by MariaDB and a revoked certificate
verifiable (journey 1); the invitation without a role, the menu listing closed areas and names one letter per line
(journey 2); audit times without a zone (journeys 1 and 2); Approve offered to the requester (journey 3). Seven in all.

### A.3 Remaining development

None. The capability matrix has no row that is not implemented or not verified (section C). What is left is external,
owner-operator or compliance work (section H). Two observations are recorded as limitations, not defects: list screens
other than the audit trail still show UTC times (K18), and some actions write two audit rows for one change (K19).

### A.4 The areas the brief names

Each area was checked against its capability-matrix rows, the code they name and the tests they cite. Every cited test
ran in the full suite on `db76ea56` (section C, check T5). "Live" means it was also done in a running system during this
closure.

| Area | Finding | Tests (examples) | Live in this closure |
|---|---|---|---|
| Plan enforcement | As documented: plans, entitlements and subscriptions are recorded; limits are observed and logged, never enforced (`Decision::enforced()` false, SaaS.3). A-04 stays "partially implemented, by design"; switching enforcement on is an owner decision. One defect, found by the full suite: the observation's write window followed the wall clock (D71, fixed) | `Entitlements/ShadowModeTest`, `Entitlements/EntitlementEngineTest`, `Entitlements/PayrollEntitlementSafetyTest` | — |
| Monthly payroll | As documented: monthly cycles, starting on any day; no weekly or fortnightly periods (G-07, D27). Not a defect for monthly-salaried organisations | `Payroll/PayrollRunTest`, `Payroll/PayrollGuidedRunTest`, `Payroll/PayrollFoundationTest` | — |
| Lifecycle and the three intake channels | Hire form, bulk import and API each create an upcoming joiner under one joining rule, with no dependency on RecruitmentEdge | `Intake/IntakeChannelsIndependenceTest`, `Employment/EmployeeImportTest`, `Intake/RecruitmentFormalHandOverTest` | Hire form (journey 2); hand-over (E.2) |
| Joining readiness and approvals | One readiness rule; Mark as joined refused with the unmet items; the approval starts by itself when set (D24) | `Intake/JoiningReadinessTest`, `Intake/JoiningApprovalStartTest` | Joining approval and readiness (E.2, candidate A) |
| Document verification and correction | The uploader cannot verify; RecruitmentEdge's "verified" is never trusted (D8); a rejected document asks for a correction, and the corrected file is verified | `Documents/DocumentsTest`, `Documents/RestrictedDocumentTypesTest`, `Intake/RmsContractFixturesTest` | Rejection, correction, verification (E.2) |
| Payroll calculations and rule versions | Every statutory figure comes from a versioned rule; a payroll on an unverified version cannot be finalised; the September 2026 EPF split | `Compliance/StatutoryClosureTest`, `Compliance/RuleVerificationTest`, `Compliance/ComplianceReportCalculationTest` | Two LWF corrections and a bonus evidence revision added (F) |
| Attendance, leave, assets, letters, services | Complete; no defect found except the letter approval (S24, fixed) | `Attendance/AttendanceProcessingTest`, `Leave/LeaveRequestTest`, `Leave/HourlyLeaveTest`, `Assets/AssetsTest`, `Letters/ESign/LetterSigningTest`, `ServiceDesk/ServiceRequestsTest` | Appointment letter (journey 3) |
| Grievances, escalation, performance, talent, exit | Complete; no defect found | `ServiceDesk/GrievanceEscalationTest`, `Performance/AppraisalTest`, `Talent/TalentFoundationTest`, `Succession/SuccessionFoundationTest`, `Exit/ExitTest`, `Exit/NoticeBuyoutTest` | — |
| Permissions, tenant isolation, organisation scope | Complete; two defects found by hand and fixed: the pre-joiner's missing role and the menu listing closed pages (D69) | `Tenancy/TenantIsolationTest`, `Tenancy/CrossTenantAccessTest`, `Identity/AccessScopeTest`, `Assets/AssetAccessScopeTest`, `Intake/PreboardingAccessTest` | Second organisation refused (404) in journeys 1 and 3; pre-joiner kept out of 10 pages |
| Audit, retention, notifications, failed jobs, recovery | Complete; audit times now carry the reader's zone (D70, S25) | `Audit/KeyedAuditChainTest`, `Audit/AuditOrganisationSnapshotTest`, `Documents/DocumentRetentionTest`, `Notifications/NotificationEngineTest`, `Operations/FailedJobsScreenTest`, `Operations/DatabaseBackupTest` | Operations rehearsal (G.3); audit trail read in every journey |
| Reports, exports, imports, dashboards | Complete; no defect found | `Analytics/ReportingTest`, `Analytics/ReportLibraryTest`, `Compliance/ExportLayoutTest`, `HroneParity/DataImportTest`, `Experience/Ux15HomeTest` | — |

## B. Roadmap

[HUMIQ_MASTER_ROADMAP.md](HUMIQ_MASTER_ROADMAP.md): M0–M13, M16, M17 and the new **M19 (this closure)** are done and
tested. Three milestones are not development:

| Milestone | Category | What it waits for |
|---|---|---|
| M14 India statutory verification | Compliance pending | A second platform administrator, with the worksheet (section F) |
| M15 Production release | Owner-operator pending | Push of the closure commits, then gates G6–G11 (section H) |
| M18 RecruitmentEdge staging and switch-on | External pending, then owner-operator pending | Staging servers and credentials; RecruitmentEdge's own release |

## C. Capability matrix

[HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md): 288 rows (271 scope bullets, 17 requirement rows).

| Status | Rows | Which |
|---|---|---|
| Complete and verified | 282 | Modules A–O and the product-wide requirements |
| Partially implemented | 2 | A-04 plans observed, not enforced (by design, SaaS.3); G-07 monthly pay periods only (D27) |
| Blocked by an external dependency | 1 | PW-NTF-13 SMS, WhatsApp and push need a paid provider |
| Requires authorised production action | 3 | G-12, G-22, G-23: statutory verification (G13) |
| Implemented but not verified, or not implemented | 0 | — |

Changed in this closure: the three complete rows with an untested part (external learning certificates, a pre-joiner
editing their own profile, the default Appointment letter) now cite their new tests and the hands-on journey; "When it
happened" cites the audit-time test. No status changed; "untested parts of complete rows" is now empty.

**Mechanical check** (`docs/go-live/review-tools/matrix_evidence_check.py`), run on 2026-12-18 against `db76ea56` and
its full-suite results (T1, T5):
- all 288 rows cite at least one test;
- the 266 test files they cite all exist, ran and passed: no failure, error or skip;
- the 270 classes they cite as code evidence are all declared in the code.

It reported no problem (exit 0).

## D. Testing evidence

Every result below ran on the commit it names. Commands ran with no cached configuration, routes or events; the
feature suite runs on SQLite in memory (the guard in `tests/TestCase.php` refuses any other database); the MariaDB runs
used a private MariaDB 10.11.20 on `127.0.0.1:3309` holding only fictional data.

**Final commits: HumIQ `db76ea56`, RecruitmentEdge `a4b9333`.** Each worktree was at its commit with no uncommitted
change (recorded by each runner before it started). One Pest process ran at a time. T6 and T8 ran on `59fbb4b9`, which
differs from `db76ea56` only in the entitlement observation's write window and its test (D71); they were not repeated.

| # | Suite | Code | Command | Result |
|---|---|---|---|---|
| T1 | HumIQ full suite, Unit + Feature, 24 shards, SQLite | `db76ea56` | `vendor/bin/pest --testsuite=Unit,Feature --shard=N/24 --log-junit full/shard-N.xml`, N = 1…24, with `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:` | **4,183 passed, 0 failed, 0 skipped** (72,514 assertions), 2026-12-18 00:45 → 04:10 IST; every shard exited 0 |
| T2 | HumIQ concurrency suite on MariaDB 10.11.20 | `db76ea56` | `vendor/bin/pest tests/MySql`, default connection SQLite, `HUMIQ_MYSQL_CONCURRENCY_DB=humiq_concurrency HUMIQ_MYSQL_WORKBOOK_DB=humiq_workbook` on `127.0.0.1:3309` | **149 passed, 0 failed, 0 skipped** (900 assertions, 33 min), 2026-12-18 00:12 → 00:45 IST |
| T3 | Migrations: release on a production-state copy, fresh install, rollback, re-apply; backup and restore | `db76ea56` | `mariadb/staging.sh pass5`: `migrate:fresh`, `humiq:backup`, `migrate --force --isolated`, `migrate:rollback --step=22`, `migrate`, restore into an empty database | **Passed**, 2026-12-17 23:59 → 2026-12-18 00:04 IST (22 migrations; rollback refused once events depend on it, as designed; fresh, upgraded and restored schemas identical; section G.3). The same on `59fbb4b9` (`pass4`) |
| T4 | Operations rehearsal | `db76ea56` | `ops/ops-rehearsal.sh ops4` | **Passed**, 2026-12-18 00:04 → 00:12 IST (section G.3). The same on `59fbb4b9` (`ops3`) |
| T5 | Capability evidence check | `db76ea56` | `python3 -I docs/go-live/review-tools/matrix_evidence_check.py db76ea56 ~/.cache/humiq-hcm-2026-12-14/full` | **288 rows, 266 test files, 270 classes, 4,183 test cases in the run, no problem** (exit 0) |
| T6 | Hands-on journeys, Chromium driven by Playwright | `59fbb4b9` | `node j1-certificates.mjs`, `node j2-prejoiner.mjs`, `node j2b-approve.mjs PCR-000002 "<name>"`, `node j3-appointment.mjs` on a fresh demo | **57 of 57 checks** (section A.2) |
| T7 | RecruitmentEdge whole suite, SQLite | `a4b9333` | `vendor/bin/pest` (its `tests/Unit` + `tests/Feature`), with `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:`, 20:02 → 20:26 IST | **3,098 passed, 0 failed, 0 skipped** (51,264 assertions) |
| T8 | Live journey, HumIQ and RecruitmentEdge as two running systems (level B) | `59fbb4b9` + `a4b9333` | `~/.cache/humiq-rms-live5/run-all.sh` (phases `p0`–`p6`) | **83 checks passed, 0 failed** (section E.2) |
| T9 | Dependency audits | both | `composer audit`; `npm audit` | No advisory; 0 vulnerabilities, in both repositories (2026-12-18 00:06 IST; the same at 2026-12-17 19:27) |
| T10 | Style and syntax | both | `vendor/bin/pint --test`; `php -l` on every PHP file; `tools/compliance-catalogue/check.sh`; `npm run build` | Passed (section G.2) |

**T1 in detail.** The totals are summed from the 24 JUnit files (4,183 test cases; no failure, error or skip
element) and match each shard's own summary line (125 to 221 tests a shard; 12,320 s in all). The runner recorded the
worktree at `db76ea56` with no changed file (`full/COMMIT`). Against `59fbb4b9` there is one more test, the window test in
`ShadowModeTest` (D71).

T2's assertion count moves between runs (897, 899 or 900 over the last six): some race tests check the winner's side
or the loser's, whichever happens. The 149 tests are the same.

**The full suite on `59fbb4b9` failed one test, which led to `db76ea56`.** Same command, 2026-12-17 20:27 → 23:51 IST
(logs `full-59fbb4b9/`): 4,182 tests, **4,181 passed, 1 failed, 0 skipped** (72,511 assertions). The failure:
`ServiceDesk/ServiceDeskScaleTest` read the service desk API at 9 queries with 15 requests and 11 with 150. Alone it
passed three times out of three (9 and 9). The two extra queries were the two entitlement observations the API
request writes: their gate opened a new ten-minute window on the wall clock (`time()`) while the test froze the
application's clock, and shard 12 (started 22:02:34, about 439 s of tests before this one) ran the test from about
22:09:53 to 22:10:02, across 22:10:00. Not a scaling fault, and invisible in production, where both clocks are the
same; but the gate now follows `now()` (D71) and a new test fails on the old gate ("1 is identical to 2") and
passes on the new. Every suite above then ran again on `db76ea56`.

**Failures and skips reviewed.** No test was skipped, incomplete or risky in T1, T2 or T7. Every failure seen during the
closure is in [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §7–§8 with its cause:
- the new tests failing before their fix (the seven product defects, section A.2);
- three test defects in the new tests (an action object passed for its name, two audit rows read as one, a stale
  session reused after a password change);
- two expectations moved by the statutory change;
- two harness problems in the live rehearsal (a locked SQLite file, then a read without a wait);
- one full-suite failure on `59fbb4b9`, caused by the wall-clock window (D71, fixed in `db76ea56`).

No test was deleted, skipped or weakened.

Focused runs on the way, each on the code as it then stood:

| Run | Result |
|---|---|
| `extcert-before`, `extcert-after` | 4 failed, 2 passed; then 6 passed (51 assertions) |
| `colguard`, `mariadb-colfixture` | 10 passed (66 assertions); 1 passed on MariaDB |
| `prejoiner`, `journeys`, `journeys3` (tests written before their fixes) | 2 failed, 2 passed; 18 failed, 4 passed; 7 failed, 249 passed |
| `fix1`, `fix3`, `fix4`, `fix5` | 3 failed, 24 passed; 2 failed, 245 passed (3,865 assertions); 1 failed, 6 passed; 4 passed (52 assertions) |
| `sdscale-1` … `sdscale-3` (the failed test alone, `59fbb4b9`) | 1 passed each time; 9 and 9 queries |
| `shadow-oldcode` (the new window test against the old gate) | 1 failed: "Failed asserting that 1 is identical to 2" |
| `shadow-fix` (`tests/Feature/Entitlements`, the scale test, `SubscriptionEntitlementTest`, new gate) | 81 passed (854 assertions) |

## E. RecruitmentEdge (RMS)

### E.1 Where it stands

| Level | State |
|---|---|
| A: implemented, automated tests | **Automated tests passed** on both final commits (HumIQ suite, section D; RecruitmentEdge suite below) |
| B: two running systems on one machine | **Local integration passed**: the fifth rehearsal, on HumIQ `59fbb4b9` (the final code but for D71's observation window, which changes no response) and RecruitmentEdge `a4b9333`, every case below |
| C: two staging servers | **Not run, external pending** (X13): no staging servers or credentials exist. Procedure ready: [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) |
| D: production | **Not done**: RecruitmentEdge's contract 1.1 is not released; no organisation uses the formal hand-over |

RecruitmentEdge is optional. Manual hire, bulk import and the employee API work without it and are tested on their own
(`IntakeChannelsIndependenceTest`: no database connection to RecruitmentEdge, the same joining rule on every channel).

### E.2 The final rehearsal

HumIQ `59fbb4b9` on `127.0.0.1:8130` and RecruitmentEdge `a4b9333` on `localhost:8131`, 2026-12-17 19:38 → 19:48 IST.
Fresh SQLite databases, real HTTP in both directions, real queue workers, HumIQ's scheduler entry for inbound retries
(`humiq:integrations:process` every minute, as `routes/console.php` schedules it), no fake responses, no shared
database or credentials. Time stand-ins: document links and retry delays made due instead of waiting hours, each
written in the log. Harness: `~/.cache/humiq-rms-live5/` (scripts `p0`–`p6`, `checks.log`, `evidence/summary.txt`).

**83 checks passed, 0 failed.**

| Case | What happened | Result |
|---|---|---|
| Full journey (16 steps) | Candidate A: offer released and accepted → formal hand-over → upcoming joiner with 2 documents → identity proof rejected → `document.correction_requested` → corrected file re-sent → verified → joining approval → readiness → joined → `employee.joined` → read back as joined | Passed |
| No employee from an offer | After A's and D's offer released and accepted, HumIQ held no new employee; each became an upcoming joiner (pre-boarding, never active) only on the hand-over; D's employee stayed pre-boarding until it was not joined | Passed |
| Invalid signatures | A wrong signature to HumIQ: 401 `invalid_signature`; to RecruitmentEdge's receiver: 401; HumIQ audited it (`INTEGRATION_SIGNATURE_REJECTED`) | Passed |
| Duplicate and conflicting events, repeated delivery, idempotency | The same event body again: 200, replayed, nothing applied twice; the same id with another body: 409 `idempotency_conflict`; B's hand-over re-sent twice: files not fetched again; every one of HumIQ's 16 webhooks processed once by RecruitmentEdge | Passed |
| Out-of-order event | A `joining.date_changed` dated two hours before the latest one: accepted (202) and applied as no change; B's date stayed 2027-01-24 | Passed |
| Hand-over rejection | C, for a company the connection may not hire into: refused (by design the one failed inbound event), `handover.rejected` acknowledged in RecruitmentEdge, corrected and accepted | Passed |
| Unknown designation, unknown department | B (designation) and E (department "Quantum Research") held for review: `handover.on_hold` acknowledged; HR mapped the value and reprocessed (`INTEGRATION_EVENT_REPROCESSED` ×2); both became upcoming joiners | Passed |
| Document rejection and correction | A's identity proof rejected → `document.correction_requested` acknowledged → corrected file stored and verified | Passed |
| Joining-date changes | Recruiter moved B and C while HumIQ was down; HR moved B and C while RecruitmentEdge was down; every change arrived, HumIQ confirmed each with `employee.joining_date_changed` (K16) | Passed |
| Joining and non-joining | A joined (probation); D dropped out in RecruitmentEdge → `offer.declined` → not joined in HumIQ → `employee.not_joined` → read back | Passed |
| Queue failure, retry, dead letter, replay | HumIQ down: RecruitmentEdge retried event #14 and delivered it; down longer: #15 failed after 3 attempts, the administrator's Retry delivered it. RecruitmentEdge down: four HumIQ webhooks dead-lettered after 5 attempts each, replayed in two bulk replays (`WEBHOOK_REPLAYED` 0 → 2 → 4), all delivered | Passed |
| Monitoring and reconciliation | RecruitmentEdge's "needs attention" list checked at six points (baseline, correction, on hold, refused, E on hold, final): no read-back problem; read-back 29 s and 30 s after re-sends; the final sweep reconciled every hand-over | Passed |
| Acknowledgements | `handover.on_hold` (B, E), `handover.rejected` (C), `document.correction_requested` (A): each received, processed once and shown as the hand-over's last acknowledgement | Passed |
| Documents | 11 files stored from RecruitmentEdge, 11 of 11 SHA-256 equal to the files fetched; expired links refused (403 ×4) and recovered through fresh links (D1) | Passed |

Counts: RecruitmentEdge sent 22 events (26 attempts, all delivered); HumIQ received 23 (22 applied, 1 refused by
design) and sent 16 webhooks (36 attempts, all delivered). Access logs: HumIQ 23 × 202, 14 × 200, 1 × 409, 1 × 401;
RecruitmentEdge 16 × 202, 11 × 200, 4 × 403, 1 × 401; no 5xx on either side.

### E.3 The runs before it

| Run | Code | Result |
|---|---|---|
| Trial | HumIQ `92f1ad4e`, RecruitmentEdge `0bec080` | 83 checks passed, 0 failed |
| Final, first attempt | `59fbb4b9`, `0bec080` | Stopped by me: one inbound event hit "database is locked" in the rehearsal's shared SQLite file (production uses MariaDB). HumIQ kept it and marked it for retry, as designed, but the harness ran no scheduler, so the retry never came and later steps waited on it. Fix in the harness: HumIQ's scheduler entry for inbound retries |
| Final, second attempt | `59fbb4b9`, `0bec080` | 82 passed, 1 failed: a harness read of D's state hit the same lock and returned empty; HumIQ's audit trail shows D's employee pre-boarding at that moment, never active. Fix in the harness: reads wait up to 5 s for a lock |
| Final | `59fbb4b9`, `a4b9333` | 83 passed, 0 failed (above) |

No product code changed for the rehearsal.

### E.4 RecruitmentEdge suite

Whole suite (`tests/Unit` + `tests/Feature`) on **`a4b9333`**, in a clean worktree (`wt-rms`, detached at `a4b9333`,
no uncommitted change), SQLite in memory, 2026-12-17 20:02 → 20:26 IST, log `focused/rmswt-final2-full.txt`:
**3,098 passed, 0 failed, 0 skipped** (51,264 assertions), 1,463 s. The same suite on `0bec080` that morning: 3,098 passed (51,264 assertions). `a4b9333` changes one
comment, so the count is the same.

`vendor/bin/pint --test` on `a4b9333`: passed (it failed on `0bec080`, section G.2). `php -l` on its 2,220 PHP files:
no syntax error. `composer audit`: no advisory; `npm audit`: 0 vulnerabilities (19:27 IST).

### E.5 What RecruitmentEdge still needs

Its contract 1.1 is on `feature/dec_14_feature` only (`a4b9333`, not pushed). Its `main` (`7cbc668`) and
`production` (`17274e4`) do not have it, and its production still carries the advisories fixed in `77875ed` and
`2b6b176` (K20). Push, merge, release, then the staging rehearsal (X13).

## F. Statutory

### F.1 What changed and what did not

| Item | State | Category |
|---|---|---|
| EPF: the September 2026 split (D64) | EPF v4 in force from 17 Sep 2026: September is worked out in two parts, 1–16 Sep on ₹15,000 and 17–30 Sep on ₹25,000, by days of eligible pay; 16 and 17 Sep stay on their own sides; a joiner from 17 Sep is wholly on the new ceiling, a leaver before it wholly on the old; one ECR carries the EPS and EDLI wages so computed. Unchanged in this closure | Dev complete, automated tests passed (`StatutoryClosureTest`, 6 EPF tests); compliance pending (EPF v4 verification) |
| TDS: Income-tax Act, 2025 (D65) | Each tax year on its own version: 2025-26 on the 1961 Act (TDS v1), 2026-27 on TDS v5 with the 2025 Act's section numbers (s.123 for the old 80C …), Form No. 124 for 2026-27 and Form No. 12BB for 2025-26; home-loan interest up to ₹2,00,000 from v5. Effective dates and the version history are on each rule's sheet. Unchanged in this closure | Same (`StatutoryClosureTest`, 4 TDS tests); compliance pending (TDS v5) |
| LWF Punjab | v2 corrects v1's placeholder date (1 Jan 2015) to **15 Dec 2014**: Punjab Act No. 32 of 2014, s.1(2) "It shall come into force at once", notification No. 35-Leg./2014, Punjab Gazette Extraordinary of 15 Dec 2014. Amounts unchanged (₹5 / ₹20). The 2025 amending Bill (₹10 / ₹40) passed the Assembly on 16 Jul 2025 but no gazette notification was found: not modelled | Dev complete, automated tests passed; compliance pending |
| LWF Tamil Nadu | v2 corrects v1's placeholder date (1 Jan 2015) to **2 Dec 2022**: SRO A-26(b)/2022 (G.O. Ms. No. 161), TN Gazette Extraordinary No. 538, in force from publication. Amounts unchanged (₹20 / ₹40) | Same |
| Bonus ₹21,000 eligibility ceiling | Evidence revision on BONUS v2: the gazette S.O. 4711(E) of 25 Aug 2026, deemed from 21 Nov 2025, replaces a mirror; no figure changed | Same |
| Gratuity ₹20 lakh ceiling | Not changed. No notification under s.53(3) of the Code on Social Security exists (all 178 Ministry of Labour gazettes from Nov 2025 to Dec 2026 checked); the only official figure is S.O. 1420(E) of 2018 under the 1972 Act, carried over by the Code's savings clause. Left NOT CONFIRMED: a legal reading for the owner | Compliance pending |
| LWF Maharashtra, Gujarat, Chhattisgarh, Madhya Pradesh, Odisha; PT West Bengal (final text), PT Manipur (start date) | Not changed: no official copy states the date or the final text (details in F.2). The placeholders stay marked | Compliance pending |
| Verification gate | Kept. Payroll refuses to finalise a month that uses an unverified version (`payroll.enforce_verified_rules`, on by default); a version with a parameter "not confirmed" cannot be verified (`ComplianceReportCalculationTest`, now shown on LWF Punjab v2's months) | Automated tests passed |
| Worksheet | [india-statutory-verification-worksheet-2026-12.md](../compliance/india-statutory-verification-worksheet-2026-12.md) §6 records this research; every version payroll would use is listed with what to check | Dev complete |

No date, ceiling, rate or section reference was taken from anything but an official copy. Secondary sources were read
only as leads and are named as such.

### F.2 Every research source

Retrieved 17 Dec 2026. "Attached" = stored in `database/data/compliance/evidence/` and attached to the rule version.
The other copies are kept outside the repository in
`~/.cache/humiq-hcm-2026-12-14/statutory-research-2026-12-17/`. Anyone can re-download a URL and compare its SHA-256.

| # | Document | URL | SHA-256 | Use |
|---|---|---|---|---|
| R1 | S.O. 4711(E), Ministry of Labour and Employment, 25 Aug 2026 (Gazette of India Ex. No. 4526): bonus eligibility ₹21,000, deemed from 21 Nov 2025 | https://egazette.gov.in/WriteReadData/2026/275747.pdf | `992562df47a37f8873aacea73807e1ed8364939de44f711c62f88168f3a1b15b` | **Attached** to BONUS v2 (evidence revision) |
| R2 | S.O. 1420(E), 29 Mar 2018 (Gazette Ex. No. 1283): gratuity ceiling ₹20 lakh under the Payment of Gratuity Act s.4(3) | https://egazette.gov.in/WriteReadData/2018/184299.pdf | `279e2a3d0123c974420bea39536a008b388c351b316effdc37452f8b1783ea3e` | Read; the only official ceiling figure (GRATUITY ceiling stays NOT CONFIRMED) |
| R3 | S.O. 5319(E), 21 Nov 2025: sections of the Code on Social Security in force (incl. s.53 and s.164(2)(a)) | https://egazette.gov.in/WriteReadData/2025/267882.pdf | `4f0bf613ac77aef8d238c2c28d6865e36057fcb1cb8dd28cbd90ff5f054ee508` | Read |
| R4 | S.O. 5936(E), 19 Dec 2025: corrigendum to S.O. 5319(E) (s.164 entries; s.53 untouched) | https://egazette.gov.in/WriteReadData/2025/268694.pdf | `d14b088ef05a8f34c37d823b3b6fc6bd78a101e37882edc256d931e01e063a03` | Read |
| R5 | G.S.R. 344(E), 8 May 2026: Social Security (Central) Rules, 2026 (no gratuity ceiling figure) | https://egazette.gov.in/WriteReadData/2026/272366.pdf | `3b8cd59a72eb79268ce32689fe04383938cbdfe38bb829ed567179110833bcf0` | Read |
| R6 | S.O. 2443(E), 12 May 2026, under s.56(8) of the Code on Social Security | https://egazette.gov.in/WriteReadData/2026/272633.pdf | `031d55aed0d0ba71dc98aacab28ee59a5fe3319ead061f551fa328710867022b` | Read; not a ceiling notification |
| R7 | S.O. 2442(E), 12 May 2026, under s.2(16) and s.58 of the Code on Social Security | https://egazette.gov.in/WriteReadData/2026/272638.pdf | `37bda7232c963845becf2c3abee531a26187694fc9bfd4614e00bf9873420f42` | Read; not a ceiling notification |
| R8 | Punjab Labour Welfare Fund (Amendment) Act, 2014 (Punjab Act No. 32 of 2014), notification No. 35-Leg./2014, Punjab Gazette Ex., 15 Dec 2014, p.167 | https://indiacode.gov.in/server/api/core/bitstreams/39419147-ab1c-47a0-b7d1-734db847de21/content | `a322b238fcc5cd9f7195011f2a4a5b29065257fa113e8cf27ecae9a581a6845d` | **Attached** to LWF PB v2 |
| R9 | Punjab Labour Welfare Fund (Amendment) Bill, 2025 (Bill No. 15-PLA-2025) as passed, 16 Jul 2025 | https://punjabassembly.gov.in/images/docs/AssemblyFiles/16/179/20250710/Documents/15%20PLA%20passed%20Bill%202025.pdf | `174703f84939be3319ee11be04ea89bb947a18297a106fb4ba83b0589d56bcf9` | Read; not in force (no gazette notification found), recorded in LWF PB v2 notes |
| R10 | TN Government Gazette Ex. No. 538, 2 Dec 2022: SRO A-26(b)/2022, rule 11-A of the TN LWF Rules, 1973 | https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/Gazette_538.pdf | `9ea63f3dac478e0f5efdc45fe9b00d84a2b21bfc8dcf267bde40f007c3be5235` | **Attached** to LWF TN v2 |
| R11 | G.O. Ms. No. 161, Labour Welfare and Skill Development (G2), 2 Dec 2022 | https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/GO_161.pdf | `bd083fc07fd358e1a3bf37a27cd3c289d57119596482937d40173fef62d746df` | **Attached** to LWF TN v2 |
| R12 | Tamil Nadu Labour Welfare Fund Act, 1972 | https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/tnlwf_act-1972.pdf | `ca3508076e7fb6d8704f9ae4b79a4c0a8bc3bf5fbe869f0188641f7b90a33baf` | Read |
| R13 | Tamil Nadu Labour Welfare Fund Rules, 1973 | https://www.lwb.tn.gov.in/uploads/labo_205/subpage_files/Tamil_Nadu_Labour_Welfare_Fund_Rules_1973.PDF | `fcb4386787b89bb97cb6ff4ab1795a10edd568137020670d49aa6cf2e630a69b` | Read |
| R14 | Maharashtra Labour Welfare Fund Act (India Code text) | https://indiacode.gov.in/server/api/core/bitstreams/95da67b5-2037-490c-96b2-aca0a3878309/content | `a9ef6bed091a80c4c9c3673cc2437985fb4a807d4eb1f700186fb0f2aca0ea45` | Read; amounts, no start date |
| R15 | Gujarat Labour Welfare Fund Act (India Code text) | https://indiacode.gov.in/server/api/core/bitstreams/9f8cbbf7-a09e-4728-b668-a4f1680320bd/content | `628e11216fd9077ee5025fa3789a60441bd2f4d461d258201b81e1b9793ca4d1` | Read; no start date |
| R16 | Bombay Labour Welfare Fund Act, 1953 as applied to Gujarat (Gujarat Labour Welfare Board copy) | https://glwb.gujarat.gov.in/images/glwb/pdf/Bombay-labour-welfare-fund-act-1953.pdf | `0ac6d347c6931d79e57be5028c85b454211adff4126b4fdfc5aebcee0cd4b77d` | Read; no start date |
| R17 | Chhattisgarh Labour Welfare Board, consolidated Act (2015 compilation; cites notification F 10-1/2011/16 of 21 Mar 2012) | https://shramevjayate.cg.gov.in/ShramKalyanMandal/C.G.L.W.B.pdf | `4e94cd823cd3f66a1257ee74e1eb7edcf0a590f91c70225fea2d39b52256cd12` | Read; a compilation, not the gazette: date not adopted |
| R18 | CG notification F 10-1/2012/16, 30 Jan 2012 | https://shramevjayate.cg.gov.in/ShramKalyanMandal/LWB_Sanshodhan.pdf | `148c0dca3e1c03b2964464accf1c58c7ca17959bf95a9ffd9ae40fe0826a0baf` | Read; not relevant to the amounts |
| R19 | CG Act 26 of 2016 (worker registration), Rajpatra Ex. No. 274, 11 Jul 2016 | https://shramevjayate.cg.gov.in/ShramKalyanMandal/LWB_WorkerRegistration.pdf | `42839e659650508b45560fefb63e77f7251074216aa1ea52fd9b1a660ddf95a7` | Read; not relevant to the amounts |
| R20 | CG Labour Welfare Board registration fee schedule | https://shramevjayate.cg.gov.in/ShramKalyanMandal/LWB_FactoryPaymentSch.pdf | `11fa0d8f8ce8897ffbafb17f28ba08ae7e2b4ec38e05eac09793d64c5d2a3d7f` | Read; not relevant |
| R21 | Odisha Labour Department summary of the Odisha Labour Welfare Fund Act and Rules | https://pareshram-labour.odisha.gov.in/sites/default/files/2023-05/EoDB-OLWF%20Act.pdf | `eaa8c8d5500c18cbe98de2e1655e35f4d62b9ceb8c5b4063dd87acf764c2c7a3` | Read; a summary without amounts or dates |
| R22 | Manipur Gazette Ex. No. 431, 6 Mar 2020: Manipur Act No. 7 of 2020 (PT, Ninth Amendment); s.1(2) leaves the start to a notification | https://manipurgovtpress.nic.in/media/gazzete/EOG_431_06-03-2020.pdf | `c38f47d20be8e62d3a831d8e8745393982449b3fca341aeb8ab419db9cf329bc` | Read; no start notification found |
| R23 | Manipur Gazette No. 326, 11 Oct 2022: Finance Department FX-7/25/2022-e-FD (PT registration rule 3A) | https://manipurgovtpress.nic.in/media/gazzete/EG-326.pdf | `1e3313313ec411336c687c11d75c2101a8883e6d8c0374798356fb8a8e7c152f` | Read; does not date the amendment |
| R24 | West Bengal Finance Department No. 1406-F.T., 18 Aug 2026: appoints 1 Oct 2026 for s.2 of the WB Finance Act, 2026 | https://comtax.wb.gov.in/GST/GST_Acts_Rules/1406-FT_20260820.pdf | `5d9dc2ba386adce31a8ca09c11c74690862007e263a05629277f6b761f9fc79f` | Read; matches the pack |
| R25 | West Bengal Finance Department No. 1407-F.T., 18 Aug 2026 (draft PT Schedule) | https://comtax.wb.gov.in/pdf/SAR-470_Finance%20Dept(Rev)_1407-FT.pdf | `8feba02559922b1b7cf7a82bd6a8d204e593c144bbc6ba1dc0796f44c44c66cb` | Read; the final 1607-F.T. is not on a government site |
| R26 | No. 1607-F.T., 16 Sep 2026 (final PT Schedule), copy on a compliance vendor's storage | https://avantiscdnprodstorage.blob.core.windows.net/legalupdatedocs/60103/West-Bengal-Finance-Department-Amendment-of-Professional-Tax-Schedule-OCT2026.pdf | `4821c7da08e3012ab45fa33d0098d1a20190b8b789fcfae627ae5140005fd784` | **Lead only, not evidence** (secondary); its bands and 1 Oct 2026 start match the pack |

Also consulted, nothing downloaded or nothing usable: the egazette.gov.in Ministry of Labour and Employment listings, Nov 2025 → Dec 2026 (178 gazettes, saved as HTML for the gratuity search); India Code handle 12579 (Chhattisgarh); the Odisha Labour Directorate acts page; the Madhya Pradesh and Odisha Government Press home pages (no gazette archive reachable). The official Odisha LWF Rules at `https://olwboard.labdirodisha.gov.in/sites/default/files/acts/Odisha%20Labour%20Welfare%20Fund%20Rules.pdf` could not be downloaded: its TLS certificate expired on 11 May 2025, and the download was not forced. Secondary sites seen as leads only: legitquest, simpliance, indianemployees.com, teamleaseregtech, mercans, taxguru, incorpx, wbxpress, apnilaw, dcpsol.

## G. Security and operations

### G.1 Security

| Check | Result | Category |
|---|---|---|
| The closure's code changes (11 files under `app/`, 38 lines added, 12 removed; no route, middleware, configuration or permission key changed) | Reviewed for access, tenant isolation and audit. The invitation's role is still capped by pre-boarding until joining (the test asserts `employee.view` false and Employees redirecting to My joining); the menu filter only hides what `LimitPreJoinerPages` already refuses on the server; Approve's visibility follows the rule `Letters::approve` already enforced; audit times change only the display, not what is stored or hashed; the observation window (D71) changes only when a shadow row is written, never an answer | Dev complete, automated tests passed |
| Tenant isolation, by hand | The second fictional organisation's administrator saw no Demo Group certificate; a Demo Group audit event and letter answered 404 to them; the employee saw only their own letters, and another employee's letter answered 404 | Local hands-on (demo) |
| New findings | S23 (Medium, a revoked certificate could be verified), S24 (Low, Approve offered to the requester; the service already refused), S25 (Low, audit times without a zone): all fixed with tests ([HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md)). No Critical or High finding is open | Dev complete |
| Dependency audits, both repositories | `composer audit`: no advisory. `npm audit`: 0 vulnerabilities. 2026-12-18 00:06 IST on `db76ea56` and `a4b9333` (the same at 2026-12-17 19:27). No dependency changed in this closure | Automated check passed |
| Secrets | Each commit was scanned before it was made; no key, password, token or `.env` value is in the repositories or in this report. The demo and rehearsal environments' `.env` files are outside the repositories (mode 600) | — |
| Not done | Third-party penetration test, load test, any check on production | External pending (X11, X12), owner-operator pending (X2–X7) |

The checks the brief names, against the audit's findings (S1–S25) and the tests that ran on `db76ea56`:

| Check | Where it stands | Findings | Tests (examples) |
|---|---|---|---|
| Authentication and authorisation | Fixed or built closed; MFA, idle time-out, temporary passwords, separation of duties | S3, S4, S10, S24 | `Security/MultiFactorAuthenticationTest`, `Security/IdleTimeoutTest`, `Security/TemporaryPasswordsTest`, `Identity/RoleGrantsTest` |
| Tenant isolation | Fails closed without a tenant; checked by hand across two organisations | — | `Tenancy/TenantIsolationTest`, `Tenancy/CrossTenantAccessTest` |
| API keys and webhooks | Keys bound to their connection; HMAC signatures both ways; replay audited | S5, S20 | `HroneParity/ApiKeyHardeningTest`, `Integration/RecruitmentConnectionTest`, `Workflow/WorkflowWebhookSigningTest`; live (E.2) |
| Document storage and downloads | Per-type roles enforced in queries and the policy; restricted names kept out of notifications | S9, S13 | `Documents/OwnDocumentAccessTest`, `Documents/RestrictedDocumentTypesTest`, `Security/StorageProductionTest` |
| Upload validation | File type sniffed, paths cannot be tampered with, spreadsheet formulas neutralised | — | `Security/FileSafetyTest`, `Security/UploadPathTamperingTest`, `Security/SpreadsheetFormulaTest` |
| Sensitive data | Masked with an audited reveal; stored markup escaped | — | `Employment/SensitiveDataTest`, `Security/StoredMarkupTest` |
| Audit integrity | Keyed hash chain, anchors, organisation sealed in the hash, rollback guard; times on the reader's clock | S6–S8, S16, S25 | `Audit/KeyedAuditChainTest`, `Audit/AuditOrganisationSnapshotTest`, `Audit/AuditTimesOnViewerClockTest` |
| Company, location and department scopes | One rule per model, applied to reports and asset lists | S14, S15 | `Identity/AccessScopeTest`, `Assets/AssetAccessScopeTest`, `Analytics/AssetReportsTest` |
| Queues and failed jobs | Failed jobs listed, retried or forgotten with a reason, audited; deadlocks retried | S17 | `Operations/FailedJobsScreenTest`, `Platform/OperationsHardeningTest`; MariaDB suite (T2) |
| Backup and restore | Checksummed dump, verify, restore rehearsed | — | `Operations/DatabaseBackupTest`; staging rehearsal (G.3) |
| Configuration validation | Production settings validated; unsafe ones refused | — | `Security/ProductionConfigurationTest`; `humiq:config:validate` rehearsed |
| Release and readiness checks | Before and after a release; reserved addresses refused | S19 | `Operations/ReleaseCheckTest`, `Platform/PlatformReadinessTest`; operations rehearsal |
| Error tracking and notifications | Errors recorded and shown; deliveries record sent, not sent (with the reason) or failed | S2, S19 | `Operations/ErrorTrackingTest`, `Notifications/NotificationEngineTest` |
| Scheduler and worker health | Heartbeats checked by the release check after a release | — | `Operations/ReleaseCheckTest`; operations rehearsal (step 9) |

All code-level findings are fixed except S12 (the Content-Security-Policy covers framing only), accepted as Low.

### G.2 Static analysis and formatting

No PHPStan or Psalm is configured; CI runs Pint, the tests and the compliance catalogue check.

| Check | Code | Result |
|---|---|---|
| `vendor/bin/pint --test` (whole repository), 2026-12-18 00:03 IST | HumIQ `db76ea56` | Passed |
| `php -l` on every PHP file under `app`, `database`, `tests`, `routes`, `config`, `bootstrap` (4,592 files) | HumIQ `db76ea56` | No syntax error |
| `tools/compliance-catalogue/check.sh` | HumIQ `db76ea56` | The three generated files identical |
| `npm run build` | HumIQ `59fbb4b9` (`db76ea56` changes no front-end file) | Exit 0 |
| `vendor/bin/pint --test` | RecruitmentEdge `0bec080` | Failed on one comment (pre-existing since `7cbc668`); fixed in `a4b9333`, then passed |
| `php -l` (2,220 files) | RecruitmentEdge | No syntax error |

### G.3 Operations and the runbook

Rehearsed on the final code, on a private MariaDB 10.11.20 server with fictional data (not production, not staging):

| Rehearsal | Code | Result |
|---|---|---|
| Staging release (`mariadb/staging.sh`, label `pass5`), 2026-12-17 23:59 → 2026-12-18 00:04 IST; every step and figure the same as `pass4` on `59fbb4b9` (19:12 → 19:18 IST) | `db76ea56`, no uncommitted change | The production code (`01dcdd7e`, before this programme) installed a fresh schema and the fictional demo: 515 tables, 41,290 rows. The release as `deploy.sh` runs it: `humiq:backup`, `migrate --force --isolated` (**22 pending, all ran**), `db:seed`, `humiq:sync-permissions`, the data step, demo top-up: all exit 0, no table lost rows. Audit chains verify (2,529 tenant + 137 platform events). Rolling back the 22 migrations refused at `add_organisation_to_audit_events` ("68 audit events have their organisation sealed into the hash", D60) and `migrate` put the newer two back; the chain still verifies. On a fresh install: rollback of the 22, schema identical to production's, re-apply exit 0. Fresh install identical to the upgraded schema. Backup checksum verified, restored into an empty database, row counts identical, migrated again: schema identical, chains verify (2,461 + 107). `humiq:config:validate`: 11 errors and 3 warnings, all the staging copy's own settings (http URL, root database user, array mailer, open `.env`, seed password …), as before |
| Operations (`ops/ops-rehearsal.sh`, label `ops4`), 2026-12-18 00:04 → 00:12 IST; every check the same as `ops3` on `59fbb4b9` (19:18 → 19:26 IST) | `db76ea56` | Release check without a backup fails, then passes after `humiq:backup` and `--verify`; a new audit event keyed `hmac1:…`, anchors written, `humiq:audit:verify` exit 0; the release check's test e-mail arrives in a local mail sink; a reserved address is refused, never reported delivered (D61); a notification through a real queue worker is sent; a demo account's is recorded "Not sent" with the reason (D62); with the mail server down a notification is retried, then failed and counted; `schedule:run` exit 0; release check `--stage=after` exit 0 (worker and scheduler heartbeats); `humiq:readiness` "not declared" (the statutory gate is closed, as it must be) |

Runbook review ([HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) and `docs/operations/`). Every `artisan`
command the runbook, the launch review pack and the staging procedure name exists in the code (77 `humiq:` commands
listed by `php artisan list`), and every option they pass was checked against `php artisan help` (9 command and option
pairs). Updated for this closure: 22 migrations, the rollback step count, the behaviour changes (D69, D70), the LWF and
bonus versions, and §7 rehearsed on the final code.

| Topic | Where | Rehearsed here | On production |
|---|---|---|---|
| Rollback and recovery | Runbook §5, §10 | Yes: rollback refused once events exist (D60), rollback and re-apply on a fresh install | Owner-operator pending |
| Backup and restore | Runbook §3, `backup-and-disaster-recovery.md` | Yes: `humiq:backup`, checksum, restore into an empty database, row counts identical | Owner-operator pending (X6) |
| Configuration validation and release checks | Runbook §3–§4 | Yes: `humiq:config:validate` (only the staging copy's own settings flagged), `humiq:release:check` before and after | Owner-operator pending (X2, X7) |
| Worker and scheduler | Runbook §1, `queue-and-scheduler.md` | Yes: a real worker sent a notification; `schedule:run` beat; release check `--stage=after` passed | Owner-operator pending (X5) |
| Audit key and anchors | Runbook §2.4 | Yes: an event keyed `hmac1:…`, anchors written, `humiq:audit:verify` exit 0 | Owner-operator pending (X3) |
| SMTP | Runbook §4, K41 | Yes, into a local mail sink; a reserved address refused; a mail outage retried, then failed and counted | External pending (X4: credentials) |
| Readiness and monitoring | Runbook §4, §10 | Yes: `humiq:readiness` runs and stays "not declared" while the statutory gate is closed | Owner-operator pending |
| First administrator, organisation onboarding, organisation set-up, employee onboarding, payroll readiness | Runbook §9 | The steps use screens and commands covered by the suite; the demo environment was built through them (seeders, a second organisation provisioned) | Owner-operator pending |
| Statutory verification | Runbook §2.6, the worksheet | The gate and the refusal are tested | Compliance pending (X8–X10) |
| Incidents and recovery | Runbook §10 | The ops rehearsal's outage step (mail server down) | Owner-operator pending |

No migration or deployment ran on production.

## H. External dependencies

None of these is a development defect. Each needs something the code cannot provide.

**Blocks:** **L** = launch · **P** = the first India payroll · **R** = an organisation switching to the RecruitmentEdge
hand-over · **S** = a large organisation · **B** = broad public launch · **F** = one feature only.

| # | What | Why it is needed | What is needed | Who | Exact commands or steps | Expected result | Blocks |
|---|---|---|---|---|---|---|---|
| X1 | Push the closure commits | Nothing of this closure is on GitHub; the command line here has no GitHub credentials | Owner's VS Code session | Owner | HumIQ: push `feature/dec_14_feature` (`db76ea56` and the document commit after it), then merge into `main`, `production` and `test` as on 2026-12-17. RecruitmentEdge: push `feature/dec_14_feature` (`a4b9333`) | `git ls-remote origin feature/dec_14_feature` shows the new heads | L (via X2) |
| X2 | Production runs the final code (G6) | The server's code cannot be seen from here | Server access | Operator | On the server, in the application folder: `php artisan humiq:backup`, `php artisan humiq:backup --verify=<the dump it wrote>`, `php artisan humiq:release:check --stage=before`, then `./deploy.sh` | `deploy.sh` ends with "OK: … serves release …"; 22 migrations run (or 1, if `d07b4d45` was deployed) | L |
| X3 | Audit key and anchor storage (G7) | Without its own key and an anchor store the application cannot rewrite, the audit chain is only as safe as the database | A 64-character secret in the secret store; an object-lock bucket or a volume owned by another account | Operator | `.env`: `HUMIQ_AUDIT_CHAIN_KEY` (`openssl rand -base64 48`), `HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors` and its driver (runbook §2.4); then `php artisan humiq:release:check --stage=before` | Audit key and anchor checks PASS | L |
| X4 | Working mail (G8) | Invitations, password resets and notifications are e-mail; the SMTP credentials were rejected locally and on production in December (K41) | Valid SMTP credentials | Owner (credentials), operator | `.env` `MAIL_*`; `php artisan humiq:release:check --stage=before --mail-to=<operations mailbox>` | Exit 0 **and** the message arrives (the check refuses reserved addresses, D61) | L |
| X5 | Queue worker and scheduler (G9) | Imports, notifications, webhooks and retries run on the queue; reminders, anchors and retries on the scheduler. Production had no worker in December | A supervisor entry and a cron line | Operator | Supervisor: `php artisan queue:work --sleep=3 --tries=3 --timeout=3700 --memory=512 --max-time=3600` (docs/operations/queue-and-scheduler.md); cron: `* * * * * cd /path/to/humiq && php artisan schedule:run >> /dev/null 2>&1`; then `php artisan humiq:release:check --stage=after` | Worker and scheduler heartbeats PASS; no pending migration | L |
| X6 | Verified backup kept off the host (G10) | A restore must be possible after the release | Storage away from the app host | Operator | `php artisan humiq:backup`; `php artisan humiq:backup --verify=<file>`; copy it off the host, encrypted (K40) | Verify exits 0; the copy exists elsewhere | L |
| X7 | Production settings (G11) | The staging copy flagged only its own settings; production's were never seen | Server access | Operator | `php artisan humiq:config:validate --as-production`; `php artisan humiq:readiness`; `php artisan humiq:audit:verify` | No configuration error; audit verify exit 0; readiness reviewed (it stays "not declared" until G13) | L |
| X8 | Resolve the seven regulatory notices (G12) | They name the EPF and TDS versions the corrections replace | A platform administrator | Platform administrator | Compliance → Regulatory notices → Resolve, with EPF v4 or TDS v5 and a note (worksheet §1) | No open notice | P (via X9) |
| X9 | India statutory verification (G13, M14) | Payroll refuses to finalise a month on an unverified version, by design | A second platform administrator with the official sources | Compliance reviewer and a second platform administrator | Compliance → Compliance rules → open each version in the worksheet → compare every figure → Verify with notes | Each version used by the payroll is VERIFIED | P |
| X10 | Official sources still missing | A version with a "not confirmed" figure cannot be verified | Official copies: a gratuity ceiling notification under s.53(3) (or the owner's legal reading of the savings clause), the start dates of LWF Maharashtra, Gujarat, Chhattisgarh, Madhya Pradesh, Odisha, Delhi, Telangana, the final West Bengal PT schedule (1607-F.T.) on a government site, the Manipur PT start notification | Compliance reviewer; owner for the legal reading | Attach the copy on the version's sheet and submit it for review (worksheet §2–§6) | The figure is mapped "covered" | P, for organisations in those states or with exits paying gratuity |
| X11 | Load test (G14) | Never done (K33) | A staging server sized like production; the first large organisation's numbers | Owner | On staging: payroll run, attendance run and imports at that organisation's size | Times within what the owner accepts | S |
| X12 | Penetration test (G15) | Never done (K33); security rests on code review and tests | A third-party tester | Owner | Scope: HumIQ web and API, tenant isolation, the RecruitmentEdge boundary | No open critical or high finding | B |
| X13 | RecruitmentEdge release and staging rehearsal (G16, M18) | Contract 1.1 is on RecruitmentEdge's feature branch only; the connection was proved on one machine (level B), not between servers | RecruitmentEdge merged and released; a HumIQ and a RecruitmentEdge staging server with credentials | Owner, operator | Merge `a4b9333` into RecruitmentEdge `main` and `production` and release it; then [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) §3–§7 and runbook §8 | All 16 steps and the negative cases pass between the two servers | R |
| X14 | Paid providers | SMS, WhatsApp, push, live payments and a regulated e-signature need contracted providers | Contracts and credentials | Owner | Per provider, then its sandbox | Each channel sends for real | F |

## I. Launch decisions

| Decision | Answer | Category today | Conditions |
|---|---|---|---|
| Development acceptance | **Go** | Dev complete; automated tests passed; local integration passed | None. The scope is built (282 of 288 rows complete and verified, the other six waiting on a decision, a provider or the statutory verification) and every test passed on the final commits (section D) |
| Controlled standalone launch | **Go once X1–X7 pass** | Owner-operator pending | Push, deploy, audit key and anchors, mail, worker and scheduler, verified backup, production settings. Organisations start without the RecruitmentEdge connection (hire form, bulk upload and API are independent of it) |
| First India payroll | **No-go until X8–X9** (and X10 for the states and figures it names) | Compliance pending | HumIQ enforces it: a payroll on an unverified version cannot be finalised. Payroll can be prepared and checked before |
| RecruitmentEdge activation | **No-go until X13** | External pending, then owner-operator pending | Per organisation, after a staging hand-over succeeds and the owner approves in writing. Not a condition of HumIQ's launch |
| Large-organisation launch | **No-go until X11** | External pending | A load test at that organisation's size |
| Broad public launch | **No-go until X11 and X12**, on top of the above | External pending | Load test and third-party penetration test, both passed |

Nothing in this report is production verified or staging passed: no production or staging system was reached.

## J. Final Git status

Read on 2026-12-18 at 04:13 IST; the GitHub side with `git ls-remote` (read only). Nothing was pushed, merged or
deployed from here.

| Repository | Branch | Local | GitHub | Pushed |
|---|---|---|---|---|
| HumIQ | `feature/dec_14_feature` | `db76ea56`, then the document commit that adds this report (it changes only `docs/`) | `d07b4d45` | **No.** Nine code commits (`b67bef84` … `db76ea56`) and the document commit wait for the owner's push (X1) |
| HumIQ | `main`, `production`, `test` | `d07b4d45` | `d07b4d45` | In step with GitHub; the closure commits are not merged into them |
| RecruitmentEdge | `feature/dec_14_feature` | `a4b9333` | `0bec080` | **No.** One commit (`a4b9333`, Pint spacing in a comment) waits for the push |
| RecruitmentEdge | `main` | `7cbc668` | `7cbc668` | In step; without contract 1.1 (X13) |
| RecruitmentEdge | `production` | `17274e4` | `17274e4` | In step; without contract 1.1 (X13) |

- **Working trees:** HumIQ clean after the document commit; RecruitmentEdge clean.
- **The two repositories stay separate:** no file, database or credential is shared between them.
- **Secrets:** before each commit, the staged change was scanned for keys, tokens, passwords, private keys and
  `.env` content. None was found, and no `.env` file is tracked.
- **To publish the closure:**
  - push HumIQ `feature/dec_14_feature`, then merge it into `main`, `production` and `test`;
  - push RecruitmentEdge `feature/dec_14_feature`.

  RecruitmentEdge's `main` and `production` wait for its own release (X13).

## K. Update, 2026-12-19: the pushed version

GitHub read on 2026-12-19 at 10:41 and 13:57 IST with `git ls-remote`. X1 (push) is **done**.

| Repository | Branches | GitHub |
|---|---|---|
| HumIQ | `feature/dec_14_feature`, `main`, `production`, `test` | `8682cefb` |
| RecruitmentEdge | `feature/dec_14_feature`, `main` | `1e4b0c9` |
| RecruitmentEdge | `production` | `ab1da7e` |

RecruitmentEdge's `main` and `production` now contain `a4b9333`, so both have contract 1.1 and the dependency security
updates. Whether either server was deployed from these branches cannot be seen from here.

### K.1 What came after the closure

| HumIQ commit | What |
|---|---|
| `ad722bb6` | Leave balance uploads: one row per employee, a column per leave type and a date |
| `7877eda9` | Attendance calendar: calendar month or payroll month |
| `4f291199` | Employee upload: employee status and confirmation date |
| `6c3fa5c3` | Leave balances: exact monthly credits, Set opening balances, History |
| `8682cefb` | Recruitment hand-over 1.2: HumIQ's own lists for RecruitmentEdge to choose from; the offer's variable pay and joining bonus are kept (encrypted). One migration, two optional columns |

RecruitmentEdge's side of contract 1.2 (`1905a2b`) is a local commit, not pushed and not tested here. RecruitmentEdge's
`production` (`ab1da7e`) differs from the tested `a4b9333` mainly in calendar integration, the command palette and the platform
bootstrap, not in the HumIQ connection. RecruitmentEdge's suite was not run on `ab1da7e`.

### K.2 Results on `8682cefb`

Every worktree was at `8682cefb` with no uncommitted change (`full-8682cefb/COMMIT`).

| Suite | Result |
|---|---|
| Full suite, Unit + Feature, SQLite: 81 batches, 3 at a time, one process each; the 29 volume and performance files last, alone | **4,225 passed, 0 failed, 0 skipped** (72,883 assertions), 10:43 → 12:58 IST; 608 of 608 test files ran (`full-8682cefb/log/`, `junit/`) |
| Concurrency suite, MariaDB 10.11.20 | **149 passed, 0 failed, 0 skipped** (900 assertions), 12:58 → 13:35 (`focused/mariadb-rel-suite6.txt`) |
| Release rehearsal (`staging.sh`, `pass6`) | **Passed**, 10:43 → 10:54: 23 migrations; 515 tables and 42,448 rows before, none lost a row; rollback refused once audit events depend on it; fresh, upgraded and restored schemas identical; restored row counts identical |
| Operations rehearsal (`ops5`) | **Passed**, 13:48 → 13:57 IST: every check had the same outcome as `ops4` |
| Live journey, HumIQ `8682cefb` and RecruitmentEdge `ab1da7e` (both `production` branches), level B | **83 of 83 checks passed**, 13:37 → 13:47 IST |
| Capability evidence check | 288 rows, 270 test files, 270 classes, 4,225 test cases, no problem |
| Pint; `php -l` (5,019 files); compliance catalogue; front-end build | Passed |
| `composer audit`, `npm audit`, HumIQ `8682cefb` and RecruitmentEdge `ab1da7e`; secret scan of the new HumIQ commits | No advisory, 0 vulnerabilities; no secret |

**Notes**
- The release rehearsal's own row-loss count printed a sorting warning, so it could have skipped tables. Every table was compared
  again separately, for `pass5` and `pass6`: none lost a row. The script now sorts first.
- An earlier full run on `8682cefb` the same morning was cut off when the computer restarted (exit 137). It is not counted.
- The live journey used contract 1.1, which is what RecruitmentEdge's `production` sends. HumIQ's 1.2 additions are covered by
  automated tests only (`RecruitmentMastersTest`, `RmsContractFixturesTest`).
- During the live journey another process on the machine loaded RecruitmentEdge's sign-in pages (reads only). No check was affected.
- **Not repeated on `8682cefb`:** the three browser journeys (section A.2, on `59fbb4b9`). Their automated tests passed.

### K.3 What it changes

- The launch decisions in section I stand. Of X1–X7, X1 is done; X2–X7 are the operator's.
- **X2:** 23 migrations run on the server, or 2 if `d07b4d45` was already deployed.
- **X13:** RecruitmentEdge's merge is done; deploying it and the staging rehearsal between two servers are not.
