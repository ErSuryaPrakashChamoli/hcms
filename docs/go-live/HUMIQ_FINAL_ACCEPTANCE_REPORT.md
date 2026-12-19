# HumIQ — final acceptance report

> **Update, 2026-12-19.** GitHub holds HumIQ `8682cefb` and RecruitmentEdge `ab1da7e` (`production`, contract 1.1 included), both pushed by the owner. HumIQ's suites and rehearsals passed on `8682cefb`: launch closure report, [section K](HUMIQ_LAUNCH_CLOSURE_REPORT.md#k-update-2026-12-19-the-pushed-version).
>
> **Launch closure, 2026-12-17/18.** The final code is now HumIQ `db76ea56` and RecruitmentEdge `a4b9333`. The full suite, the MariaDB concurrency suite and the staging and operations rehearsals ran again on `db76ea56` (it fixes a timing fault the full suite found on `59fbb4b9`, D71); RecruitmentEdge's suite ran on `a4b9333` and the live journey on HumIQ `59fbb4b9` with RecruitmentEdge `a4b9333`; the three untested parts of complete rows were done by hand and tested: [HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md). Figures below are the record of `97fc821b` / `0bec080` unless this banner says otherwise.

Status: 2026-12-15, closed out on 2026-12-16 by [HUMIQ_OWNER_ACCEPTANCE_REPORT.md](HUMIQ_OWNER_ACCEPTANCE_REPORT.md)
(final code `97fc821b`, after the RecruitmentEdge integration readiness closure: full suite, MariaDB verification,
operations rehearsal, e-signature, statutory closure, final recommendation).
Where the two differ, the owner acceptance report holds; this report stays as the record of 2026-12-15. For the owner
and the release reviewer. Branch `feature/dec_14_feature`, commits listed in section 17. This report itself pushed,
merged or deployed nothing; the owner later pushed the branch to `origin/production` (owner acceptance report §12).

## Where the product stands

| Stage | State |
|---|---|
| **Development complete** | **Yes** for the agreed scope (modules A–O and the product-wide requirements), with the limitations in section 13 |
| **Testing complete** | **Yes, for automated testing in this environment** (updated 2026-12-16): full suite on the final code, concurrency suite on MySQL 8.4 and MariaDB 10.11.20, MariaDB staging rehearsal with operations checks, both repositories' contract tests, and a live hand-over between two running systems on one machine. Not covered: load, browser end-to-end, penetration test, the production host |
| **Release-ready** | **Ready with conditions**: the production steps in section 16 must be run and checked by someone with production access; India payroll cannot be finalised in production until the statutory rule packs are verified (M14) |
| **Production deployment complete** | **Not confirmed.** This work deployed nothing. The owner pushed the branch to `origin/production` (now `09b52a53`, 2026-12-17); whether production was deployed from it is not known here (owner acceptance report §11, §12) |

## 1. Executive summary

HumIQ covers the full scope asked for: platform administration, organisation, lifecycle, pre-boarding and onboarding,
attendance, leave, payroll, documents and letters, performance, learning, career and talent, self-service, services and
grievances, assets, exit and alumni, plus configuration, roles, audit, notifications and reporting. Of 288 capability
rows, 280 are complete and verified by tests; none is missing.

This programme added one joining rule for all three intake channels (manual, bulk import, RMS), the formal RMS
hand-over (contract 1.1, both repositories), hourly leave, per-employee salary payment reconciliation, a department-head
approver with Finance and Department Head roles, document access restrictions, and the smaller capabilities in section
4. It fixed 13 security findings and accepted one low one (no Critical or High finding is open), and brought Composer
and npm audits to zero advisories.

Testing: the full suite ran 4,088 tests, 4,087 passed. The one failure was a real defect (the backup command could
write into the application's storage during tests); it was fixed and re-run green. The MySQL concurrency suite (148
tests) and the migration replay on MySQL 8.4 pass, as do RecruitmentEdge's two regression runs (227 and 273 tests).

Go-live is recommended with conditions (section 18). The main ones: run the release on the production host with the
runbook, verify the India statutory rule packs (a second administrator), and rehearse the RMS hand-over on staging
before any organisation switches its connection to it.

## 2. Capability matrix

Full matrix: [HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md) (one row per scope item, with evidence).

| Status | Rows |
|---|---|
| Complete and verified | 280 |
| Implemented but not fully verified | 1 (avoid unnecessary hardcoding: a principle, spot-checked) |
| Partially implemented | 3 (plans observed, not enforced; monthly pay periods only; audit events do not store the organisation of the moment) |
| Not implemented | 0 |
| Blocked by an external dependency | 1 (SMS, WhatsApp and push providers) |
| Requires authorised production action | 3 (India statutory rule verification, M14: statutory deductions, bonus, rule validation) |
| **Total** | **288** |

No status was given from code alone: "Complete and verified" needs a test that exercises the behaviour.

## 3. Modules completed

| Module | State | Open item |
|---|---|---|
| A. Platform administration | Complete | Plans observed, not enforced (by design; the owner switches enforcement on); payments in test mode |
| B. Organisation | Complete | — |
| C. Employee lifecycle | Complete | — |
| D. Pre-boarding and onboarding | Complete | — |
| E. Attendance | Complete | Split shifts and pull-mode devices after go-live |
| F. Leave | Complete | Hourly leave not encashable (K8) |
| G. Payroll and compensation | Complete except two items | Monthly pay periods only (D27); statutory rule verification (M14) before the first production payroll close |
| H. Documents and letters | Complete | No e-signature provider |
| I. Performance | Complete | — |
| J. Learning | Complete | — |
| K. Career, talent and succession | Complete | No automatic matching to internal openings |
| L. Self-service | Complete | — |
| M. Services and grievances | Complete | — |
| N. Assets | Complete | Register screens organisation-wide (D52, K15) |
| O. Exit and alumni | Complete | — |
| Product-wide (configuration, roles, audit, notifications, reporting) | Complete except three items | Hardcoding principle spot-checked; audit filter is "Department now" (D48); no SMS / WhatsApp / push provider |

## 4. Features implemented in this programme

| Feature | What it does | Decisions |
|---|---|---|
| One joining rule | Every channel creates an **upcoming joiner**, never an active employee; joining is confirmed through one gate (`JoiningReadiness`, `ConfirmJoiningAction`) whose requirements each organisation switches on; direct hires on or after their joining day are exempt and the exemption is recorded | D1, D2, D6, D10, D11 |
| Joining approval | Workflow-based approval before joining, requested by HR or started when the joiner is added | D7, D24 |
| Formal RMS hand-over (contract 1.1) | `candidate.handed_over` with hand-over reference, documents with origin and SHA-256, acknowledgements (`employee.created`, on hold, rejected, correction requested, joining date changed, joined, not joined), status endpoint | D3–D5, D8, D9, D12 |
| Pre-boarding sign-in | Joiners sign in before day one with a capped permission set and a page allow-list | D21 |
| Hand-over reporting | Hand-over dataset and pipeline report; rows follow the real joining day | M4 |
| Half-day holidays | The holiday half is paid, the other half is worked or on leave | D20 |
| Notice buy-out and waiver | Decisions on the exit case feed the final settlement | Phase 13 doc |
| Operability | Error tracking and alerts, failed-job screen, scheduler heartbeats, `humiq:backup` with verify and retention, API deprecation policy | D25, D26 |
| Keyed audit chain | HMAC-signed audit events, daily anchors to a separate disk, safe key rotation, sanctioned resets | D22, D28 |
| Manager change requests | Promotion, transfer and manager change requested by managers, approved by someone else; letters drafted (off) | Phase 3 doc |
| Document governance | Restricted document types, retention per type, legal holds | Phase 6 doc, D49 |
| Hourly leave | Leave in hours inside the shift, excused in attendance like short leave, never a loss-of-pay day by itself | D36–D40 |
| Salary payment reconciliation | One payment line per employee per closed run, bank response upload with preview, re-issue of failed transfers, holds, optional separation of duties | D41–D47 |
| Department head approver | Departments carry a head; workflows route to the head of the subject's department; Finance and Department Head roles | D50 |
| Talent and service depth | Internal openings and applications, skill matrix, asset loss liability, grievance escalation and history, fixed-term contract extensions, IT access onboarding items, alumni feedback, managers' monthly team register | Phase docs |

## 5. Features improved

| Area | Improvement |
|---|---|
| API keys | A key's scopes are capped by the issuer's own rights (D14) |
| Notifications | Channels without a provider are recorded "Not sent (no provider)", never "sent" (D15); restricted documents notify only people who may open them (D49) |
| Reports | Export right checked in the service, including scheduled runs (D16, D19); asset report follows the reader's scope (D51) |
| Leavers | Sign-in ends after the last working day (D17) |
| Change history | Filters by department say "Department now" (D48) |
| Roles | Asset Admin can complete IT access onboarding items (D29) |
| Integration reads | Event and hand-over reads need the key bound to that connection (D12) |

## 6. Architecture changes

Details: [HUMIQ_ARCHITECTURE.md](HUMIQ_ARCHITECTURE.md) §4, §5, §7 and [HUMIQ_TECHNICAL_DECISIONS.md](HUMIQ_TECHNICAL_DECISIONS.md).

- Intake: the three channels share one foundation (upcoming joiner + joining gate in the lifecycle engine); the RMS
  hand-over is a contract, not a database link.
- Audit: keyed chain (`AuditChainKey`), external anchors (`AuditAnchors`), verifier that accepts rotated keys.
- Payroll: payment lines (`PayrollPayments`) beside the run; the run's figures are never changed by bank responses.
- Documents: access by document type (`DocumentAccess`), applied to queries, policies, notifications and downloads.
- Workflow: new approver type `department_head` resolved through the department tree.
- No change to tenancy, the permission model or the deployment topology.

## 7. Database changes

19 migrations, all additive (nullable columns, new tables, indexes); no data is rewritten and nothing is dropped. List
and rollback: [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) §2.1. New tables: exit notice decisions, asset
liabilities, grievance history, platform errors, employment change requests, internal openings and applications,
contract extensions, alumni feedback, payroll payment lines.

## 8. Security improvements

Details: [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md).

| | |
|---|---|
| Findings fixed | 13 (S1–S11, S13, S14): API key scope ceiling, false "sent" records, leaver sign-in, export checks, cross-connection reads, keyed audit chain, APP_KEY rotation, demo reset false alarm, restricted documents, pre-boarding sign-in, dependency advisories, restricted documents in notifications, asset report scope |
| Accepted | 1 (S12): no script Content-Security-Policy (Filament and Livewire need inline scripts); clickjacking covered |
| Open Critical / High | None |
| Dependencies | `composer audit`: no advisories; `npm audit`: 0 vulnerabilities (updates within the existing version ranges, no major upgrades) |
| Secrets | No secret in the repository or the commits of this programme (scanned before each commit) |

## 9. RMS integration status

Details: [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md).

| | |
|---|---|
| Contract | 1.1, both sides built: HumIQ (this branch) and RecruitmentEdge (its `feature/dec_14_feature`, commit `92c55d0`, not pushed) |
| Boundary | Separate products and databases, no shared credentials; RMS reaches HumIQ only over signed HTTPS with a bound API key; HumIQ never queries RMS (architecture test) |
| No premature employee | A hand-over creates an upcoming joiner only; joining needs HumIQ's own confirmation through the joining gate |
| Cross-repository proof | Both suites test against the same four committed fixtures (byte-identical): HumIQ accepts RMS's exact signed request and refuses it if one byte changes; RMS handles HumIQ's acknowledgements in exactly the shape HumIQ sends |
| RecruitmentEdge tests | 227 (API and contract) and 273 (tenancy, joining, documents, security, audit) passed; its migration replayed on MySQL 8.4 |
| Manual hire and bulk import | Independent of RMS and tested on their own |
| Not done | No live run between two deployed systems; existing connections must subscribe their receiver to the three new acknowledgement events (D4); the RMS release is separate |

End-to-end integration between two running systems is **not** claimed: it needs a staging rehearsal (section 16).

## 10. Automated test results

Details: [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md).

| Suite | Where | Result |
|---|---|---|
| Full suite (Unit + Feature, 24 shards) | SQLite, commit `803c3582` | **4,087 passed, 1 failed, 0 skipped** of 4,088 (71,355 assertions, 2 h 46 min) |
| The failure, fixed (`6647ad76`), with the operations and architecture suites | SQLite | **208 passed** |
| Concurrency suite (`tests/MySql`) | MySQL 8.4.13 | **144 passed, 1 failed, 3 skipped**; the failed file re-run after correcting an outdated expectation: **3 passed**; the 3 skipped run with their database: **3 passed** |
| Migration replay | MySQL 8.4.13 and SQLite | Passed (section 11) |
| RecruitmentEdge | SQLite; migration on MySQL 8.4.13 | **227** and **273 passed**; migration replay passed |
| Front end, dependencies, style | — | Build passes; `npm audit` 0, `composer audit` none; Pint passes |

Every failure found on the way, with its cause and fix, is listed in the test report (§6). No test was deleted,
skipped or weakened to pass.

## 11. Migration and database verification

On MySQL 8.4.13 (private test server): fresh install of all 296 migrations; production seed twice with identical row
counts; rollback of exactly this release's 19 migrations and re-apply; reset of all 296 and migrate again; 0 pending;
schema identical to the fresh install after each round. Two older `down()` methods could not run on MySQL (a foreign
key's index); both were fixed. On SQLite: the same, except the full reset, which SQLite cannot do for 70 older
migrations. RecruitmentEdge's new migration: fresh, rollback and re-apply on MySQL with an identical schema. **Not run on
MariaDB**, production's engine: the release's backup step covers it (K31).

## 12. Performance findings

- No N+1 by lazy loading on any tested path: outside production a lazy load is an error (`Model::shouldBeStrict`), and
  the full suite runs with it on.
- Concurrency: the MySQL suite runs payroll, billing, hand-overs, approvals and numbering with parallel writers; one
  result per action under every race (section 10).
- New work is sized for the product's scale: closing a run inserts one payment line per employee in the same
  transaction, with one audit event for the run (not one per employee); bank responses are checked in memory and
  applied in one transaction.
- Master workbooks at volume (1,000 rows) are measured on MySQL by `WorkbookMySqlTest` (section 10).
- The slowest automated tests are whole-product sweeps (every scheduled command, every screen, every register: 2½–6
  minutes each on the test laptop); 9 of 4,088 tests take over a minute.
- **Not measured**: load, response times under concurrent users, MariaDB query plans. Run a load test on staging before
  onboarding the first large organisation (K33).

## 13. Remaining limitations

Full list: [HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md). The ones that matter for go-live:

- Pay periods are monthly only (D27).
- India statutory rule packs are in force but not verified by a second administrator; production refuses to finalise
  payroll on unverified rules until they are (M14).
- SMS, WhatsApp and push have no provider: they are recorded as not sent.
- Commercial plans are observed, not enforced.
- No script Content-Security-Policy (S12).
- The change history filters by the organisation people are in now, not then (D48).
- Not tested here: MariaDB (production's engine), browsers end to end, load, a third-party penetration test, live HTTP
  between RMS and HumIQ.

## 14. External dependencies

| Dependency | State |
|---|---|
| RecruitmentEdge (RMS) release with contract 1.1 | Built and tested in its repository on its own development branch, not released |
| Statutory compliance reviewer (second administrator) | Needed for M14 |
| SMS / WhatsApp / push providers | Not chosen; paid services, not activated |
| Payment provider live mode (Razorpay) | Test mode only; live activation is a paid external step |
| Off-database anchor disk for the audit chain | Must be provisioned on the production host |
| Mail (SMTP) | The credentials were last seen refused, locally and on production (2026-12-04); mail failures never stop work, but mail is not delivered until they are fixed |

## 15. Deployment readiness

Runbook: [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) (environment, migrations, permissions, behaviour
changes to announce, steps, checks after release, rollback).

| Check | State |
|---|---|
| Code | Development complete on `feature/dec_14_feature`; not merged to `main` or `production` |
| Migrations | Additive; replayed fresh, rolled back and re-applied on SQLite and MySQL 8.4 (section 11); not run on MariaDB |
| Front-end build | `npm ci` and `npm run build` pass; `npm audit` 0 vulnerabilities; `composer audit` no advisories |
| Configuration | New settings default to today's behaviour, except the behaviour changes the runbook lists for announcement (§2.3) |
| Backups | `humiq:backup` built and tested; nightly run is opt-in and must be scheduled on the host |
| Rollback | `migrate:rollback --step=19` plus the previous code; export new tables first if they hold data |

## 16. Production actions that need the owner's authorisation

Nothing below has been done.

1. Push `feature/dec_14_feature` and merge it to `main` and `production` (RecruitmentEdge: its own branch, same way).
2. Announce the behaviour changes to each organisation's HR administrators (runbook §2.3), and list the leavers whose
   sign-in will end at the first 04:00 run (runbook §3 step 2).
3. Take and verify a backup on the production host (`php artisan humiq:backup`, then `--verify=<file>`), copied off the host.
4. Set `HUMIQ_AUDIT_CHAIN_KEY` (or accept the key derived from `APP_KEY`) and `HUMIQ_AUDIT_ANCHOR_DISK`, and provision that disk.
5. Run `./deploy.sh --yes` on the production host (runs the 19 migrations and the role and permission sync).
6. Run the checks after release (runbook §4): configuration, readiness, pending migrations, audit verify and anchor,
   heartbeats, errors, dependency audits, the Payments tab of the latest closed run.
7. Verify the India statutory rule packs with a second administrator (M14) before the first production payroll close.
8. Schedule the nightly backup and the anchor job on the host.
9. Confirm the production database engine version (MariaDB 10.11 or later) and rehearse one restore.
10. Before an organisation switches its RMS connection to the formal hand-over: release RMS, rehearse on staging, then
    subscribe the receiver to the new acknowledgement events.
11. Fix the SMTP credentials on the server.

## 17. Git branch and commit details

State on 2026-12-15. Nothing was pushed, merged or deployed by this programme. Since then the owner pushed
everything: HumIQ `09b52a53` and RecruitmentEdge `0bec080` (2026-12-17; owner acceptance report §12).

**HumIQ** (`hcms`), branch `feature/dec_14_feature`. On the remote: `07665cef` (pushed by the owner; it holds the
programme's earlier work, M0–M8 and M10–M11, with `15a7ab62` and the `production` merge `5efbe98a`). Local commits on
top, not pushed:

| Commit | Content |
|---|---|
| `6ca08f56` | Security updates: Composer and npm advisories to zero |
| `96aa8dc0` | Hourly leave (D36–D40) |
| `acb266f2` | Per-employee salary payment reconciliation (D41–D47) |
| `9a209464` | Go-live review fixes: department head, restricted-document notifications, asset report scope (D28, D29, D48–D51) |
| `57d29c22` | MySQL verification fixes: full migration reset, hand-over race expectation |
| `803c3582` | RMS contract 1.1: HumIQ tested against RecruitmentEdge's committed fixtures |
| `6647ad76` | Backups: default folder from config, isolated in tests |
| (next) | This document set (`docs/go-live`, `docs/hcm-programme`) |

**RecruitmentEdge**, branch `feature/dec_14_feature` (no upstream set): `92c55d0` "HumIQ contract 1.1, RMS side" on top
of `7cbc668`, not pushed.

## 18. Go-live recommendation

**Recommendation: go live, with conditions.** The scope is built and tested on this branch, with no open Critical or
High security finding. What stands between this branch and a safe go-live is production work that needs the owner,
not further development:

| # | Condition | Before |
|---|---|---|
| 1 | Authorise and run the release with the runbook: backup first, `deploy.sh`, then the checks in runbook §4. The first run of the 19 migrations on MariaDB is the release itself | Go-live |
| 2 | Announce the behaviour changes (runbook §2.3), above all leavers losing sign-in after their last working day | Go-live |
| 3 | Set the audit chain key and an anchor disk outside the database owner's reach | Go-live |
| 4 | Fix the SMTP credentials, or mail (including error alerts) is not delivered | Go-live |
| 5 | Second-administrator verification of the India statutory rule packs (M14) | The first production payroll close of an India organisation |
| 6 | Release RecruitmentEdge, rehearse one hand-over on staging, subscribe the receiver to the three new events | An organisation switching its RMS connection to the formal hand-over (existing connections keep working as they are) |
| 7 | Load test on staging | Onboarding the first large organisation |

If any of conditions 1–4 cannot be met, do not release. Conditions 5–7 gate only the activity named in the last
column.
