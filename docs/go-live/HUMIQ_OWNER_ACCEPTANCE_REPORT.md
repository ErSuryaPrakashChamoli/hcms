# HumIQ — owner acceptance report

Status: 2026-12-16 (acceptance closure). For the owner. It answers the closure review of
[HUMIQ_FINAL_ACCEPTANCE_REPORT.md](HUMIQ_FINAL_ACCEPTANCE_REPORT.md) (2026-12-15) item by item. Final code: branch
`feature/dec_14_feature`, commit **`108b6e12`**. Nothing was pushed, merged or deployed by this work, and no production
system was touched.

## Recommendation

⟨RECOMMENDATION⟩

## 1. Development status

**Complete for the agreed scope** (modules A–O and the product-wide requirements), with the limitations in section 8.
The closure did not restart or redesign anything. It added or changed:

| Closure item | Outcome | Record |
|---|---|---|
| 1. Full suite on the final code | Ran on `108b6e12` (section 3) | [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §2 |
| 2. The eight capability rows | Identified and documented; two are now complete and verified, six wait on an owner decision, a paid provider or the owner's statutory verification; none prevents the release | [HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md), "The eight rows" |
| 3. Asset access (D52) | Revised: the register, details, search, edits, request fulfilment and reports follow the reader's company, location and department limits; organisation-wide only for readers an administrator gives no limit. The API stays organisation-wide (an administrator-issued `assets.read` key) | D52 (revised), S15, `AssetAccessScopeTest` |
| 4. Organisation on audit events | Implemented: each event keeps the company, department and location of the moment, sealed into its keyed hash; older events keep their exact hashes and verify unchanged | D48 (revised), S16, `AuditOrganisationSnapshotTest` |
| 5. MariaDB staging | Private MariaDB 10.11.20: release, seeding, rollback, backup, restore and operations checks rehearsed; concurrency suite run there | Section 4 |
| 6. Runbook prerequisites | Every prerequisite now has an executable check: `humiq:release:check --stage=before / after` (D55) plus `humiq:config:validate --as-production` | [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) §1, §4 |
| 7. Operations verification | Audit chain key, anchors, SMTP, notification failures, queue worker, scheduler, backup and restore rehearsed on the staging copy; three product defects found and fixed (D60–D62) | Section 7 |
| 8. RMS contract 1.1 | Both repositories reconfirmed; a real hand-over succeeded between two running systems on one machine; live integration **not** claimed | Section 6 |
| 9. Go-live documents | Updated to the final code and results | `docs/go-live/` |
| Documents and letters, with e-signature | Built: HumIQ's own electronic signature on issued letters (typed name, consent, evidence certificate, ordered signers, expiry, revocation) and a REST adapter for an external provider | D54, S18, K6 |

Defects found and fixed during the closure, beyond the items above:

- MariaDB deadlocks (error 1213) in sign-up confirmation, sign-up recovery, compensation steps, payroll finalisation
  and the tenant-deletion worker's claim, where MySQL waits: these steps now retry from a fresh locked read (D57, D59,
  D63).
- The production configuration check flagged MariaDB, production's own database, as incompatible (D58).
- The release check reported a test e-mail to a reserved address as delivered (D61).
- Rolling back the release migrations after go-live destroyed the audit chain's evidence. The two audit migrations
  now refuse (D60).
- Notification e-mail to demo accounts on production was logged "Sent" though never mailed (D62).
- Two dependency advisories in `setasign/fpdi` (updated to 2.6.11).
- RecruitmentEdge showed a hand-over as pending for up to a day after HumIQ had applied it (RMS `3735b6d`).
- The message for a changed RMS document link was unclear.

## 2. Capability completion

288 rows (271 scope bullets and 17 requirement rows):

| Status | Rows |
|---|---|
| Complete and verified | **282** |
| Implemented but not fully verified | 0 |
| Partially implemented | 2 (A-04 plan enforcement: shadow mode by design; G-07 monthly pay periods only, D27) |
| Not implemented | 0 |
| Blocked by an external dependency | 1 (PW-NTF-13: SMS, WhatsApp and push need a paid provider) |
| Requires authorised production action | 3 (G-12, G-22, G-23: the India statutory rule packs need a second administrator's verification, M14) |

Each row with its ID, business impact and acceptance criteria:
[HUMIQ_CAPABILITY_MATRIX.md](HUMIQ_CAPABILITY_MATRIX.md). It is not 100%: 282 of 288 rows are complete and verified,
and the other six are outside what code alone can finish.

## 3. Final test totals

| Suite | Code | Result |
|---|---|---|
| Full suite (Unit + Feature, SQLite, 24 shards) | `108b6e12` | **⟨FULL-LINE⟩** |
| Concurrency suite on MariaDB 10.11.20 | `108b6e12` | **148 passed, 0 failed, 0 skipped (897 assertions, 37 min)** |
| MariaDB staging rehearsal | `108b6e12` | Every step passed (section 4) |
| Operations rehearsal | `108b6e12` | Every check behaved as specified (section 7) |
| Concurrency suite on MySQL 8.4.13 | 2026-12-15 | 148 passed (after one outdated expectation was corrected) |
| RecruitmentEdge API and contract tests | RMS `3735b6d` | 228 passed |
| Dependency audits | `108b6e12` (no dependency change after `a26e4d0d`) | `composer audit`: no advisories; `npm audit`: 0 vulnerabilities |

No test was deleted, skipped or weakened to pass. Where a test changed, the intended behaviour was checked first
([HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §8).

## 4. MariaDB verification

Production runs MariaDB. A private MariaDB 10.11.20 server (production's engine and release line) ran on the build
machine with fictional data only.

- **Release rehearsal** (`108b6e12`):
  - The production code built a production-like database: 515 tables, 40,711 rows, the demo organisation included.
  - The release then ran the way `deploy.sh` runs it: backup, 21 migrations, seeding, permission sync, data step. All
    passed, and no table lost rows.
  - Audit chains verify (2,507 + 107 events).
  - Rolling the schema back after the release is refused, as it must be (D60). On a fresh install the rollback
    returns exactly to production's schema.
  - The fresh install matches the upgraded schema.
  - The backup restores in 24 s with identical row counts, and the restored copy migrates to the same schema.
- **Concurrency suite:**
  - The first run found six failures. Four were MariaDB deadlocks where MySQL waits, and two were MySQL-only test
    readings.
  - The run on `a26e4d0d` found one more, timing-dependent: the deletion worker's claim racing a cancel.
  - All are fixed (D57, D59, D63; [HUMIQ_TEST_REPORT.md](HUMIQ_TEST_REPORT.md) §3). In none of them was wrong data
    written.
  - Final run: 148 passed, 0 failed, 0 skipped (897 assertions, 37 min).
- **Not verified:** the production server itself (exact MariaDB version, settings, disk, users).
  `humiq:release:check --stage=before` reports the version, engine and isolation level there before anything changes.

## 5. Security status

- **Findings S1–S19:** fixed or built closed, apart from S12. S12 is a Content-Security-Policy limited to `frame-ancestors`: low risk,
  accepted, with a nonce-based policy planned after go-live.
- **New in the closure:**
  - S15: asset register scope.
  - S16: organisation on audit events.
  - S17: MariaDB deadlocks.
  - S18: the e-signature surface, built closed.
  - S19: the three operations-rehearsal defects.
- **Open findings:** none Critical or High.
- **Dependencies:** Composer and npm audits are clean on the final code. FPDI was updated for two advisories published
  2026-12-08.
- **RMS boundary:** unchanged. There are no shared credentials and no database access in either direction, only HTTPS,
  API keys and signed webhooks.
- **Not done:**
  - a third-party penetration test;
  - a load test;
  - a nonce-based CSP.

Details: [HUMIQ_SECURITY_AUDIT.md](HUMIQ_SECURITY_AUDIT.md).

## 6. RMS integration status

- **Contract 1.1:** both repositories implement it, and the shared fixtures are byte-identical.
  - HumIQ side: in `aaf69e5b`, which the owner pushed to `origin/production`.
  - RecruitmentEdge side: `92c55d0` + `3735b6d` on its own `feature/dec_14_feature`, **not pushed, not released**.
- **Live rehearsal (2026-12-16).** HumIQ and RecruitmentEdge ran side by side on one machine, with queue workers, real
  HTTP and no fakes.
  - A real hand-over succeeded end to end: 7 events each way, all delivered and processed.
  - The rehearsal included failures and retries.
  - Two findings were fixed. The third is kept by design (K16).
- **Live integration is not claimed.** No hand-over has run between staging or production hosts over HTTPS.
- **Before an organisation switches its connection to the formal hand-over:**
  - release RecruitmentEdge;
  - run one hand-over on staging;
  - tick the three acknowledgement events on the receiver.

Details: [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md).

## 7. Operational readiness

Rehearsed on the MariaDB staging copy (`108b6e12`), mail into a local sink only:

- **Release checks.** The before-release check fails without a backup and passes after a verified backup. The
  after-release check passes with worker and scheduler running, and fails when the scheduler stops.
- **Audit.** Events are signed with a key of their own. The chains are anchored to a separate folder and verify.
- **Mail.** The test e-mail arrives. A reserved address is refused, never reported as delivered.
- **Notifications.** A notification goes through a real queue worker and is delivered. With the mail server down, it
  is retried, then recorded as failed and counted by the release check. Demo accounts are recorded "Not sent".
- **Backup and restore.** A backup restores with identical row counts.

Step by step: [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) §7.

On production, the operator still needs to set up and check:

- **Audit chain key:** set `HUMIQ_AUDIT_CHAIN_KEY` from a secret store.
- **Anchor storage:** point the anchors at storage the application cannot rewrite (an object-lock bucket or another
  host).
- **Mail:** run the release check with `--mail-to=` a real operations mailbox, and confirm the message arrived. The
  local and production SMTP credentials were rejected in December 2026: mail must be fixed before go-live.
- **Workers:** run them with the documented flags (`--memory=512`).
- **Scheduler:** cron runs `schedule:run` every minute.
- **Backups:** copy them off the host.
- **Rollback:** fix forward. A code rollback leaves a boundary in the audit check (K17), and a schema rollback after
  go-live is refused (D60).

## 8. Remaining limitations

The ones that matter for go-live ([HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md) has all of them):

- **K2.** India statutory rule packs (PF, ESI, PT, LWF, TDS, gratuity, bonus) are in force but unverified. Payroll
  refuses to finalise with an unverified rule until a second administrator verifies it (M14).
- **K6.** Letters use HumIQ's own simple electronic signature. There is no Aadhaar eSign or digital-certificate
  signing, and the external-provider adapter has not run against a live provider.
- **K1.** Monthly pay periods only.
- **K3, K4.** Plans are not enforced, and payments run in test mode.
- **K5.** SMS, WhatsApp and push have no provider.
- **K17.** A code rollback across this release shows a boundary in the audit check. Fix forward.
- **K21.** RMS is rehearsed on one machine, not on staging.
- **K33, K34.** There has been no load test, no penetration test and no production verification.
- **K41.** SMTP credentials were rejected in December 2026, so e-mail alerts and notices depend on working mail.

## 9. Exact release blockers

What must happen before, or as part of, the authorised production release. These are owner or operator actions; no
code is missing:

1. ⟨BLOCKER-SUITE⟩
2. Production `.env`: `HUMIQ_AUDIT_CHAIN_KEY`, `HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors` with storage the application
   cannot rewrite, and working SMTP credentials. `humiq:release:check --stage=before --mail-to=<ops mailbox>` must exit
   0, and the test e-mail must arrive.
3. A verified backup taken within 12 hours (`humiq:backup`, then `--verify`); the release check requires it.
4. The release itself, by the runbook, then `humiq:release:check --stage=after` (worker and scheduler heartbeats,
   anchors). The owner already pushed `aaf69e5b` / `bb5838d4` to `origin/production`. If production was deployed from
   it, run the after-release check there now, then deploy `108b6e12` (four more commits: the D60–D62 fixes, FPDI, the upload approvals and deploy live check of
   `39c459ca`, and D63).
5. ⟨BLOCKER-TREE⟩

Not blockers for the release itself, but required before specific use:

- **M14:** India statutory verification, before the first India payroll is finalised. HumIQ enforces this itself.
- **RMS formal hand-over:** before an organisation switches to it, release RecruitmentEdge and run a staging
  hand-over.
- **Regulated e-signature:** before a letter that must carry an Aadhaar eSign or digital signature, contract a
  provider and test it in its sandbox.

## 10. Final commit IDs and Git status

HumIQ, branch `feature/dec_14_feature`:

| Commit | What | Pushed |
|---|---|---|
| `15a7ab62` … `d15825cc` | HCM programme (2026-12-14/15) | Yes, by the owner |
| `51ac33b3`, `aaf69e5b` | Upload approvals; closure work in progress (committed and pushed by the owner) | Yes, by the owner |
| `9d84b08d` | MariaDB verification fixes, architecture checks, e-sign inventory | Yes (in `bb5838d4`) |
| `eaf32fcd` | Attendance upload undo, upload standing (another session) | Yes (in `bb5838d4`) |
| `bb5838d4` | Go-live documents (the owner's commit) | Yes: `origin/main`, `origin/production`, `origin/test`, `origin/feature/dec_14_feature` |
| `b609e1de` | Operations rehearsal fixes D60–D62 | **No** |
| `a26e4d0d` | FPDI 2.6.11; closure decisions and documents | **No** |
| `39c459ca` | Upload approvals in the Inbox; `deploy.sh` reloads PHP and checks the live release (another session) | **No** |
| `108b6e12` | Tenant-deletion claim and cancel retry on a MariaDB deadlock (D63) | **No** |
| ⟨DOCS-COMMIT⟩ | This report and the final test figures | **No** |

RecruitmentEdge, branch `feature/dec_14_feature`: `92c55d0`, `3735b6d`, not pushed (`origin/main` = `7cbc668`).

Working tree: clean for this work. Another session's uncommitted changes are present (section 9, item 5). Nothing was
pushed, merged or deployed by this closure.
