# 4. Prioritised roadmap

Order: protect people's data and money first, then make intake trustworthy end to end, then correct wrong results, then
close functional gaps. Each milestone ships with tests and leaves every switch off (behaviour as before) unless the
change is a defect fix.

| Milestone | Scope | Status |
|---|---|---|
| **M0** Audit and baseline | Capability matrix, findings, decision log; make the suite load again (C1) | done |
| **M1** One joining rule for every channel | Pre-hire case = upcoming joiner; `JoiningReadiness` (documents uploaded / verified by HR, details, preboarding tasks, approval workflow), `ConfirmJoiningAction`, engine guard, direct-hire exemption, Upcoming joiners readiness and source, API 422; probation consistency (C5) | built, tested |
| **M2** Formal RMS hand-over | `candidate.handed_over` trigger (default for new connections), hand-over fields, document origin + SHA-256, never trusting RMS verification, acknowledgements (`handover.on_hold`, `handover.rejected`, `document.correction_requested`), status endpoint, key binding on reads, contract 1.1 and kit | built, tested |
| **M3** Security fixes | S1 API key scopes capped by the issuer's permissions; S2 channels without a provider are never recorded as sent; S4 export permission checks and auditing; S3 leaver sign-in ends after the last working day (decision log D14–D17) | built, tested |
| **M4** Intake follow-ups | Recruitment hand-over dataset `recruitment_hand_overs` + two library reports (built, tested); position and reporting rows follow the real joining day (built, tested); automatic joining-approval start, parked-reason analytics, RMS-side build of contract 1.1 (RMS team) | partly built |
| **M5** Wrong results | Half-day holidays in attendance (C6); notice buyout (C7) | planned |
| **M6** Operability | Error tracking and alerting hook, failed-job screen, keyed audit chain with an external anchor, API deprecation policy | planned |
| **M7** Manager self-service and approvals | Managers initiate transfer / promotion / manager change through workflows; promotions through `PromoteEmployeeAction` with approval; promotion and revision letters drafted | planned |
| **M8** Documents governance | Category-level access, retention schedules for live employees | planned |
| **M9** Leave and payroll depth | Hourly leave; non-monthly pay periods; per-employee payment reconciliation | planned |
| **M10** Talent depth | Internal job postings, skill matrix view, asset loss liability, grievance escalation and history | planned |
| **M11** Statutory verification | Second-admin verification of the India rule packs (needs the owner's compliance reviewer) | owner action |

Owner decisions that would change this order are listed in [decision-log.md](decision-log.md).
