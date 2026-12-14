# 12. Test and acceptance report

Environment: this development machine, Pest 5.2 on SQLite in memory (`APP_ENV=testing`), with the configuration, route
and event caches pointed at missing files so no cached configuration can reach a real database. Every run was a capped
`systemd-run` unit, one PHP process at a time. Logs: `~/.cache/humiq-hcm-2026-12-14/` (outside the repository).

## Baseline at `01dcdd7e`

| Run | Result |
|---|---|
| Full suite as committed | Did not load: `Cannot redeclare function invitationToken()` (two test files, since 4d86858a) |
| After renaming the Website test helper (`websiteInvitationToken`) | Loads. Baseline run of 24 shards stopped early for memory (183 tests passed, 0 failed); see decision log D13 |

## Programme tests

| File | Covers | Result |
|---|---|---|
| `tests/Feature/Intake/JoiningReadinessTest.php` | Joining as before with no requirement; real joining date, probation and planned position moved; confirmation-policy probation for RMS joiners; future dates and non-joiners refused; documents verified by HR (uploader cannot); profile sections; mandatory preboarding tasks only; approval workflow (request, wait, reject, re-request, approve); engine guard on any pre-joining → joined move; direct-hire exemption; RMS documents never trusted; API 422 then 200 | passed |
| `tests/Feature/Intake/RecruitmentFormalHandOverTest.php` | Hand-over trigger waits on release / acceptance, creates on `candidate.handed_over` with its fields (and shows it on the connection page); idempotent repeats; missing reference → `handover.rejected`; parked mapping → `handover.on_hold` without personal data; document origin, SHA-256, pending status; HR rejection → `document.correction_requested`; status endpoint (own key 200, other connection / unbound key 403, other organisation 404); older connections can switch; earlier triggers still work; hand-over dataset and reports | passed |
| `tests/Feature/Security/ProgrammeSecurityFixesTest.php` | S1 API key ceiling (issue, add scope, keep, rotate); S2 not sent without a provider; S4 export refused for the page and for a schedule; S3 sign-in ends after the last day, comes back on withdrawal or a later last day, rule switch | passed |
| Changed existing tests | `RecruitmentConnectionTest` (accepted event types now include `candidate.handed_over`), `NotificationEngineTest` (SMS is `not_sent`, not `sent`), `BirthdaysTest` (download audited), `WebsiteCmsTest` (helper rename) | passed |

## Runs

| Run | Scope | Result |
|---|---|---|
| Focused 1 | Intake, Integration, Lifecycle, Onboarding, Documents, Employment, Enterprise, Api, Workflow + document rules, workforce policies, setup, hire wizard, induction tasks, upcoming joiners, webhook operations, API key hardening, lifecycle gates, employee and onboarding page renders, API platform, employment requirements paths | **370 passed, 0 failed** (5,027 assertions, 19 min) |
| Focused 2 | Changes made after focused 1 started: intake, security fixes, birthdays, notifications, API keys, analytics, exits, separation desk, report library, connection page | **158 passed, 0 failed** (5,080 assertions, 7 min) |
| Full suite | Unit + Feature, 24 shards on the changed tree | pending |

## Acceptance against the programme's requirements

| Requirement | Evidence |
|---|---|
| An offer release alone never creates an active employee | A release creates at most an upcoming joiner (and on hand-over connections nothing); only Mark as joined makes an employee (JoiningReadinessTest, RecruitmentFormalHandOverTest) |
| Trigger = formal, authorised hand-over; eligibility documented and configurable | `candidate.handed_over`, contract §3 and §8, connection trigger setting |
| HumIQ creates a pending pre-hire case and verifies documents itself | Upcoming joiner + pending documents + `require_verified_documents` |
| Activation only after configured requirements and approvals | `JoiningReadiness` enforced in the lifecycle engine |
| Idempotency, retries, dead letter, acknowledgements, status | Existing hub tests + new acknowledgement and status endpoint tests |
| Security: HMAC, timestamp, replay, tenant-scoped credentials, private files, audit | Existing RMS tests (signature, window, idempotency, tenant isolation, SSRF guard) + key binding on reads |
| No change needed in RMS | Contract 1.1 specified for the RMS team; HumIQ keeps working with today's RMS (earlier triggers tested) |
| No secrets committed, nothing pushed or deployed | Nothing committed |
