# HumIQ — master roadmap

Status: 2026-12-17 (acceptance closure; RecruitmentEdge integration readiness closure; push status; launch closure). For the owner. One roadmap for the HCM programme (prompts of 2026-12-14). It replaces
`docs/hcm-programme/04-roadmap.md` as the plan of record; that file keeps the intake programme's history.

Priority order: people's data and money first, then trustworthy intake, then wrong results, then functional gaps, then
operability and go-live. New behaviour ships off (as before) unless it fixes a defect or a security gap.

## 1. Milestones

| # | Scope | Status |
|---|---|---|
| M0 | Audit, capability matrix, decision log; suite loads again (C1) | Done |
| M1 | One joining rule for every intake channel: `JoiningReadiness`, `ConfirmJoiningAction`, lifecycle guard, direct-hire exemption | Done, tested |
| M2 | Formal RMS hand-over (contract 1.1, HumIQ side): `candidate.handed_over`, document origin and SHA-256, acknowledgements, status endpoint | Done, tested (HumIQ side) |
| M3 | Security fixes S1–S5: API key scope ceiling, no false "sent", leaver sign-in ends, export checks, bound integration reads | Done, tested |
| M4 | Intake follow-ups: hand-over dataset and reports, rows follow the real joining day, **automatic joining-approval start** (D24) | Done, tested |
| M5 | Wrong results: half-day holidays (C6, D20), notice buy-out and waiver (C7) | Done, tested |
| M6 | Operability: error tracking and alerts, failed-job screen, heartbeats, keyed audit chain with external anchors (S6, D22), API deprecation policy (D26), backup command (D25) | Done, tested |
| M7 | Manager self-service: promotion, transfer and manager-change requests with approval; promotions through `PromoteEmployeeAction`; promotion and revision letters drafted (off by default) | Done, tested |
| M8 | Documents governance: restricted document types, retention per type, legal holds | Done, tested |
| M9 | Leave and payroll depth: hourly leave (D36–D40); per-employee payment reconciliation (D41–D47); non-monthly pay periods **not built** (D27) | Done, tested (weekly / fortnightly pay deferred) |
| M10 | Talent and service depth: internal openings, skill matrix, asset loss liability, grievance escalation and history, fixed-term contract extensions, IT access onboarding items, alumni feedback, managers' monthly team register | Done, tested |
| M10a | Go-live review fixes: restricted documents in notifications (D49), Finance and Department Head roles and the department-head approver (D50), audit filter wording (D48), asset reports follow the reader's scope (D51), APP_KEY rotation keeps the audit chain verifiable; tests for confirmation letters, review history, asset reports, leave notification rules | Done, tested |
| M11 | Pre-boarding sign-in (WRK-7, D21) | Done, tested |
| M12 | RMS side of contract 1.1 (RecruitmentEdge repository) | Done, tested (RecruitmentEdge final commit `0bec080`, pushed to its `feature/dec_14_feature` on 2026-12-17, not merged or released); the whole journey and every failure case passed between two running systems on one machine (level B), not on staging: [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) |
| M13 | Verification: full suite (SQLite), MySQL 8.4 concurrency suite, migration replay (fresh, rollback, re-apply, seed, repeat) | Done on 2026-12-15 (4,088 tests); repeated on the final code in the closure (M16) |
| M14 | Statutory verification: second-administrator verification of the India rule packs | **Owner action** (needs the compliance reviewer). The open regulatory notices and the data that blocked verification were fixed in the integration closure (M17); the worksheet makes the verification a checklist |
| M15 | Production release | **Requires authorised production action** (the owner pushed `09b52a53`, final code `97fc821b`, to `origin/production` on 2026-12-17; deployment not confirmed here; go/no-go sheet in [HUMIQ_LAUNCH_REVIEW_PACK.md](HUMIQ_LAUNCH_REVIEW_PACK.md)): [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md) |
| M16 | Acceptance closure (2026-12-15/16): capability reconciliation (282 of 288 complete), asset register scope (D52 revised), audit organisation at the time (D48 revised), letters e-signature (D54), release checks (D55), no hard-coded statutory figures (D56), MariaDB 10.11 staging rehearsal with operations checks and the fixes it found (D57–D62) | Done, tested: [HUMIQ_OWNER_ACCEPTANCE_REPORT.md](HUMIQ_OWNER_ACCEPTANCE_REPORT.md) |
| M17 | RecruitmentEdge integration readiness closure (2026-12-16): one final commit per repository, contract 1.1 verified on both sides, the 16-step journey and every failure case between two running systems (fixes D1–D3, G1), acknowledgement set-up, administrators' monitoring, intake channels proved independent of RMS, staging procedure; statutory notices fixed; dependency audits clean in both repositories (S21, S22) | Done, tested (levels A and B); **staging (level C) not run: no staging servers or credentials** — [HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md](HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md) |
| M18 | RecruitmentEdge staging rehearsal and switch-on per organisation | **Owner / operator action**: [HUMIQ_RMS_STAGING_REHEARSAL.md](HUMIQ_RMS_STAGING_REHEARSAL.md), runbook §8. Not a condition of HumIQ's release |
| M19 | Launch closure (2026-12-17/18): the three untested parts of complete rows done by hand in the browser and given tests (external learning certificates, pre-joiner profile editing, the default Appointment letter); the seven defects they found fixed (D68–D70); tests held to production's column limits (D67); the entitlement observation window on the application clock (D71, found by the full suite); Punjab and Tamil Nadu LWF dates and the bonus ceiling from official gazettes; the RecruitmentEdge live rehearsal repeated with joining-date changes, non-joining, an unknown department and an out-of-order event; runbook first sign-in → first payroll and incidents | Done, tested: [HUMIQ_LAUNCH_CLOSURE_REPORT.md](HUMIQ_LAUNCH_CLOSURE_REPORT.md) |

## 2. After go-live (not in this programme)

| Item | Why later |
|---|---|
| Weekly / fortnightly pay periods | Market pays monthly (D27); build with the first customer that needs it |
| Entitlement enforcement (plans) | Shadow mode by design (SaaS.3); owner decides when to enforce |
| Payment provider live mode | Paid external activation; owner action |
| SMS / WhatsApp / push providers | Paid external services; recorded as "not sent" until a provider is connected |
| Aadhaar eSign / digital-certificate signing for letters | HumIQ's own e-signature is built (D54); a regulated signature needs a contracted provider through the REST adapter |
| Split shifts; pull-mode attendance devices | Functional depth beyond the audit's gaps |
| Matching people to internal openings; mobility recommendations | Talent depth |
| Production MariaDB checks and a restore rehearsal on the production host | Rehearsed on a private MariaDB 10.11.20 copy; the production host needs production access |
