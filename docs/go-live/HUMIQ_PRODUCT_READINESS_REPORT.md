# HumIQ — final product readiness report

> **Update, 2026-12-19.** GitHub holds HumIQ `8682cefb` and RecruitmentEdge `ab1da7e` (`production`, contract 1.1 included), both pushed by the owner. HumIQ's suites and rehearsals passed on `8682cefb`: launch closure report, [section K](HUMIQ_LAUNCH_CLOSURE_REPORT.md#k-update-2026-12-19-the-pushed-version).
>
> **Launch closure, 2026-12-17/18.** The final code is now HumIQ `db76ea56` and RecruitmentEdge `a4b9333`. The full suite, the MariaDB concurrency suite and the staging and operations rehearsals ran again on `db76ea56` (it fixes a timing fault the full suite found on `59fbb4b9`, D71); RecruitmentEdge's suite ran on `a4b9333` and the live journey on HumIQ `59fbb4b9` with RecruitmentEdge `a4b9333`; the three untested parts of complete rows were done by hand and tested: [HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md). Figures below are the record of `97fc821b` / `0bec080` unless this banner says otherwise.

Status: 2026-12-17. For the owner. One report for the whole HCM programme: the four instructions of 2026-12-14 to
2026-12-16, what was built and changed under them, the evidence, and what still stands between HumIQ and live use.
Final code: HumIQ branch `feature/dec_14_feature`, commit **`97fc821b`**; RecruitmentEdge commit **`0bec080`**.
The MariaDB rehearsals, the concurrency suite, the full suite, RecruitmentEdge's whole suite and the live journey all ran on these two commits.
HumIQ's documents commit `09b52a53` (documents only) is on GitHub as `production`, `main`, `test` and `feature/dec_14_feature`.
Detailed records are in `docs/go-live/` (section 12). To check all of it yourself, use the review pack:
[HUMIQ_LAUNCH_REVIEW_PACK.md](HUMIQ_LAUNCH_REVIEW_PACK.md).

**Is HumIQ completely ready for launch?** **No, not completely.** The software is finished and proven for the agreed
scope, but launch also needs production steps that nobody has done or checked yet:
- deploy `09b52a53` and confirm the server serves it;
- set the audit key, anchor storage and working mail (the SMTP log-in was rejected when last tried, in December);
- run a queue worker and the scheduler;
- take a verified backup;
- pass both release checks.

Before the first India payroll is finalised, a second administrator must also verify the statutory rules. With those
done it is ready for a controlled launch. The RecruitmentEdge connection is optional and is not part of HumIQ's launch.
Section 11 lists the steps; the review pack has a go/no-go sheet.

## 1. Verdict

**HumIQ is ready for its authorised production release, with conditions.** Development of the agreed scope is
complete. Testing, security review and a full rehearsal on production's database engine (MariaDB) are done. What
remains are owner and operations steps (section 9), not missing code.

**HumIQ's readiness does not depend on RecruitmentEdge.** The RecruitmentEdge connection is optional per
organisation: it is technically complete and compatible, proved between the two running systems, and waits for its
own release and a staging rehearsal before any organisation switches it on.

It is **not 100% complete**, and this report does not claim it is:
- 282 of 288 capability rows are complete and verified. The other six need an owner decision, a paid provider, or the
  statutory verification below.
- The RecruitmentEdge hand-over has not run between separate staging servers (none exist).
- The production server itself has not been seen.

| Area | State |
|---|---|
| Development (agreed scope, modules A–O and the product-wide requirements) | **Complete**, with the limitations in section 10 |
| Capabilities | **282 of 288** complete and verified; none missing (section 5) |
| Automated tests | Full suite on `97fc821b`: **4,157 passed, 0 failed, 0 skipped** (section 6) |
| Production database engine (MariaDB 10.11) | **Rehearsed and green**: release, rollback, backup, restore, operations checks, concurrency suite (section 7) |
| Security | No Critical or High finding open; 22 findings handled; dependency audits clean after the 2026-12-17 update (section 8) |
| Statutory | Open regulatory notices answered by corrected versions (EPF v4, TDS v5); verification by a second administrator still to do (M14) |
| RecruitmentEdge integration | **Complete and compatible**: the whole journey and every failure case passed between the two running systems (level B). **Staging (level C) not run**; RecruitmentEdge not released (section 9) |
| Production release | **Owner action.** The owner pushed `09b52a53` to `origin/production` (2026-12-17, checked on GitHub); whether the server runs it is not known here |

## 2. What was asked

| Date | Instruction | In short |
|---|---|---|
| 2026-12-14 | Master execution prompt — HumIQ HCM | One joining rule for every intake channel (manual, bulk upload, RMS), and a formal RMS hand-over contract with document integrity, acknowledgements and reconciliation |
| 2026-12-14 | Master autonomous execution prompt — go-live readiness | Complete the product against the blueprint, close functional and security gaps, test on a real database, and produce the go-live document set |
| 2026-12-15/16 | Final acceptance closure | Full suite on the final code; reconcile the eight open capability rows; asset access scope; the organisation on audit events; MariaDB staging; executable runbook checks; operations verification; RMS 1.1 reconfirmed; documents updated. Added: documents and letters complete, with e-signature |
| 2026-12-16 | Final RecruitmentEdge integration readiness closure | One final commit per repository; RMS contract 1.1 verified; the full journey and failure cases between two systems, and on staging where it exists; acknowledgements, monitoring, recovery; HumIQ's lifecycle independent of RMS; reconciled documents and an integration acceptance report. Added: fix the statutory issues |

Authority given by the owner: decide product questions by best practice and record the reasoning; commit on the
development branch. Never push, deploy, or touch production.

## 3. What was added (new features)

### Joining and intake
- **One joining rule.** Every channel (manual entry, bulk upload, RMS) creates an *upcoming joiner*, never an active
  employee. Joining is confirmed through one gate, and each organisation chooses what that gate requires. A direct hire
  entered on or after their joining day is exempt, and the exemption is recorded.
- **Joining approval** through the workflow engine: HR requests it, or it starts automatically when the joiner is
  added.
- **Pre-boarding sign-in.** Joiners sign in before day one, with a restricted role and a short list of pages.
- **Hand-over reporting**: a hand-over dataset and pipeline report, whose rows follow the real joining day.

### RMS integration (contract 1.1, both repositories)
- RMS sends **`candidate.handed_over`** with a hand-over reference, documents with origin and SHA-256, and links valid
  at most 24 hours.
- HumIQ answers with **acknowledgements**: employee created, on hold, rejected, document correction requested, joining
  date changed, joined, not joined.
- A **status endpoint**, and daily **reconciliation** on the RMS side.
- Retries are byte-identical with the same idempotency key, and every receiver deduplicates.
- **No shared database or credentials in either direction**: HTTPS, API keys and signed webhooks only.

### Time and leave
- **Half-day holidays**: the holiday half is paid; the other half is worked or taken as leave.
- **Hourly leave** in hours inside the shift. It is excused in attendance like short leave and is never a loss-of-pay
  day by itself.

### Payroll and compensation
- **Salary payment reconciliation**, one payment line per employee per closed run:
  - bank response upload, with a preview before anything is applied;
  - re-issue of failed transfers, and holds;
  - optional separation of duties.
- The run's figures are never changed by a bank response.

### Exit
- **Notice buy-out and waiver** decisions feed the final settlement.

### Managers and workflow
- **Manager change requests**: promotion, transfer and manager change, requested by a manager and approved by someone
  else.
- **Department head approver.** Departments carry a head, and workflows can route to the subject's department head.
- New built-in roles: **Finance** and **Department Head**.

### Documents and letters
- **Restricted document types**: medical, background check, disciplinary and others can be limited to named roles, in
  lists, downloads and notifications alike.
- **Retention per document type**, and **legal holds**.
- **E-signature for issued letters** (HumIQ's own simple electronic signature):
  - up to six signers in order, each typing their name and agreeing to a versioned consent text;
  - the letter's fingerprint is checked before every signature, and a changed letter is refused;
  - a signed copy with an evidence certificate is produced;
  - declines need a reason, requests expire, and revoking the letter cancels the signing.
  - A REST adapter is ready for an external provider (for example Aadhaar eSign) once one is contracted.

### Talent, service and assets
- **Internal openings** and applications.
- **Skill matrix.**
- **Asset loss liability.**
- **Grievance escalation** and history.
- **Fixed-term contract extensions.**
- **IT access items** in onboarding.
- **Alumni feedback.**
- **Managers' monthly team register.**

### Audit, operations and release
- **Keyed audit chain**:
  - every audit event is signed with a secret key;
  - chain heads are anchored daily to storage outside the database;
  - key rotation never orphans old events.
- **The organisation at the time** (company, department, location) is kept on every audit event and sealed into its
  signature. A transferred person's history stays correct.
- **Operations tools**: error tracking and alerts, a failed-jobs screen, scheduler and worker heartbeats, and
  `humiq:backup` with verification and retention.
- **One release check**, `humiq:release:check --stage=before / after`. It turns every runbook prerequisite into a
  pass/fail line: database engine and settings, a verified backup within 12 hours, the audit key and anchor storage,
  worker and scheduler, mail, failed notifications and webhooks.

## 4. What was changed or fixed

| Area | Change |
|---|---|
| Asset access | The asset register, details, search, edits, request fulfilment and reports follow the reader's company, location and department limits. Organisation-wide access stays only with readers an administrator gives no limit (D52 revised) |
| Audit history | "Changes in a department" now uses the department at the time of each change (D48 revised); older events verify exactly as before |
| API keys | A key's scopes can never exceed the rights of the person who issued it |
| Integration reads | Reading a connection's events needs a key bound to that connection |
| Leavers | Sign-in ends after the last working day, not when the exit case closes |
| Reports | The export right is checked on every export, including scheduled ones; the asset report follows the reader's scope |
| Notifications | Never recorded "sent" when nothing was sent: no provider (SMS, WhatsApp, push), or a demo address on production. Restricted documents notify only people who may open them |
| Release check e-mail | A test e-mail that never reached the mail server is a failure, not a pass |
| Audit rollback | Rolling back the release's audit migrations is refused once events depend on them; previously a rollback destroyed the chain's evidence |
| MariaDB behaviour | MariaDB names a "deadlock loser" where MySQL waits. Seven steps now retry safely instead of failing: sign-up link, sign-up recovery, compensation steps, payroll finalisation, tenant-deletion claim and cancel (D57, D59, D63). MariaDB is accepted by the configuration checks (D58) |
| Dependencies | 19 Composer advisories and 1 npm advisory removed, then 2 FPDI advisories (fpdi 2.6.11), then 34 published 2026-12-10 → 16 in Symfony and nette (8 high: an uploaded file pointed at a server file, a signed link changed, e-mail headers or HTML exhausting memory), fixed by patch releases (`2cb7fb95`, S21); then on 2026-12-17 a Guzzle advisory published that night (high, not reachable on PHP-FPM), fixed by Guzzle 8.8.1 (`97fc821b`, S22). Both audits are clean |
| Hard-coded figures | An architecture test now refuses statutory figures (PF, ESI, bonus, gratuity rates, ceilings, tax limits) in calculation code (D56) |
| Statutory: September 2026 PF | The PF wage ceiling rose from ₹15,000 to ₹25,000 on 17 September 2026. EPF v4 splits that month by days, each part on its own ceiling, as EPFO's FAQ works it; before, the month-end version applied to the whole month (D64) |
| Statutory: tax year 2026-27 | TDS v5 shows the Income-tax Act, 2025 sections (s.123 for the old 80C …) on declarations, Form No. 124, payslips and the website calculator; earlier years keep the 1961 names. Declared home-loan interest now counts; it never did (D65) |
| Statutory: Assam PT | 2025 slabs and the above-60 exemption (D66) |
| Statutory: verification | The seven open regulatory notices each map to a corrected version; a worksheet turns the second administrator's verification into a checklist |
| Statutory: pack loading on MariaDB | Two new versions' source texts were longer than their column; the MariaDB rehearsal stopped at seeding, where SQLite tests had passed. Shortened, and a test now checks every pack field against its column (`520eed09`) |
| RecruitmentEdge hand-over | Found in the live journey and fixed: a document whose link expired now recovers when the hand-over is re-sent (D1); a replay is always audited (D3, S20); RecruitmentEdge shows a re-sent hand-over's state within 30 s (D2) and lists hand-overs needing attention on one page (G1). RecruitmentEdge's dependency update (S21) and its whole suite then found two RecruitmentEdge defects, fixed: a wrong MFA code at sign-in ended in a server error under Filament 5.12 (D4), and the read-back job lacked the retry settings its queue contract requires (D5) |

Decisions behind every change are recorded as D1–D66 in `docs/hcm-programme/decision-log.md`.

Also in this release, from other work on the same branch: upload approvals in the Inbox, undo of an attendance upload,
"where it stands" on every upload, the sign-in page keeping its branding, and a `deploy.sh` that reloads PHP and checks
that the website serves the new release. These were tested in the same full-suite runs.

## 5. Capability completion

288 rows (271 scope bullets and 17 requirement rows):

| Status | Rows | Which |
|---|---|---|
| Complete and verified | **282** | — |
| Partially implemented | 2 | A-04: plans observed, not enforced (by design; the owner switches enforcement on). G-07: monthly pay periods only (D27) |
| Blocked by an external dependency | 1 | PW-NTF-13: SMS, WhatsApp and push need a paid provider |
| Requires authorised production action | 3 | G-12, G-22, G-23: the India statutory rule packs must be verified by a second administrator (M14) |
| Implemented but not verified / Not implemented | 0 | — |

**None of the six blocks the release.** G-12, G-22 and G-23 block the first India payroll finalisation, and HumIQ
enforces that itself.

## 6. Test evidence

| Run | Code | Result |
|---|---|---|
| **Full suite** (Unit + Feature, 24 shards, SQLite) | `97fc821b` | **4,157 passed, 0 failed, 0 skipped (72,205 assertions, 3 h 33 min)** |
| Concurrency suite on **MariaDB 10.11.20** | `97fc821b` | **148 passed, 0 failed, 0 skipped (899 assertions, 38 min)** |
| MariaDB staging rehearsal | `97fc821b` | **Passed**: the release as `deploy.sh` runs it (21 migrations, no table lost rows), audit chains verified, rollback refused once events depend on it, fresh install and restore identical |
| Operations rehearsal | `97fc821b` | **Passed**: release check refuses a release without a verified backup, keyed audit events and anchors verify, the test e-mail arrives and a reserved address is refused, a worker delivers mail, a mail outage is retried then recorded as failed and counted, scheduler and worker heartbeats pass; readiness fails only on the staging copy's own settings, as it must |
| RecruitmentEdge whole suite (`tests/Unit` + `tests/Feature`, SQLite) | RMS `0bec080` | **3,098 passed, 0 failed (51,264 assertions)** |
| Live journey between the two systems (level B) | HumIQ `97fc821b` and RMS `0bec080` (2026-12-17) | **16 of 16 steps and every failure case passed; no code changed; no 5xx on either side** |
| Live journey, second run | HumIQ `2cb7fb95` and RMS `77875ed` (2026-12-17, before the last updates) | 16 of 16 steps and every failure case passed; no code changed |
| Live journey, first run | HumIQ `9aad016c` and RMS `3735b6d`, with the fixes now in `1f58eb3e` / `dcadd96` | 16 of 16 steps and every failure case passed |
| Dependency audits | HumIQ `97fc821b`, RMS `0bec080` | `composer audit` no advisories; `npm audit` 0 vulnerabilities (both) |

Earlier runs, each on its own commit: full suite on `41b5ed58` 4,156 of 4,157 and on `108b6e12` 4,133 of 4,134 (one
test defect each, fixed); MariaDB concurrency suite 148 of 148 on `2cb7fb95`, `108b6e12` and `9aad016c`; MySQL 8.4 concurrency suite 148 (2026-12-15).

No test was deleted, skipped or weakened to pass. Where a test was changed, the intended behaviour was checked first.
Every run log is listed in [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md).

## 7. MariaDB staging and operations rehearsal

Production runs MariaDB. A private MariaDB 10.11.20 server, with fictional data only, rehearsed the release as
`deploy.sh` runs it.

**Release:**
- The production state was 515 tables and 41,290 rows (final run on `97fc821b`). The 21 release migrations all ran, and no table lost
  rows.
- The audit chains verify.
- A fresh install has the same schema as the upgraded copy.

**Rollback:**
- Rolling the schema back after the release is refused, by design (D60).
- On a fresh install, the rollback returns exactly to the old schema.

**Backup and restore:** the backup restores with identical row counts, and the restored copy migrates to the same
schema.

**Operations checks** (mail went to a local test mail server; nothing left the machine):
- The release check fails without a backup and passes after a verified backup.
- Audit events are signed with the key of their own, anchored to separate storage, and verify.
- The test e-mail arrives, and a demo or reserved address is refused rather than reported as delivered.
- A notification goes through a real queue worker and is delivered. With the mail server down, it is retried, then
  recorded as failed and counted by the after-release check.
- Worker and scheduler heartbeats pass while they run, and the check fails when the scheduler stops.

This rehearsal found four problems, all fixed before the final run:
1. the false mail pass;
2. the rollback that destroyed audit evidence;
3. demo e-mail logged as "sent";
4. a worker started without the documented memory flag.

## 8. Security

- **Findings:** 22 handled (S1–S22). All fixed or built closed except S12, which is accepted: the Content-Security-
  Policy covers framing only, and a script policy is planned after go-live.
- **Open Critical or High findings:** none.
- **Dependencies (S21, S22):** the audit of 2026-12-16 night found advisories published in the preceding week: HumIQ 34
  (Symfony, nette; 8 high), fixed in `2cb7fb95`; RecruitmentEdge 130 Composer (19 high) and 5 npm build-tool
  (2 critical), fixed in `77875ed`. On 2026-12-17 a Guzzle advisory (high; a request's `Proxy` header used as the
  proxy on CLI application servers, not reachable on PHP-FPM) was fixed by Guzzle 8.8.1 in both (`97fc821b`,
  `2b6b176`). Both audits are clean on the final commits.
- **Secrets:** none in the repository or its commits; scanned before each commit.
- **Not done:** a third-party penetration test and a load test.

## 9. RecruitmentEdge integration readiness

Evidence levels: A automated tests · B two running systems on one machine · C separate staging servers · D production.

| | State |
|---|---|
| HumIQ side | Done (A, B). In `origin/production` with the closure fixes (`09b52a53`) |
| RecruitmentEdge side | Done (A, B) at `0bec080`, pushed to its `feature/dec_14_feature` (2026-12-17) but **not merged or released**; its `origin/production` (`17274e4`) lacks contract 1.1 and still carries the dependency advisories |
| Compatibility | Shared signed fixtures identical in both repositories; the 16-step journey and every failure case passed live (B) |
| Staging (C) | **Not run**: no HumIQ staging server, no confirmed RecruitmentEdge staging server, no credentials |
| Production (D) | Not done; no organisation uses the formal hand-over |

Before an organisation switches to the formal hand-over: merge RecruitmentEdge `0bec080` into its `production` and
release it, release HumIQ's final commit, pass the staging rehearsal ([HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md)), create the
production pair, and record the owner's written approval (runbook §8). Until then organisations keep the "on
acceptance" trigger. Full report: [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md).

## 10. Remaining limitations

**Product:**
- Monthly pay periods only.
- Plans are not enforced, and payments run in test mode.
- SMS, WhatsApp and push have no provider.
- Letters use a simple electronic signature. There is no Aadhaar eSign or digital-certificate signing until a provider
  is contracted.
- Hourly leave cannot be encashed.
- No split shifts.
- No automatic matching of people to internal openings.
- The Content-Security-Policy covers framing only.

**Verification:**
- No load test, penetration test, or browser end-to-end tests.
- The production server and a hand-over between separate staging servers are unverified.

**Operations:**
- **Mail.** The SMTP credentials (local and production) were rejected in December 2026: mail must be fixed before
  go-live.
- **Rollback.** A code rollback across this release shows a boundary in the audit check, so fix forward.
- **Backups.** Dumps must be copied off the host.

All of them, with what each means for a customer: [HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md).

## 11. What must happen before go-live (owner and operations)

1. **Push the final commits.** Done by the owner (2026-12-17): `origin/production` is `09b52a53`. Push this documents
   update too.
2. **Production settings:**
   - `HUMIQ_AUDIT_CHAIN_KEY`;
   - audit anchors on storage the application cannot rewrite;
   - working SMTP credentials.
   `humiq:release:check --stage=before --mail-to=<operations mailbox>` must pass, and the test e-mail must arrive.
3. **Release by the runbook:**
   - a verified backup;
   - `deploy.sh`;
   - `humiq:release:check --stage=after`.
   `deploy.sh`'s last step must print "OK: … serves release …". Nobody here can see whether production already runs
   `09b52a53`.
   A queue worker (with `--memory=512`) and the scheduler (cron, `schedule:run` every minute) must run; production had
   no worker in December.
4. **After the release:** a platform administrator resolves the seven regulatory notices (runbook §2.6).
5. **Before the first India payroll is finalised:** a second administrator verifies the statutory versions in use
   (M14), following the worksheet.
6. **Before an organisation switches to the RecruitmentEdge hand-over:** section 9.
7. **Before the first large organisation is onboarded:** a load test on staging.

## 12. Commits and records

HumIQ `feature/dec_14_feature`:
- **Programme:** `15a7ab62`, `5efbe98a`, `07665cef`, `6ca08f56`, `96aa8dc0`, `acb266f2`, `9a209464`, `57d29c22`,
  `803c3582`, `6647ad76`, `d15825cc`.
- **Acceptance closure:** `aaf69e5b`, `9d84b08d`, `bb5838d4`, `b609e1de`, `a26e4d0d`, `108b6e12`, `50f44373`,
  `43de6c15`, `9aad016c`.
- **Integration readiness closure:** `1f58eb3e` (D1, D3, intake channels test), `91244880` (statutory D64–D66),
  `520eed09` (pack fields fit their columns), `2cb7fb95` (dependency security update), `6f3d4dee`, `2c4799ef`, `41b5ed58` and `7b7e1894` (test fixes),
  **`97fc821b` (Guzzle 8.8.1; final code)**, then the documents commit.
- **Other work on the branch:** `51ac33b3`, `eaf32fcd`, `39c459ca`, `1e3d1c50`.
- **Documents:** `09b52a53` (final figures); then this update (push status, launch review pack).
- **On GitHub** (checked 2026-12-17 15:45): `production`, `main`, `test` and `feature/dec_14_feature` are all `09b52a53`.

RecruitmentEdge `feature/dec_14_feature`: `92c55d0`, `3735b6d`, `dcadd96`, `b05ee80`, `77875ed` (dependency
security update), `2b6b176` (Guzzle 8.8.1), **`0bec080` (entitlement test; final)**. On GitHub its
`feature/dec_14_feature` is `0bec080` (pushed 2026-12-17); its `main` (`7cbc668`) and `production` (`17274e4`) are not.

| Record | File |
|---|---|
| Launch review pack: go/no-go, roadmap cross-check, how to verify | [HUMIQ_LAUNCH_REVIEW_PACK.md](HUMIQ_LAUNCH_REVIEW_PACK.md) |
| Closure answers, item by item | [HUMIQ_OWNER_ACCEPTANCE_REPORT.md](HUMIQ_OWNER_ACCEPTANCE_REPORT.md) |
| RecruitmentEdge integration acceptance | [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) |
| Staging rehearsal procedure | [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) |
| Statutory verification worksheet | [india-statutory-verification-worksheet-2026-12.md](../compliance/india-statutory-verification-worksheet-2026-12.md) |
| Programme report of 2026-12-15 | [HUMIQ_FINAL_ACCEPTANCE_REPORT.md](HUMIQ_FINAL_ACCEPTANCE_REPORT.md) |
| Capabilities, row by row | [HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md) |
| Tests and logs | [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) |
| Security | [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md) |
| RMS | [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md) |
| Release steps and rollback | [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) |
| Limitations | [HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md) |
| Plan of record | [HUMIQ_MASTER_ROADMAP.md](HUMIQ_MASTER_ROADMAP.md) |
| Decisions D1–D66 | [docs/hcm-programme/decision-log.md](../hcm-programme/decision-log.md) |
