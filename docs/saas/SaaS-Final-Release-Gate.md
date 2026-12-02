# Final release gate: go/no-go

Date: 11 October 2026, at code commit `064c262`; re-verified 13 October 2026 at `7314f7d`; **re-verified 2 December
2026 at `0ee6dc1a`** (branch `production`, with uncommitted work in the tree). **For:** the owner, who makes the release
decision.

**This is the single authoritative go/no-go assessment.** It supersedes `SaaS-12-Final-Release-Gate-Matrix.md` (kept as
history).

## Decision: **NO-GO — BLOCKED**

Ten of the fourteen gates are blocked by owner decisions, external parties or missing infrastructure. Since 13 October
gate 1 also fails: 44 dependency advisories are open. Passing test suites do not override any of them.

**One-line status (for decks and guides):** Release gate: NO-GO (10 of 14 gates blocked, 1 failing, re-verified 2 Dec
2026).

**Status values:**
- **PASS**: current evidence exists, from this workstation only where marked;
- **BLOCKED**: names its dependency;
- **FAIL**: a known defect;
- **NOT APPLICABLE**: needs the owner's approval for that scope.

## Gates

| # | Gate | Status | Evidence | Exact remaining dependency | Responsible | Required action | Release impact |
|---|---|---|---|---|---|---|---|
| 1 | Application and architecture integrity | **PASS (suites, workstation) / FAIL (dependencies)** | Latest full SQLite run 29 Nov: 3,623 passed, 3 failed (fixed, re-run green), 148 skipped (`docs/compliance/statutory-audit-2026-11-29.md` §O); last fully green run 28 Nov: 3,554 passed, 0 failed; `tests/MySql` 144/144 on 25 Nov; architecture tests (tenant-aware jobs, RMS independence, scope bypass allow-list). No full run since the 30 Nov rename. `composer audit`: 44 advisories in 17 packages (Filament, Symfony, Laravel, league/csv); `npm audit --omit=dev`: 1 high (`ws`) | Dependency update (the lock change needs the owner's approval); full suites at the release candidate; repeat in staging | Engineering; owner (lock approval) | Update the affected packages; re-run the SQLite, MySQL, browser and visual suites | **Stops release** until the advisories are fixed or triaged; suites must be repeated in staging |
| 2 | Credential exposure and repository remediation | **BLOCKED** | The commit that introduced the value (`d75226e`) is now in the history of all 8 remote branches, including `main`, `production` and `test`; the tip of `feature/sep_28_phase_1` still holds it in 2 files (remote-tracking refs, fetched 30 Nov). Accepted nowhere locally on 13 Oct; not re-tested 2 Dec | O-1 rotation and confirmation; O-2 visibility; O-3 option (A and B no longer reach `main`, `production` or `test`; C now rewrites all 8 branches) | Owner | Action pack §1–§2 | **Stops release** |
| 3 | Authentication and operator MFA | **BLOCKED** | Enforcement verified on every sign-in path; 1 of 2 operators enrolled (development database; none in a target); readiness fails in production on unenrolled operators and on demo accounts. The demo organisation's 9 shared sign-ins are on the server on purpose (11 Nov) and, from 2 Dec (uncommitted), exempt from tenant-required MFA and password expiry | O-14 enrolment in the target; O-7 target; the demo organisation at release (owner) | Operators, owner | Action pack §3; decide whether the demo stays in production | **Stops release** |
| 4 | Independent security review | **BLOCKED** | Pack, checklist and security evidence ready; internal QA fixes 11–12 Nov (upload path tampering, stored XSS, spreadsheet formulas, browser-callable methods; `tests/Feature/Security`); not engaged | O-4 | Owner → reviewer | Engage; triage and retest findings, including the open dependency advisories | **Stops release** |
| 5 | Statutory verification and gratuity decision | **BLOCKED** | 62 rule versions (61 India, 1 UAE): 0 verified (51 draft, 11 review), 7 open notices. The 29 Nov audit and remediation corrected EPF v3, ESI v2, GRATUITY v4, TDS v4 and the PT/LWF versions, and put 13 versions in force before verification: payroll calculates, production refuses to finalise. Gratuity is implemented: exit settlement and register on Labour Code wages (owner decision C6, 29 Nov), provision inside or over CTC; no specialist view. USA, UK and EU payroll blocked (no rules) | O-5 (specialist; then a second platform administrator verifies all 62 versions); O-12 (the specialist's view of gratuity as built); O-18 | Owner, specialist | Engage; verify; decide scope | Stops payroll at launch. Other modules could launch only if the owner explicitly excludes payroll statutory processing from scope |
| 6 | Data protection, retention and legal holds | **PASS (controls) / BLOCKED (policy)** | Holds, maker-checker, cooling-off, missing-policy refusal and restore reconciliation tested; 0 retention policies (re-checked 2 Dec); website Terms and Privacy drafted 29 Nov, awaiting counsel (`docs/legal/legal-pages-review.md`) | D8-1…D8-8 (deletion only); privacy review (D10-4, D8-7) | Owner, counsel | Decide with counsel | Stops deletion activation; the privacy review stops customer-facing launch |
| 7 | Backup, restore and disaster recovery | **BLOCKED** | Local and fictional only (SaaS.11 rehearsal, SaaS.12 drill). `deploy.sh` asks whether a backup was taken; no backup or restore on the owner's server is recorded | O-6 objectives; O-7 isolated target | Owner, infrastructure | Provide target; run the exercise in the final recovery runbook | **Stops release** |
| 8 | Hosting, monitoring and on-call | **BLOCKED** | A server exists: the owner deploys `main` to it by hand (`deploy.sh`; `docs/operations/deploy-commands.md`), and it holds the demo organisation. It was not chosen through O-7, and this workstation has no access to it: its settings, switches, backups and readiness are unchecked. No alerting; no on-call | O-7, O-10, O-11 | Owner | Choose and delegate; say whether that server is the target | **Stops release** |
| 9 | Signup and tenant provisioning | **PASS (disabled, fail-closed) / BLOCKED (activation)** | Off by default, refused in production without authorisation; flow 35/35 with 0 axe violations on 11 Oct (fixture) | D10-1…D10-11; gate 4; staging | Owner | Decide only if signup is wanted at launch | None for an operator-provisioned launch |
| 10 | Billing, tax and payment controls | **PASS (disabled) / BLOCKED (activation)** | Live payments refused in production; test-mode suites pass | B-4, B-7, B-8, B-9; provider credentials | Owner, finance, tax | Decide per market | None for a launch without paid billing |
| 11 | Tenant deletion and offboarding | **PASS (disabled, controlled) / BLOCKED (activation)** | Off; refused without authorisation and register disk; reconciliation and fail-closed register tested. The nightly demo reset (2 Dec, uncommitted) empties only the marked demo tenant through the deletion inventory; it is not tenant deletion | D8; G7; independent review | Owner | — | None while deletion stays off |
| 12 | Regression and target-environment testing | **BLOCKED** | Workstation suites (gate 1); upgrade rehearsals on scratch copies (26 Nov MySQL 8.4; 2 Dec SQLite); no staging | O-7, O-8 | Owner, engineering | Staging validation | **Stops release** |
| 13 | Owner decisions and written approvals | **BLOCKED** | No O-item decided (`SaaS-Final-Owner-Action-Register.md`); decisions taken elsewhere since 13 Oct close none (log, 2 Dec) | All O-items | Owner | Record decisions | **Stops release** |
| 14 | Deployment, rollback and post-deployment verification | **BLOCKED** | Runbook prepared (`SaaS-Final-Deployment-and-Rollback-Runbook.md`); the owner has deployed to the server with `deploy.sh` since at least 4 Nov, with no O-8 or O-9 recorded; never rehearsed in staging | O-7, O-8, O-9 | Owner, operations | Rehearse in staging; authorise | **Stops release** |

## Re-verification log

### 2 December 2026 (`0ee6dc1a`, uncommitted work in the tree)

**Received since 13 October:** nothing that closes an owner action item.
- No owner decision, approval or credential confirmation for any O-, D8-, D10- or B-item.
- No reviewer or specialist engagement.
- No infrastructure or access from this workstation.

**Owner decisions recorded elsewhere since 13 October** (none closes a gate):
- 11 Nov: a fictional demo organisation on the server, as a separate deploy step (`docs/operations/deploy-commands.md`
  §3).
- 29 Nov: statutory remediation R1–R7 approved, including exit gratuity on Labour Code wages (C6)
  (`docs/compliance/statutory-audit-2026-11-29.md` §O).
- 30 Nov: product renamed HumIQ (`humiq:` commands, `HUMIQ_` settings; `docs/architecture/humiq-rename.md`).
- 2 Dec (uncommitted): shared demo sign-ins locked, and a nightly demo reset.

**Gate changes:**
- Gate 1 now also **FAIL (dependencies)**.
- Evidence updated on gates 2–8 and 11–14. No blocked gate passed.
- The decision remains **NO-GO — BLOCKED**: 10 of 14 gates blocked, 1 failing.

| Check (re-run today) | Result |
|---|---|
| Repository | No network access from this session: visibility and PR #1 not re-checked (public on 13 Oct). Remote-tracking refs (last fetch 30 Nov; `production` pushed 2 Dec): `main` `e31ffc9`, `production` `0ee6dc1`, `test` `e31ffc9`, `feature/sep_28_phase_1` `9bf682f` (unchanged), `feature/oct_1_phase_1` `20872f9`, three more feature branches |
| Leaked value | Its introducing commit `d75226e` is in the history of all 8 remote branches (13 Oct: two feature branches); the tip of `feature/sep_28_phase_1` still carries it in 2 files; the other 7 include the removal (`8f54d4d`). Yes/no acceptance test not re-run: it needs the value, which this session did not handle |
| Local secrets | `.env` 600; 0 current secrets (`APP_KEY` in both forms, `DB_PASSWORD`, the seed password, `MAIL_PASSWORD`) in 16,547 tracked files and 1 log |
| Dependencies | `composer audit` **44 advisories in 17 packages** (Filament 23, Symfony 19, Laravel 1, league/csv 1; 3 medium, 4 low, 37 unrated; every affected version is the one installed on 13 Oct: the advisories are new), 0 abandoned; `npm audit --omit=dev` **1 high** (`ws` 8.21.3 through the optional `@laravel/multiplex`); whole tree 2 high (adds the `vite` 8.3 dev server) |
| Operators | 1 of 2 enrolled in MFA (development database) |
| Demo accounts | 9 sign-ins on reserved domains (the demo organisation, on purpose); readiness WARN here, FAIL in production |
| Statutory | 62 rule versions, 0 verified (51 draft, 11 review), 7 open notices; 13 put in force before verification on 29 Nov; payroll in a jurisdiction without rules remains blocked |
| Release switches | Signup, deletion, Razorpay and the billing run unset and resolving to off; no `PEOPLEOS_` keys left in `.env` |
| Retention | 0 retention policies |
| Production checks | Validator as production on the development `.env`: 8 expected errors, 3 warnings; readiness: statutory BLOCKED (62 / 0 / 7), MFA and demo-account warnings (FAIL in production), health token unset, no scheduler heartbeat, audit chains intact (1,595 events, 2 chains), backup and DR UNVERIFIED |
| SQLite (not run today) | Latest recorded: 29 Nov, after the statutory remediation, **3,623 passed, 3 failed, 148 skipped**; the 3 fixed and re-run (21 passed), whole suite not re-run. Last fully green: 28 Nov on `46aabaef`, **3,554 passed, 0 failed, 148 skipped**. No full run since the 30 Nov rename or the 2 Dec demo changes |
| MySQL (not run today) | 25 Nov: all 24 `tests/MySql` suites, **144/144** (remediation report, outside the repository); 29 Nov: 74 statutory tests on MySQL 8.4 |
| Not re-run since 11 Oct | Mutation, browser, visual and signup-flow suites. The screens have changed a lot since, so their 11 October results no longer describe the current application |

**Exact next actions, in order:** O-1 (rotate the leaked password everywhere, and confirm per system); O-2 and O-3
(visibility; option A, B or C, knowing the value's commit is now in `main`, `production` and `test`); update the 17
packages with advisories and `ws` (the owner approves the lock change), then the full suites at the release candidate;
O-4 (engage the reviewer); O-5, O-12 and O-18 (specialist; verification of the 62 versions; gratuity as built;
payroll-market scope); O-6 (RPO and RTO); O-7, O-10 and O-11 (environment, monitoring, on-call; whether the existing
server is the target); O-14 (operator enrolment in the target) and the demo organisation's place at release.

### 13 October 2026 (`7314f7d`)

**Received since 11 October:** nothing.
- No owner decision, approval or credential confirmation.
- No reviewer or specialist engagement.
- No infrastructure or access.

**No gate changed status.** The decision remains **NO-GO — BLOCKED**.

| Check (re-run today) | Result |
|---|---|
| Repository | Public; remote branches unchanged (`main` `94c439f`, `feature/sep_28_phase_1` `9bf682f`, `feature/oct_1_phase_1` `36a9292`); last push 8 Oct; PR #1 open; no `gh` or `cloud` access |
| Leaked value | Still in the public `feature/sep_28_phase_1` (2 files); absent from current files; accepted by 0 of 19 HumIQ databases, 0 MySQL accounts, 0 `.env` values (yes/no, never displayed) |
| Local secrets | `.env` 600; 0 current secrets in 2,961 tracked files and logs; leaked value in none of 1,017 tracked documents and logs |
| Dependencies | `composer audit` 0 advisories, 0 abandoned; `npm audit` 0 vulnerabilities |
| Operators | 0 of 1 enrolled in MFA (development and showcase) |
| Statutory | 24 rules, 0 verified, 5 open notices; payroll in a jurisdiction without rules remains blocked |
| Release switches | Signup, deletion and Razorpay unset and resolving to off |
| Production checks | Validator as production on the development `.env`: 11 expected errors; readiness: statutory BLOCKED, MFA and demo-account warnings (FAIL in production), backup and DR UNVERIFIED |
| SQLite, CI-equivalent | Pint passed; **1,470 passed, 0 failed**; 1,605 tests, 20,063 assertions, 20.1 min; **135 skipped** (the MySQL-gated tests) |
| MySQL | **135/135 passed**, 822 assertions, 24.6 min, clean tree (includes the 132 concurrency tests) |
| Not re-run today | Mutation, browser, visual and signup-flow suites: no application, view or asset change since their 11 October runs on `064c262` (results in `SaaS-Final-Master-Completion-Report.md` §6) |

**Exact next actions, in order:** O-1 (rotate the leaked password everywhere, and confirm per system); O-2 and O-3
(visibility; option A, B or C); O-4 (engage the reviewer); O-5, O-12 and O-18 (specialist; gratuity and payroll-market
scope); O-6 (RPO and RTO); O-7, O-10 and O-11 (environment, monitoring, on-call); O-14 (operator enrolment in the target).

## Capability states (unchanged in the code and the development configuration; not checked on the server)

| Capability | State |
|---|---|
| Public signup | **disabled** |
| Tenant deletion | **disabled** |
| Live payments | **disabled** |

## What turns this into GO

- Gates 2, 3, 4, 7, 8, 12, 13 and 14 pass.
- Gate 1's dependency advisories are fixed (or each triaged as not applicable), and the full suites pass at the release
  candidate.
- Gate 5 passes, or the owner explicitly excludes payroll statutory processing from the launch scope. That exclusion is
  enforced by the verified-rules gate, which already blocks it.
- Gate 6's privacy review passes.
- The demo organisation is removed from the production server, or the owner records it as an accepted exception
  (readiness fails while its sign-ins work).
- **Then** O-9, the production deployment authorisation, is recorded.
