# HumIQ — owner acceptance report

> **Update, 2026-12-19.** GitHub holds HumIQ `8682cefb` and RecruitmentEdge `ab1da7e` (`production`, contract 1.1 included), both pushed by the owner. HumIQ's suites and rehearsals passed on `8682cefb`: launch closure report, [section K](HUMIQ_LAUNCH_CLOSURE_REPORT.md#k-update-2026-12-19-the-pushed-version).
>
> **Launch closure, 2026-12-17/18.** The final code is now HumIQ `db76ea56` and RecruitmentEdge `a4b9333`. The full suite, the MariaDB concurrency suite and the staging and operations rehearsals ran again on `db76ea56` (it fixes a timing fault the full suite found on `59fbb4b9`, D71); RecruitmentEdge's suite ran on `a4b9333` and the live journey on HumIQ `59fbb4b9` with RecruitmentEdge `a4b9333`; the three untested parts of complete rows were done by hand and tested: [HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md). Figures below are the record of `97fc821b` / `0bec080` unless this banner says otherwise.

Status: 2026-12-17 (acceptance closure and RecruitmentEdge integration readiness closure). For the owner. It answers
both closure reviews item by item.

Authoritative final versions:

- **HumIQ:** branch `feature/dec_14_feature`, final code commit **`97fc821b`**. The MariaDB rehearsals, the concurrency
  suite, the full suite and the live journey all ran on it. The documents commits that follow it (`09b52a53` and this
  update) change documents only.
- **RecruitmentEdge:** branch `feature/dec_14_feature`, final commit **`0bec080`**. Its whole suite and the live journey ran on it.

Every test result below names the commit it ran on. This work pushed, merged and deployed nothing and touched no
production system. The owner pushed both repositories on 2026-12-17 (section 12, checked against GitHub).

## Recommendation

1. **HumIQ is ready for its authorised production release, with the conditions in section 11.** Development of the
   agreed scope is complete, tested on the final code, and rehearsed on production's database engine. It is not 100%:
   282 of 288 capability rows are complete and verified; the other six need an owner decision, a paid provider or the
   statutory verification. **HumIQ's release does not depend on RecruitmentEdge.**
2. **The RecruitmentEdge connection is technically complete and compatible, but not yet ready to switch on for an
   organisation.** Both sides are built and tested, and the whole journey with every failure case passed between the two
   running systems on one machine. It has **not** run between separate staging servers: none exist. Switch an
   organisation to the formal hand-over only after RecruitmentEdge is released and the staging rehearsal passes.

| Question | Answer |
|---|---|
| 1. HumIQ independently ready? | **Yes**, with the release conditions in section 11 |
| 2. RecruitmentEdge ready? | **Code yes, release no**: `0bec080` tested and pushed to its `feature/dec_14_feature`; its `main` and `production` lack contract 1.1 |
| 3. Technically compatible? | **Yes**: shared signed fixtures (level A), full journey and failure cases live (level B) |
| 4. Staging integration passed? | **No, not run**: no staging servers or credentials. Procedure ready |
| 5. Work before enabling the formal hand-over | RecruitmentEdge release, HumIQ release, staging rehearsal, production connection, owner's written approval (section 7) |
| 6. Work before HumIQ's production release | Owner and operator steps only (section 11); none is RMS work |

## 1. Development status

**Complete for the agreed scope** (modules A–O and the product-wide requirements), with the limitations in section 10.
Neither closure restarted or redesigned anything.

Acceptance closure (2026-12-15/16):

| Item | Outcome | Record |
|---|---|---|
| Full suite on the final code | Ran on `97fc821b` (section 4) | [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §2 |
| The eight capability rows | Two now complete and verified; six wait on an owner decision, a paid provider or the statutory verification; none prevents the release | [HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md) |
| Asset access (D52) | The register, details, search, edits, request fulfilment and reports follow the reader's company, location and department limits; the API stays organisation-wide | D52 (revised), S15 |
| Organisation on audit events | Each event keeps the company, department and location of the moment, sealed into its keyed hash | D48 (revised), S16 |
| MariaDB staging | Release, seeding, rollback, backup, restore and operations checks rehearsed on MariaDB 10.11.20; concurrency suite run there | Section 5 |
| Runbook prerequisites | Each has an executable check: `humiq:release:check --stage=before / after` (D55), `humiq:config:validate --as-production` | Runbook §1, §4 |
| Operations verification | Audit key, anchors, SMTP, notification failures, worker, scheduler, backup and restore rehearsed; three product defects fixed (D60–D62) | Section 9 |
| Documents and letters, with e-signature | HumIQ's own electronic signature on issued letters, and a REST adapter for an external provider | D54, S18, K6 |

RecruitmentEdge integration readiness closure (2026-12-16):

| Item | Outcome | Record |
|---|---|---|
| One final version per repository | HumIQ `97fc821b`, RecruitmentEdge `0bec080` | Section 12 |
| RecruitmentEdge contract 1.1 | Verified item by item (approval, references, documents, SHA-256, idempotency, retries, acknowledgements, reconciliation, dead letter, dates, lifecycle events) | [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) |
| Live journey (level B) | All 16 steps and every failure case passed between the two running systems; passed again on the final commits of both | Same, §6–§9 |
| Staging (level C) | **Not run**: no staging servers, host names or credentials. Exact procedure written | [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) |
| Acknowledgement set-up | All seven events subscribed by default on a new receiver; RecruitmentEdge handles the three acknowledgements; both show the same status after each | Integration report §8 |
| HumIQ's own lifecycle | Hire form and bulk upload work with no RMS connected; all three channels meet the same joining rule; RMS "verified" stays HumIQ's to verify; no database link | `IntakeChannelsIndependenceTest` |
| Monitoring and recovery | Administrators see failed, pending, on-hold and dead-lettered items on both sides; retry and replay never duplicate | Integration report §10 |
| Statutory issues | The seven open regulatory notices are answered by corrected versions: EPF v4 (September 2026 split, D64), TDS v5 (Income-tax Act, 2025 labels, home-loan interest, D65); Assam PT v2 (D66); verification worksheet for M14 | Section 8 |

Defects found and fixed in the integration closure:

- **D1 (HumIQ):** a document whose link had expired stayed failed even after RecruitmentEdge re-sent the hand-over
  with fresh links.
- **D2 (RecruitmentEdge):** after a re-send for an existing joiner, RecruitmentEdge showed "Sent to HumIQ" until its
  next daily read.
- **D3 (HumIQ, S20):** a replay from a list could put a delivery back in the queue without its audit entry.
- **G1 (RecruitmentEdge):** hand-overs needing attention were visible only on each candidate's page.
- **A RecruitmentEdge test** read rows without an order and failed intermittently (`b05ee80`).
- **Dependencies (S21):** the audit of 2026-12-16 night found advisories published 2026-12-10 → 16. HumIQ: 34 in Symfony and
  nette/php-generator (8 high), fixed in `2cb7fb95`. RecruitmentEdge: 130 in 28 packages (Laravel, Filament,
  Livewire, Guzzle, Symfony, PhpSpreadsheet, pdfparser and others; 19 high), and 5 in npm build tools (2 critical,
  3 high; not shipped to browsers), fixed in `77875ed`. The whole RMS suite on the updated packages found two
  RecruitmentEdge defects, both fixed there: a wrong MFA code at sign-in ended in a server error under Filament 5.12
  (D4), and the contract 1.1 read-back job lacked the backoff and failure handler its queue contract requires (D5). RecruitmentEdge's `origin/production` still carries them.
- **Dependencies (S22):** on the morning of 2026-12-17 a high Guzzle advisory (GHSA-jxpx-53gf-mvvw, published that
  night) affected both repositories: on CLI application servers a request's `Proxy` header became the outbound proxy.
  Neither system runs on such a server, so it was not reachable. Guzzle 8.8.1: HumIQ `97fc821b`, RecruitmentEdge `2b6b176`.
- **Tests:** the full suites found five tests that compared a generated name with escaped output (an apostrophe, as in
  "O'Kon"; one found by the suite, four by a scan), one names-first test that read a column heading another session
  had extended, one HumIQ test whose expectation predated EPF v4's stored evidence, and one RecruitmentEdge test that
  read the clock twice. All eight were test defects; the product was right (`6f3d4dee`, `2c4799ef`, `41b5ed58`,
  `7b7e1894`; RecruitmentEdge `0bec080`).
- **Statutory:** v4 never counted declared home-loan interest. The month-end EPF version over-contributed for 1–16
  September 2026. Tax year 2026-27 showed the 1961 Act's section names.
- **Found by the MariaDB staging rehearsal of the statutory commit:** two new rule versions carried a source text
  longer than its column. SQLite does not enforce lengths, so every test passed, but `deploy.sh`'s seeding would have
  stopped on production. Fixed in `520eed09`, with a test that checks every pack field against its column.

Defects found and fixed in the acceptance closure: MariaDB deadlock retries (D57, D59, D63), MariaDB accepted by the
configuration check (D58), the release check's false mail pass (D61), audit rollback guard (D60), demo e-mail logged
"Sent" (D62), two FPDI advisories, the RecruitmentEdge read-back lag (`3735b6d`).

## 2. Capability completion

288 rows (271 scope bullets and 17 requirement rows):

| Status | Rows |
|---|---|
| Complete and verified | **282** |
| Implemented but not fully verified | 0 |
| Partially implemented | 2 (A-04 plan enforcement: shadow mode by design; G-07 monthly pay periods only, D27) |
| Not implemented | 0 |
| Blocked by an external dependency | 1 (PW-NTF-13: SMS, WhatsApp and push need a paid provider) |
| Requires authorised production action | 3 (G-12, G-22, G-23: the India statutory rule versions need a second administrator's verification, M14) |

It is not 100%: 282 of 288 rows are complete and verified, and the other six are outside what code alone can
finish. The statutory work in this closure removed what blocked the verification (the open notices); the verification
itself is a human control and stays with the owner.

## 3. Evidence levels for the RMS connection

| Level | Meaning | State |
|---|---|---|
| A | Implemented and covered by automated tests | Done on both sides |
| B | Tested between two running systems on one machine | Done: the whole journey and every failure case |
| C | Tested between separate staging servers | **Not run** |
| D | Verified in production | **Not done** |

## 4. Final test totals

| Suite | Code | Result |
|---|---|---|
| Full suite (Unit + Feature, SQLite, 24 shards) | `97fc821b` | **4,157 passed, 0 failed, 0 skipped (72,205 assertions)** |
| Concurrency suite on MariaDB 10.11.20 | `97fc821b` | **148 passed, 0 failed, 0 skipped (899 assertions, 38 min)** |
| MariaDB staging rehearsal | `97fc821b` | **Passed**: the release as `deploy.sh` runs it (21 migrations, no table lost rows), audit chains verified, rollback refused once events depend on it, fresh install and restore identical |
| Operations rehearsal | `97fc821b` | **Passed**: release check refuses a release without a verified backup, keyed audit events and anchors verify, the test e-mail arrives and a reserved address is refused, a worker delivers mail, a mail outage is retried then recorded as failed and counted, scheduler and worker heartbeats pass; readiness fails only on the staging copy's own settings, as it must |
| RecruitmentEdge whole suite (`tests/Unit` + `tests/Feature`, SQLite) | `0bec080` | **3,098 passed, 0 failed (51,264 assertions)** |
| Live journey between the two systems (level B) | HumIQ `97fc821b`, RecruitmentEdge `0bec080` (2026-12-17) | **16 of 16 steps and every failure case passed; no code changed; no 5xx on either side** |
| Live journey, second run | HumIQ `2cb7fb95`, RecruitmentEdge `77875ed` (2026-12-17, before the last updates) | 16 of 16 steps and every failure case passed; no code changed |
| Live journey, first run | HumIQ `9aad016c` + the D1/D3 changes now in `1f58eb3e`; RecruitmentEdge `3735b6d` + the D2 change now in `dcadd96` | 16 of 16 steps and every failure case passed |
| Dependency audits | HumIQ `97fc821b`, RecruitmentEdge `0bec080` | Both: `composer audit` no advisories, `npm audit` 0 vulnerabilities (S21, S22) |

Earlier runs (dated, on earlier commits): full suite on `41b5ed58` 4,156 of 4,157 (one test defect, fixed in
`7b7e1894`) and on `108b6e12` 4,133 of 4,134 (one test defect, fixed in `9aad016c`); MariaDB concurrency suite 148 of 148
on `2cb7fb95`, `108b6e12` and `9aad016c`; staging and operations rehearsals passed on `2cb7fb95`; MySQL 8.4 concurrency suite 148 on
2026-12-15. No test was deleted, skipped or weakened to pass. Where a test changed, the intended behaviour was checked
first ([HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §8).

## 5. MariaDB verification

Production runs MariaDB. A private MariaDB 10.11.20 server (production's engine and release line) ran on the build
machine with fictional data only.

- **Release rehearsal** (`97fc821b`, 2026-12-17): a production-state copy (515 tables, 41,290 rows) took the release
  the way `deploy.sh` runs it: backup, 21 migrations, seeding, permissions, the data step; every step exit 0 and no
  table lost rows. Audit chains verified (2,529 + 128 events). Rolling the migrations back was refused, as it must be,
  once 68 events depended on them; the chain still verified. A fresh install and a restored backup (checksum
  verified, row counts identical) both reached the same schema as the upgraded copy. Runbook §7.
- **Concurrency suite:** the first runs found MariaDB deadlocks where MySQL waits; all are fixed (D57, D59, D63) and in
  none of them was wrong data written. Final run on `97fc821b`: 148 passed, 0 failed, 0 skipped (899 assertions, 38 min).
- **Not verified:** the production server itself (exact MariaDB version, settings, disk, users).
  `humiq:release:check --stage=before` reports the version, engine and isolation level there before anything changes.

## 6. Security status

- **Findings S1–S22:** fixed or built closed, apart from S12 (Content-Security-Policy limited to `frame-ancestors`:
  low risk, accepted, a nonce-based policy planned after go-live).
- **New in the integration closure:** S20 (an unaudited replay, Low, fixed); S21 (dependency advisories published
  2026-12-10 → 16, 8 high, fixed by patch updates in `2cb7fb95`); S22 (a Guzzle advisory published 2026-12-17,
  high but not reachable on PHP-FPM, fixed by Guzzle 8.8.1 in both repositories).
- **Open findings:** none Critical or High.
- **Dependencies:** Composer and npm audits clean on the final commits of both repositories (2026-12-17, 07:00).
- **RMS boundary:** re-checked. No shared credentials and no database access in either direction, only HTTPS, API
  keys and signed webhooks; a wrong signature is refused both ways; no secret appears in any rehearsal log.
- **Not done:** a third-party penetration test; a load test; a nonce-based CSP.

Details: [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md).

## 7. RecruitmentEdge integration status

- **Contract 1.1** in both repositories; the shared fixtures are byte-identical. HumIQ's side is in
  `origin/production`, closure fixes included (`09b52a53`). RecruitmentEdge's side (`92c55d0` … `0bec080`) is
  pushed to its `feature/dec_14_feature` but **not merged into its `main` or `production`, and not released**.
- **Level B (2026-12-16):** the 16-step journey and every failure case passed between the two running systems, with
  real HTTP, real queue workers and no fakes. Four findings, all fixed (D1, D2, D3, G1). Re-run after the dependency updates (HumIQ `2cb7fb95`, RecruitmentEdge
  `77875ed`, 2026-12-17 01:20): all 16 steps and every failure case passed, no code changed. **Re-run on the final
  commits** (HumIQ `97fc821b`, RecruitmentEdge `0bec080`, after Guzzle 8.8.1): 16 of 16 steps and every failure case passed; no code changed; no 5xx on either side.
- **Level C:** not run. Missing: a HumIQ staging server (`staging.humiq.one` does not resolve), a confirmed
  RecruitmentEdge staging server, credentials on both.
- **Live integration is not claimed.**

Before an organisation switches to the formal hand-over (runbook §8):

1. Merge RecruitmentEdge `feature/dec_14_feature` (`0bec080`) into its `production` and deploy it, staging first
   (owner's decision).
2. Deploy HumIQ `09b52a53` (final code `97fc821b`).
3. Pass the staging rehearsal on two separate servers over HTTPS
   ([HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md)).
4. Create the production pair, with all seven subscriptions.
5. The owner's written approval; then set the organisation's trigger.

Details: [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md).

## 8. Statutory

What was wrong, and what is fixed in `91244880` and `520eed09`:

| Issue | Fix |
|---|---|
| September 2026 PF: the ceiling rose from ₹15,000 to ₹25,000 on the 17th, and payroll applied the month-end version to the whole month (an open notice blocked EPF v1–v3) | EPF v4 splits the month by days, each part on its own version, as EPFO's FAQ Q7 works it (D64). Other months unchanged |
| Tax year 2026-27 still showed the Income-tax Act, 1961 section names (an open notice blocked TDS v4) | TDS v5 labels deductions and forms by the tax year's Act (s.123 for the old 80C …); earlier years keep the 1961 names (D65) |
| Declared home-loan interest was never counted | TDS v5: up to ₹2,00,000, with the house-property loss set-off |
| Assam PT: 2025 slabs and the above-60 exemption missing | PT AS v2 (D66) |
| Seven open regulatory notices | Each maps to EPF v4 or TDS v5; an administrator resolves them (notices are immutable by design) |

Still a human step (M14): a second platform administrator verifies every India version in use, following
[india-statutory-verification-worksheet-2026-12.md](../compliance/india-statutory-verification-worksheet-2026-12.md).
Some figures still need an official source before they can be verified: the gratuity ceiling's notification, the
bonus eligibility ceiling's gazette copy, and several PT/LWF start dates (the worksheet lists each). HumIQ refuses to
finalise a payroll that uses an unverified version, so nothing wrong can be paid silently.

## 9. Operational readiness

Rehearsed on the MariaDB staging copy (`97fc821b`, 2026-12-17), mail into a local sink only:

- the before-release check fails without a verified backup and passes with one;
- a new audit event is signed with the key of its own (`HUMIQ_AUDIT_CHAIN_KEY`), both chains are anchored to a
  separate folder, and 2,530 + 128 events verify;
- the release check's test e-mail arrives; a reserved address is refused, never reported as delivered (D61);
- a notification goes through a real queue worker and arrives; a demo account's is recorded "Not sent" (D62);
- with the mail server down the delivery is retried, then recorded as failed, and the after-release check counts it;
- the after-release check passes with worker and scheduler running (and fails when the scheduler stops, D61 rerun);
- `humiq:readiness` fails on the staging copy's own settings, its 15 fictional demo accounts and the statutory gate
  (65 rules, 0 verified, 7 open notices), as expected for staging.

Details: runbook §7.

On production, the operator still sets up and checks:

- **Audit chain key:** `HUMIQ_AUDIT_CHAIN_KEY` from a secret store.
- **Anchor storage:** anchors on storage the application cannot rewrite (an object-lock bucket or another host).
- **Mail:** the release check with `--mail-to=` a real operations mailbox, and the message arrives. The local and
  production SMTP credentials were rejected in December 2026: mail must be fixed before go-live.
- **Workers:** with the documented flags (`--memory=512`).
- **Scheduler:** cron runs `schedule:run` every minute.
- **Backups:** copied off the host.
- **Rollback:** fix forward. A code rollback leaves a boundary in the audit check (K17); a schema rollback after
  go-live is refused (D60).

## 10. Remaining limitations

The ones that matter for go-live ([HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md) has all of them):

- **K2.** India statutory versions are unverified until a second administrator verifies them (M14).
- **K6.** Letters use HumIQ's own simple electronic signature; no Aadhaar eSign or digital-certificate signing.
- **K1.** Monthly pay periods only. **K3, K4.** Plans not enforced; payments in test mode. **K5.** No SMS, WhatsApp or
  push provider.
- **K17.** A code rollback across this release shows a boundary in the audit check. Fix forward.
- **K20, K21.** RecruitmentEdge's contract 1.1 is not released; the connection is proved at level B, not C or D.
- **K33, K34.** No load test, no penetration test, no production verification.
- **K41.** SMTP credentials were rejected in December 2026.

## 11. Exact release blockers (HumIQ)

Owner or operator actions; no code is missing:

1. **Push the final commits.** Done by the owner on 2026-12-17: `origin/production`, `main`, `test` and
   `feature/dec_14_feature` are all at `09b52a53` (final code `97fc821b` plus documents). Push this documents update too.
2. **Production `.env`:** `HUMIQ_AUDIT_CHAIN_KEY`, `HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors` with storage the
   application cannot rewrite, and working SMTP credentials. `humiq:release:check --stage=before --mail-to=<ops
   mailbox>` must exit 0, and the test e-mail must arrive.
3. **A verified backup** taken within 12 hours (`humiq:backup`, then `--verify`); the release check requires it.
4. **The release by the runbook** (`deploy.sh` on the production server, for `09b52a53`), then
   `humiq:release:check --stage=after`. `deploy.sh`'s last step must print "OK: … serves release …"; whether
   production already runs `09b52a53` cannot be seen from here.
5. **After the release:** a platform administrator resolves the seven regulatory notices (runbook §2.6).

Not blockers for the release, but required before specific use:

- **M14:** India statutory verification, before the first India payroll is finalised (HumIQ enforces it).
- **RecruitmentEdge formal hand-over:** section 7, before an organisation switches to it.
- **Regulated e-signature:** a contracted provider, tested in its sandbox, before a letter must carry one.
- **Load test** on staging before the first large organisation.

## 12. Final commit IDs and Git status

HumIQ, branch `feature/dec_14_feature`:

| Commit | What | On the remote |
|---|---|---|
| `15a7ab62` … `d15825cc` | HCM programme (2026-12-14/15) | Yes |
| `aaf69e5b`, `9d84b08d`, `bb5838d4` | Acceptance closure work and documents | Yes |
| `51ac33b3`, `eaf32fcd`, `39c459ca` | Upload approvals, attendance undo, deploy live check (another session) | Yes |
| `b609e1de`, `a26e4d0d`, `108b6e12` | Operations fixes D60–D62, FPDI, deletion retry D63 | Yes |
| `50f44373`, `43de6c15` | Owner's commits of closure documents | Yes |
| `1e3d1c50` | Upload workflows and start conditions, attendance without a worker (another session) | Yes |
| `9aad016c` | Named-employee structures test fix | Yes |
| `1f58eb3e` | RMS closure fixes D1, D3; intake channels test | Yes |
| `91244880` | Statutory closure (D64–D66) | Yes |
| `520eed09` | Rule pack fields fit their columns (found by the MariaDB rehearsal) | Yes |
| `2cb7fb95` | Symfony 8.2.2 and nette/php-generator 4.2.5 (S21) | Yes |
| `6f3d4dee` | Names-first test reads a name column's heading only (found by the full suite) | Yes |
| `2c4799ef` | Two tests compare generated names as the page prints them (found by the full suite) | Yes |
| `41b5ed58` | Three more tests with the same defect (found by a scan) | Yes |
| `7b7e1894` | Compliance control room test follows EPF v4's stored evidence (found by the full suite) | Yes |
| **`97fc821b`** | **Guzzle 8.8.1 (S22) — final code** | Yes |
| `09b52a53` | Go-live documents with the final figures | Yes: `origin/production` = `main` = `test` = `feature/dec_14_feature` = `09b52a53` |
| Documents update after `09b52a53` | Push status, launch review pack | Pushed when the owner pushes it |

RecruitmentEdge, branch `feature/dec_14_feature`: `92c55d0`, `3735b6d`, `dcadd96`, `b05ee80`, `77875ed` (dependency security
update), `2b6b176` (Guzzle 8.8.1), **`0bec080` (entitlement test; final)**, pushed by the owner to
`origin/feature/dec_14_feature` on 2026-12-17. Its `origin/main` (`7cbc668`) and `origin/production` (`17274e4`) do
not contain them yet.

Checked against GitHub (`git ls-remote`) on 2026-12-17 at 15:45. Working trees: clean in both repositories. This
work pushed, merged and deployed nothing; the pushes above are the owner's.
