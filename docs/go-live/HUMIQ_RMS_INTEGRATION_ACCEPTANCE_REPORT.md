# HumIQ and RecruitmentEdge — integration acceptance report

**Update, 2026-12-19.** Both sides are on their `production` branches: HumIQ `8682cefb`, RecruitmentEdge `ab1da7e` (contract 1.1). The
live journey ran again on exactly these two: **83 of 83 checks passed**, 13:37 → 13:47 IST. Section 2's commits and GitHub rows below are the record of 2026-12-18.
HumIQ also accepts contract 1.2; RecruitmentEdge's side of 1.2 is not pushed. Staging (level C) has still not run.

Status: 2026-12-18 (updated by the launch closure: final commits `db76ea56` and `a4b9333`, fifth live rehearsal on HumIQ `59fbb4b9`). For the owner. The closure of the RecruitmentEdge (RMS) integration: what is built, what was
proved, where, and what is left before an organisation can switch on the formal hand-over.

Evidence levels used in this report. One is never described as another.

| Level | Meaning |
|---|---|
| **A** | Implemented and covered by automated tests |
| **B** | Tested between two running systems on one machine (real HTTP, real queue workers, real signatures, no fakes) |
| **C** | Tested between two separate staging servers on their real HTTPS host names |
| **D** | Verified in production |

## 1. Answers

| Question | Answer |
|---|---|
| 1. Is HumIQ independently ready? | **Yes.** HumIQ works as an HCM product with no recruitment system: the hire form, the bulk upload and the employee API create joiners and employees on their own, all through the same joining rule (section 5). Its production release depends on HumIQ's own go-live conditions ([HUMIQ_PRODUCT_READINESS_REPORT.md](HUMIQ_PRODUCT_READINESS_REPORT.md)), **not** on RecruitmentEdge |
| 2. Is RecruitmentEdge ready? | **Code: yes; released: no.** Contract 1.1 is built and tested (levels A and B) at RecruitmentEdge commit `a4b9333` (`0bec080`, pushed to its `feature/dec_14_feature` on 2026-12-17, plus one comment fixed for Pint, not pushed), **not merged or released**. RecruitmentEdge's `origin/main` (`7cbc668`) and `origin/production` (`17274e4`) do not contain contract 1.1, and still carry 130 Composer advisories (19 high) fixed in `77875ed` |
| 3. Are both systems technically compatible? | **Yes.** Both test against the same signed contract fixtures (level A), and the full journey and every failure case passed between the two running systems (level B) |
| 4. Has staging integration passed? | **No. It has not run.** There is no HumIQ staging server (`staging.humiq.one` does not resolve), no confirmed RecruitmentEdge staging server, and no staging credentials. Nothing was claimed or faked: the exact procedure is ready ([HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md)) |
| 5. Work before enabling the formal hand-over for an organisation | Yes, five steps (section 13): release RecruitmentEdge `a4b9333`; release HumIQ's final commit; pass the staging rehearsal (level C); connect the production pair; the owner's written approval. Until then organisations keep the existing "on acceptance" trigger |
| 6. Work before HumIQ's production release | Only HumIQ's own go-live conditions (audit key and anchors, working SMTP, release by the runbook, statutory verification before the first India payroll). **None of them is RMS work** |

**Recommendation: accept the integration as technically complete and compatible at levels A and B. Do not switch any
organisation to the formal hand-over until the staging rehearsal (level C) passes on both releases.** HumIQ's
production release need not wait for RecruitmentEdge.

## 2. Repositories and final commits

| | HumIQ (`hcms`) | RecruitmentEdge |
|---|---|---|
| Branch | `feature/dec_14_feature` | `feature/dec_14_feature` |
| **Final commit** | **`db76ea56`** (launch closure; `59fbb4b9` plus the entitlement observation window, D71; before them `97fc821b`) | **`a4b9333`** (launch closure: Pint on one comment; before it `0bec080`) |
| Contract 1.1 commits | M2 work (in `15a7ab62` / `07665cef`), fixtures test `803c3582`, closure fixes `1f58eb3e` | `92c55d0` (contract 1.1), `3735b6d` (read-back after employee events), `dcadd96` (read-back after a re-send, hand-overs needing attention), `b05ee80` (a test that read rows without an order), `77875ed` (dependency security update), `2b6b176` (Guzzle 8.8.1), `0bec080` (a test that read the clock twice) |
| On GitHub | `production` = `main` = `test` = `feature/dec_14_feature` = `d07b4d45` (pushed by the owner on 2026-12-17); the launch closure commits after it are not pushed | `feature/dec_14_feature` = `0bec080` (all seven commits); `a4b9333` not pushed; `main` = `7cbc668` and `production` = `17274e4` do not have contract 1.1 |
| Working tree | Clean after the documents commit | Clean |

This work pushed, merged and deployed nothing; the owner pushed both branches on 2026-12-17. The fifth live rehearsal and both suites ran on the new final commits ([HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md) §D, §E).

## 3. Contract and documents

- Contract version **1.1**: [docs/api/rms-handover-contract.md](../api/rms-handover-contract.md) (HumIQ),
  `docs/integrations/humiq-contract-1.1.md` (RecruitmentEdge).
- Generated partner kit: [docs/api/rms-connection-kit.md](../api/rms-connection-kit.md) (`humiq:rms-kit --check`).
- Shared fixtures, byte-identical in both repositories: `candidate.handed_over.json` (signed request),
  `handover.on_hold.json`, `handover.rejected.json`, `document.correction_requested.json`.

## 4. Architecture and security boundary

| Rule | State | Proof |
|---|---|---|
| No shared database, no shared database credentials | Held. HumIQ has no database connection, model, migration or package for RMS, and RMS has none for HumIQ | `IntakeChannelsIndependenceTest` (no connection named for RMS, no `DB::connection` to it in `app/`), `ArchitectureTest`, architecture invariants; RMS reviewed |
| Traffic | HTTPS only between the two, API key bound to one connection, HMAC-SHA256 over `timestamp.body` with a 300 s window, both ways | `RecruitmentConnectionTest`, `RmsContractFixturesTest`; level B: a wrong signature is refused with 401 each way |
| Outbound guards | Public addresses only, no redirects, size limits, literal IP addresses refused (SSRF guard); a staging run must not switch these off | `OutboundSsrfTest`; staging procedure §2 |
| Documents | Signed links valid at most 24 h; HumIQ stores each file privately with its SHA-256 and origin `rms`; salary and bank documents are never taken | `RecruitmentFormalHandOverTest`, `HumiqHandoverTest` |
| Personal data in acknowledgements | References only, never personal data | `RecruitmentFormalHandOverTest` |
| Authority | HumIQ alone verifies documents and confirms joining; RMS's "verified" is kept as information | section 5 |

## 5. HumIQ's lifecycle stays independent

| Rule | Proof (level A) |
|---|---|
| The hire form works without RMS | `IntakeChannelsIndependenceTest` 1 (no recruitment connection exists at all) |
| The bulk upload works without RMS | `IntakeChannelsIndependenceTest` 1 (upload → check → approve → import, a future joining date) |
| The RMS hand-over works on its own, apart from the other two | `RecruitmentFormalHandOverTest`, `RecruitmentHandOverTest` |
| All three channels meet the same joining rule | `IntakeChannelsIndependenceTest` 2: the three refusals are identical; `JoiningReadinessTest` |
| A hand-over creates an upcoming joiner, never an employee | `IntakeChannelsIndependenceTest` 2, `RecruitmentFormalHandOverTest`; level B step 4 |
| RMS's document verification is never HumIQ's | `IntakeChannelsIndependenceTest` 2, `JoiningReadinessTest`; level B step 7 |
| HumIQ has the final word on documents and joining | `ConfirmJoiningAction` is the only way in; level B steps 11–14 and case "joining gate not met" |

## 6. Full journey (level B)

Run on 2026-12-16 with HumIQ `9aad016c` on 127.0.0.1:8120 and RecruitmentEdge `3735b6d` on :8121, each with its own
fresh database and queue worker. The fixes the run found (section 11) were applied to both running copies during the
run; they are now commits `1f58eb3e` (HumIQ) and `dcadd96` (RecruitmentEdge). Three time stand-ins were used, each
logged: retry and read-back times made due at once, one document link's expiry moved into the past, and RMS's attempt
limit set to 3. Evidence: `~/.cache/humiq-rms-live2/evidence/` (steps log, both access logs, both databases'
extracts, worker logs; checked to hold no API key or secret).

**Re-run after the dependency updates (2026-12-17, 01:20 → 01:36 IST).** After both repositories took the dependency
update (S21) and RecruitmentEdge's D4 and D5 fixes, the whole journey and every failure case ran again, the same way,
with HumIQ `2cb7fb95` and RecruitmentEdge `77875ed` on fresh databases. **All 16 steps and every failure case passed,
with no code changed and no defect found.** D1, D2 and D3 now held from the code itself: the first re-send recovered
the expired files, a re-send was read back 30 s and 31 s after delivery, and both bulk replays were audited for every
delivery. B needed one re-send fewer, so RecruitmentEdge sent 15 events instead of 16; final states and dates match
the first run. Evidence: `~/.cache/humiq-rms-live3/evidence/` (checked to hold no key, secret or `APP_KEY`). The
table below is the first run; the re-run's results are the same step for step.

**Fifth run, launch closure (2026-12-17 19:38 → 19:48 IST).** HumIQ `59fbb4b9`, RecruitmentEdge `a4b9333`: the journey and every failure case again, plus no employee from an offer, non-joining, an unknown department, an out-of-order event and joining-date changes during outages on both sides. **83 checks passed, 0 failed** ([HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md) §E).

**Re-run on the then-final commits (2026-12-17).** After Guzzle 8.8.1 (S22) in both repositories, with HumIQ `97fc821b` and
RecruitmentEdge `0bec080` on fresh databases: **all 16 steps and every failure case passed, with no code changed and no defect found** (07:33 → 07:44 IST). Real HTTP ran in every direction on Guzzle 8.8.1: events to HumIQ, webhooks to RecruitmentEdge, document fetches, read-backs and the wrong-signature calls. Counts equal the third run: RecruitmentEdge 15 events (19 attempts); HumIQ 15 inbound (14 applied, 1 refused by design); 12 webhooks (32 attempts, 4 replays), all processed once by RecruitmentEdge; 7 documents stored with matching SHA-256. Access logs: HumIQ 15 × 202, 10 × 200, 1 × 409, 1 × 401; RecruitmentEdge 12 × 202, 7 × 200, 4 × 403 (the expired links), 1 × 401; no 5xx. D1, D2 (read back 31 s and 30 s after the re-sends) and D3 (`WEBHOOK_REPLAYED` 0 → 2 → 4) held, and the list of hand-overs needing attention (G1) was checked at five points. Evidence: `~/.cache/humiq-rms-live4/evidence/` (no key, secret or `APP_KEY` in it).

| # | Step | HumIQ shows | RecruitmentEdge shows | Result |
|---|---|---|---|---|
| 1 | Connection test | Health connected | "HumIQ accepted the API key, the integration code and the signature" | Pass |
| 2 | Offer released and accepted | Hand-over pending, waiting for the formal hand-over | Offer events delivered | Pass |
| 3 | Formal hand-over approved | — | `HO-2026-000001` sent, approver recorded in RMS | Pass |
| 4 | Upcoming joiner | EMP00001 in pre-boarding, source RMS | Upcoming in HumIQ | Pass |
| 5 | Documents retrieved | Offer letter and identity proof stored, once each | Fetch count 1 each | Pass |
| 6 | SHA-256 | Hashes match RMS's | Same hashes on the transfers | Pass |
| 7 | HumIQ document review | Both pending; RMS's "verified" not trusted | — | Pass |
| 8 | Rejection | Identity proof rejected with a reason | — | Pass |
| 9 | Correction request received | `document.correction_requested` delivered | Candidate document rejected with HumIQ's reason | Pass |
| 10 | Corrected document re-sent | New file stored pending; the offer letter not fetched again; the rejected file not sent again | Times sent 2 | Pass |
| 11 | HumIQ verification | Both verified by HR | — | Pass |
| 12 | Joining approval | Approved by a second user | — | Pass |
| 13 | Joining readiness | Refused twice with the unmet items, then all met | — | Pass |
| 14 | Joining confirmed | EMP00001 joined, on probation | — | Pass |
| 15 | `employee.joined` received | Delivered | Link joined, hand-over Joined | Pass |
| 16 | Final reconciliation | Status joined | Read-back joined, hand-over closed | Pass |

## 7. Failure cases (level B)

| Case | Result |
|---|---|
| Same event delivered twice | 200 "replayed"; no second event, no second employee |
| Same event id, different body | 409 `idempotency_conflict`; nothing changed |
| Invalid signature, each way | 401 on both sides; HumIQ audits the refusal |
| Expired document link | The fetch fails with a clear message; "Fetch again" fails too (the link is still expired); a re-sent hand-over's fresh link stores each file once — **after fix D1** |
| HumIQ unavailable | RMS retried with the same event id; delivered once; dates match |
| RMS unavailable | HumIQ retried 5 times, dead-lettered, waited the next event behind them; bulk replay delivered each once — **audited after fix D3** |
| Dead letter and replay on RMS | Failed after its attempt limit; an admin's Retry (audited) delivered it once |
| Unknown designation | HumIQ parks it for HR and sends `handover.on_hold`; RMS shows "waiting on HumIQ HR"; mapped and reprocessed: upcoming joiner |
| Joining requirements switched on | Verified documents and an approved joining approval required (steps 11–14) |
| Candidate who does not meet the joining gate | Refused with the unmet items; stays pre-boarding; RMS receives no `employee.joined` |
| `handover.rejected` | HumIQ refuses a company the connection may not hire into and sends `handover.rejected`; RMS shows "RMS must act"; after the fix and a re-send, an upcoming joiner |
| Hand-over re-sent for someone HumIQ already has | RMS shows the current state 30 s later — **after fix D2** (it showed "Sent to HumIQ" until the next day) |
| No duplicates after any retry or replay | 3 employees for 3 offers; one `employee.joined`; lifecycle records unchanged by replays |

## 8. Event delivery

| Direction | Events | Result |
|---|---|---|
| RecruitmentEdge → HumIQ | First run: 16 outbox events, 20 attempts. Final code: 15 events, 19 attempts (15 answered 202, 4 network errors during the outage case) | All delivered. HumIQ (final code): 15 events, 15 distinct ids, 14 succeeded, 1 refused by design (the `handover.rejected` case) |
| HumIQ → RecruitmentEdge | 12 webhook deliveries, 32 attempts in both runs (the extra attempts are the outage cases; 4 replays on the final code) | All 12 delivered; RMS processed 12, each once, 12 distinct ids |
| Acknowledgements after each step | `employee.created`, `document.correction_requested`, `handover.on_hold`, `handover.rejected`, `employee.joining_date_changed`, `employee.joined` | Both systems showed the same hand-over status after every one |

## 9. Document integrity

- Every file HumIQ stored carries the SHA-256 RecruitmentEdge sent; a file not matching its hash is never stored
  (level A: `RmsContractFixturesTest`).
- Each file was fetched once; a re-send never fetched a stored file again; a rejected file was not sent again.
- HumIQ's end state: 7 documents (2 verified by HumIQ HR, 1 rejected, 4 pending for the two joiners still to join).
- Final-code re-run: all 7 stored files match RecruitmentEdge's transfer hashes and, by `sha256sum`, its source files;
  nothing was fetched twice (7 transfers fetched once, the 4 refused fetches of expired links not counted).

## 10. Monitoring and recovery for administrators

| Need | HumIQ | RecruitmentEdge |
|---|---|---|
| Failed and pending inbound hand-overs | Recruitment connection: events with a status filter; Reprocess, Close, Answer | Outbox with a Failed filter |
| Failed outbound acknowledgements, retries, dead letters | Webhook deliveries: Failed and Waiting-to-retry tabs, attempt history, Replay, bulk replay, Acknowledge | Outbox: attempt history, Retry, Dismiss |
| Reconciliation mismatches | Status endpoint for RMS | Read-back problems count and list |
| Documents awaiting verification | Upcoming joiners: documents to verify, ready to join; hand-overs "documents not taken", Fetch again | Documents HumIQ asked to replace, per candidate |
| Hand-overs on hold, refused, or needing a person | Events "needs review" | **New:** Hand-overs section on the HumIQ HRMS page, with counts by status and a "Needs attention" list (G1) |
| Safe retry and replay | Idempotent by event id; replay and reprocess audited; no second employee (level A and B) | Retry audited; repeats change nothing (level A and B) |

## 11. Defects found and fixed

| # | System | Defect | Fix | Proof |
|---|---|---|---|---|
| D1 | HumIQ | A file whose link had expired stayed failed even when RMS sent the hand-over again with fresh links | The re-sent event's fresh link is used for a failed or unused file | Test fails without the fix, passes with it; level B |
| D2 | RecruitmentEdge | After a re-send for an existing joiner, RMS showed "Sent to HumIQ" until its daily read | Read back 30 s after delivery | Test fails without the fix, passes with it; level B |
| D3 | HumIQ | A replay from a list could put a delivery back to pending without its audit entry | The endpoint is loaded before anything changes | New test; level B (a two-delivery bulk replay audited both) |
| G1 | RecruitmentEdge | Hand-overs needing attention were visible only on each candidate's page | Hand-overs section on the HumIQ HRMS page | Test |
| T1 | RecruitmentEdge test | A connection test compared the sent files in database order with the payload, which lists them by id; it failed once at `dcadd96` | The test orders by id, as the product does (`b05ee80`) | 231 passed at `b05ee80` |
| S21 | Both | The dependency audit of 2026-12-16 night found advisories published 2026-12-10 → 16: HumIQ 34 (Symfony, nette; 8 high); RecruitmentEdge 130 Composer (Laravel 13.30, Filament 5.8.3, Livewire, Guzzle 8.1, Symfony 8.1, PhpSpreadsheet, pdfparser and others; 19 high) and 5 npm build-tool (2 critical) | Updates within the existing constraints: HumIQ `2cb7fb95`; RecruitmentEdge `77875ed` (Laravel 13.48, Filament 5.12.6, Guzzle 8.8, Symfony 8.2.2; npm lock fixed) | Both audits clean; whole suites and the live journey on the updated code (section 12) |
| D4 | RecruitmentEdge | With Filament 5.12 a wrong MFA code at staff sign-in ended in a server error: the sign-in page read Filament's sealed challenge as a bare user id, which 5.12 replaced with a sealed array (found by the whole RMS suite after the update) | The page asks Filament for the challenged person (`getUserUndertakingMultiFactorAuthentication`, which also checks the user and password keys); the failed challenge is still audited | `MfaTest` (sign-in challenge, audit asserted) |
| D5 | RecruitmentEdge | The read-back job (`ReconcileHumiqHandover`, contract 1.1) declared no backoff and no `failed()` handler, which RMS's queue contract requires of every job; the whole RMS suite had not been run on the contract 1.1 commits, only its API and regression sets | `backoff` and a `failed()` that logs the hand-over id and exception class (the hand-over stays due, so the sweep queues the read again) | `QueueContractTest` |
| S22 | Both | On 2026-12-17 a Guzzle advisory published that night (GHSA-jxpx-53gf-mvvw, high): on CLI application servers a request's `Proxy` header became the outbound proxy. Both systems run on PHP-FPM, so it was not reachable | Guzzle 8.8.1 (HumIQ `97fc821b`, RecruitmentEdge `2b6b176`) | Both audits clean; HumIQ's HTTP, webhook and integration tests 318 passed; RecruitmentEdge whole suite; the live journey re-run |
| T2 | RecruitmentEdge test | An entitlement test built an override's end twice with `now()`; a clock tick between the calls made the second a change (seen once, on `2b6b176`) | One end for both calls (`0bec080`) | Fails with a one-second step before the fix, passes after |

Tests adapted to the updated packages, each after checking the behaviour still holds: Filament 5.12 keeps notices in a
cache mailbox instead of the session (calendar, credential and portal-link tests read the mailbox); Livewire 4.4.13
lets nothing but its own load run on a lazy placeholder, and Filament's bell lists notifications only while open (the
tenant-switching test loads and opens the bell as a browser does); Filament renamed its per-account MFA set-up limiter
key (the throttle test uses Filament's own identifier).

Observations kept, not defects: HumIQ's health badge shows "auth_failure" for 24 hours after one bad signature;
a refused first hand-over counts as one failed event until HR closes it; an RMS candidate page still lists a document
HumIQ asked to replace after the replacement was accepted.

## 12. Test evidence (level A)

| Run | Code | Result |
|---|---|---|
| HumIQ full suite (Unit + Feature), final code | `db76ea56` | **4,183 passed, 0 failed, 0 skipped** (72,514 assertions) |
| RecruitmentEdge whole suite (`tests/Unit` + `tests/Feature`), final code | `a4b9333` | **3,098 passed, 0 failed, 0 skipped** (51,264 assertions) |
| HumIQ concurrency suite on MariaDB 10.11.20 (includes the hand-over race), final code | `db76ea56` | **149 passed, 0 failed, 0 skipped (900 assertions, 33 min)** |
| HumIQ full suite (Unit + Feature) | `97fc821b` | **4,157 passed, 0 failed, 0 skipped** (72,205 assertions) |
| HumIQ intake, integration, webhooks, upcoming joiners, enterprise, outbound guards | D1 and D3 fixes (working tree, committed as `1f58eb3e`) | **130 passed, 0 failed** (1,419 assertions) |
| HumIQ intake channels without RMS, intake, integration, upcoming joiners, employee import | same | **113 passed, 0 failed** (1,125 assertions) |
| RecruitmentEdge whole suite (`tests/Unit` + `tests/Feature`) | `0bec080` | **3,098 passed, 0 failed (51,264 assertions)** |
| HumIQ unit tests and every HTTP, webhook and integration test, on Guzzle 8.8.1 | `97fc821b` | **318 passed, 0 failed** (8,083 assertions) |
| RecruitmentEdge `tests/Feature/Api` + `tests/Unit/Api` | `b05ee80` (before the dependency update) | **231 passed, 0 failed** (2,933 assertions) |
| RecruitmentEdge tenancy, joining, documents, portal, security, governance, hardening, audit | `b05ee80` (before the dependency update) | **485 passed, 0 failed** (2,637 assertions) |
| HumIQ concurrency suite on MariaDB 10.11.20 (includes the hand-over race) | `97fc821b` | **148 passed, 0 failed, 0 skipped (899 assertions, 38 min)** |

## 13. What remains

Before an organisation switches to the formal hand-over:

1. **RecruitmentEdge release.** Merged into its `production` (`ab1da7e`, read on 2026-12-19). Deploy it, to staging first.
2. **HumIQ release.** Pushed (`origin/production` = `8682cefb`). Deploy it.
3. **Staging rehearsal (level C).** Two separate staging servers on HTTPS host names, credentials, staging mail that
   reaches nobody, queue workers and schedulers on both; then the procedure in
   [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md). Record the result in
   [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md).
4. **Production connection.** Create the production pair the same way; a new connection's receiver gets all seven
   events. On a receiver created before the release, tick the three acknowledgements (`handover.on_hold`,
   `handover.rejected`, `document.correction_requested`).
5. **Owner's written approval** to switch the organisation's trigger to the formal hand-over.

Not needed for HumIQ's own production release: any of the five.

Limitations that stay: who in RMS approved a hand-over is not sent (HumIQ shows the time and reference); HumIQ confirms
every joining date it applies, also one RMS sent (RMS treats an unchanged date as a no-op); outbound calls need host
names, not literal IP addresses (by design). Full list: [HUMIQ_KNOWN_LIMITATIONS.md](HUMIQ_KNOWN_LIMITATIONS.md) §2.
