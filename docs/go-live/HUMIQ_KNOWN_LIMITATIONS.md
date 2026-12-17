# HumIQ — known limitations

Status: 2026-12-17 (acceptance closure; RecruitmentEdge integration closure; launch closure). What the release does not do, or does with a stated limit, and what each means for a customer.
Intake and RMS detail: [docs/hcm-programme/13-known-limitations.md](../hcm-programme/13-known-limitations.md).

## 1. Product scope

| # | Limitation | Effect | Plan / decision |
|---|---|---|---|
| K1 | Payroll periods are monthly only | Weekly or fortnightly paid staff (daily-rated contract labour) cannot be paid in HumIQ | D27: build with the first customer who needs it |
| K2 | India statutory rule packs (PF, ESI, PT, LWF, TDS, gratuity, bonus) are in force but **not verified** by a second administrator. The seven open regulatory notices are each answered by a corrected version (EPF v4: the September 2026 split, D64; TDS v5: the Income-tax Act, 2025 labels and home-loan interest, D65); an administrator resolves them. A few figures still lack an official source (the gratuity and bonus-eligibility ceilings' notifications, several PT/LWF start dates) | With `humiq.compliance.enforce_verified_rules` on (production default) payroll refuses unverified rules until a reviewer verifies them; HumIQ makes no legal compliance claim | Owner action with a compliance reviewer (roadmap M14), following [india-statutory-verification-worksheet-2026-12.md](../compliance/india-statutory-verification-worksheet-2026-12.md) |
| K3 | Plans and entitlements run in shadow mode (recorded, not enforced) | Organisations are not blocked at plan limits | SaaS.3 decision; owner decides when to enforce |
| K4 | Subscription payments are in test mode | No real billing | Activating a live payment provider is a paid external step (owner) |
| K5 | SMS, WhatsApp and push have no provider | Those channels are recorded "Not sent" (reason: no provider); in-app and e-mail work | Paid providers, owner decision |
| K6 | Letters e-signature is HumIQ's own simple electronic signature (typed name, consent, evidence certificate); no Aadhaar eSign or digital-certificate signing, and the external-provider adapter has not run against a live provider | Good for employment letters accepted electronically; a document the law requires to carry an Aadhaar eSign or digital signature (IT Act, Second Schedule) still needs such a provider. The signed copy of a Word letter prints its text, not its Word layout. Signers need a HumIQ sign-in; notices are in-app | Contract a provider, test its sandbox through the REST adapter (D54) |
| K7 | Hourly leave: unpaid hourly leave never cuts pay by the hour | Pay changes only where the shift's own short-hours rule turns the day into a half day; minutes are recorded (D39) | Hour-based pay cut would need an hourly pay rule the organisation sets |
| K8 | Hourly leave types cannot be encashed and are left out of day totals | Encashment is per day; reports of "days taken" skip hourly leave (D36, D40) | — |
| K9 | A salary payment line carries the whole net pay | Where reimbursements are paid separately, the bank row differs and is flagged; record it by hand (D47) | — |
| K10 | Payment reconciliation does not talk to a bank | Bank files are downloaded and response files uploaded by hand; nothing is sent to a bank (D46) | Bank API integration is a paid external step |
| K11 | No split shifts; attendance devices push only | Two-part shifts must be modelled as two shifts or overtime; pull-mode devices need middleware | Post-go-live |
| K12 | Internal openings: no automatic matching of people to openings | Employees apply; HR shortlists | Post-go-live |
| K13 | Content-Security-Policy limited to `frame-ancestors` | Script injection defence relies on output escaping and sanitising (tested), not on CSP | Nonce-based CSP post-go-live |
| K14 | *Resolved 2026-12-15 (D48 revised).* Audit events now store the company, department and location of the moment, sealed in the hash | Events written before the release have no stored organisation: the change-history filter falls back to the people in that unit now for them | — |
| K15 | *Resolved 2026-12-15 (D52 revised).* The asset register, details, search, edits, request fulfilment and reports follow the reader's company, location and department limits | The assets API (`/api/v1/assets`) stays organisation-wide: an API key acts for the organisation and only an administrator issues one with `assets.read` | — |
| K16 | HumIQ confirms every joining date it applies with `employee.joining_date_changed`, also a date RMS itself sent | RMS treats an unchanged date as a no-op (rehearsed 2026-12-16), so there is no loop; other receivers hear every change | Contract behaviour, kept |
| K17 | A code rollback across this release leaves a boundary in the audit check | Older code cannot read keyed hashes: its `humiq:audit:verify` reports a break at the first event this release wrote, and this release later reports "unkeyed event after keyed events" where the older code wrote. The schema rollback itself is refused once events exist (D60) | Fix forward; if a rollback happens, record its window in the release record (runbook §5) |
| K18 | Audit history shows times on the reader's clock with the zone (user's time zone, else the organisation's, default IST; launch closure 2026-12-17); most other list screens (for example Letters "Issued at") still show the stored UTC time without a zone | A time on those lists reads 5½ hours behind IST. Dates (joining, leave, pay periods) are not affected | One display time zone for every screen needs the date-time pickers to store through it as well; post-go-live |
| K19 | Some actions write two audit rows for one change: the model's field changes, and the named event with its context. Examples: recording an external learning certificate (CREATE plus `external_certificate_recorded`), generating a letter (CREATE plus the template), an employee's move to pre-boarding or to not joined (UPDATE plus the from / to and the reason) | The audit history lists both; the record itself changes once | Kept: the named event carries what the field rows do not (who did it for whom, why) |

## 2. Intake and RMS

| # | Limitation | Effect |
|---|---|---|
| K20 | RecruitmentEdge's side of contract 1.1 is in its own repository (final commit `0bec080`, pushed to its `feature/dec_14_feature` on 2026-12-17, not merged or released) and is released separately. RecruitmentEdge's `origin/production` (`17274e4`) also still carries 130 Composer advisories (19 high) and the Guzzle advisory of 2026-12-17, fixed in `77875ed` and `2b6b176` | Connections that use the formal hand-over need the RMS release; until then keep the "on acceptance" trigger. HumIQ itself does not depend on it. See [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) |
| K21 | The hand-over was proved between two running systems on one machine (level B, 2026-12-16, and again on 2026-12-17, last on the final commits of both: the whole 16-step journey and every failure case), **not between separate staging servers (level C) or in production (level D)**: no staging servers or credentials exist | Run [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md) before an organisation switches to the formal hand-over |
| K22 | Who in RMS approved a hand-over is not sent | HumIQ's audit shows the hand-over time and reference |
| K23 | Receivers made before contract 1.1 are not subscribed to the three acknowledgement events (D4); a receiver set up now gets all seven by default | Tick `handover.on_hold`, `handover.rejected`, `document.correction_requested` on an older receiver once the RMS release is live |
| K24 | HumIQ's connection health shows "auth_failure" for 24 hours after a single refused signature, even when everything else is healthy | Informational; the events and deliveries show the true state |

## 3. Verification limits

| # | Limitation | Effect |
|---|---|---|
| K30 | Feature tests run on SQLite in memory (a guard refuses any other database so a test can never wipe a real one) | Database-server behaviour is covered by the concurrency suite (`tests/MySql`, on MySQL 8.4 and on MariaDB 10.11.20: 148 passed on the final code) and by the MariaDB staging rehearsal (migrations, seeding, rollback, restore, operations), not by the whole feature suite |
| K31 | *Resolved in part 2026-12-16.* The release, a restore and the operations checks were rehearsed on a private MariaDB 10.11.20 copy, and the concurrency suite passes there (HUMIQ_TEST_REPORT.md §3); the production server itself (its exact MariaDB version and settings) was never seen | `humiq:release:check --stage=before` on production reports the server version, engine and isolation level before anything changes; take the backup first ([runbook](HUMIQ_DEPLOYMENT_RUNBOOK.md)) |
| K32 | SQLite cannot run a full `migrate:reset` (70 older migrations drop foreign keys by name, which SQLite does not support) | Full reset verified on MySQL only; SQLite replay covers fresh install, seeding, this programme's rollback and re-apply |
| K33 | No load test and no third-party penetration test | Performance and security are verified by code review and automated tests only |
| K34 | No production verification of any kind | Production checks are listed in the runbook (section 4) |

## 4. Operational

| # | Limitation | Effect |
|---|---|---|
| K40 | `humiq:backup` writes dumps on the app host | Copying them off the host, encrypted, is the operator's job (or use provider snapshots) |
| K41 | Error alerts go in-app, by e-mail and to one optional webhook | No paging service; e-mail depends on working SMTP (local and production SMTP credentials were rejected in December 2026) |
| K42 | Audit anchors protect only if the anchor disk is outside the database owner's reach | The default `local` disk is for development. The release check fails when anchors share the application's disk or `storage/`; the rehearsal used a separate folder, production needs an object-lock bucket or storage under another account (runbook §2.4) |
