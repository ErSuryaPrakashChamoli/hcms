# 2. Current-state audit (2026-12-14, at `01dcdd7e`)

## Method

Read-only review of the code, configuration, tests and documentation, area by area (A–P below), by four parallel
reviewers and the author; every finding cites a file and was checked in the code. The full matrix is in
[03-capability-matrix.md](03-capability-matrix.md). Nothing was run against a real database.

## Findings by severity

### Security

| # | Finding | Where | Status |
|---|---|---|---|
| S1 | An API key can be issued with scopes beyond the issuer's own permissions (the form offers every scope) | `ApiKeys::issue`, `ApiKeyResource.php:66` | **fixed** (M3) |
| S2 | SMS, WhatsApp and push notifications go to a log stub but are recorded as **sent** (a fake success) and are offered in notification rules and workflows | `Notifier::deliver` (~L97), `config/humiq.php` channels | **fixed** (M3) |
| S3 | A leaver keeps sign-in access after the last working day until the exit is completed, which by default waits for an approved settlement | `Exits::complete` (~L390–404), `Exits::tick` | **fixed** (M3, decision log D17) |
| S4 | Export controls inconsistent: report export does not check the permission itself; scheduled reports do not re-check `analytics.export` for the owner; the birthdays CSV is not audited | `ReportExports::export`, `ReportSchedules::runAsOwner`, `Birthdays.php:343-360` | **fixed** (M3) |
| S5 | Any `integrations.read` key of an organisation could read another integration's events and references | `IntegrationController::event/reference` | **fixed** (bound key only, 403) |
| S6 | The audit hash chain is unkeyed (sha256 of previous + payload) and not anchored outside the database | `AuditEvent.php:128` | roadmap (later) |

### Correctness

| # | Finding | Status |
|---|---|---|
| C1 | The whole test suite could not load: two test files declared the global function `invitationToken()` (since 4d86858a, 2026-12-08) | **fixed** (Website helper renamed) |
| C2 | With "refuse joining while a mandatory document is missing" on, every hire with a past or today's joining date was refused (the document gate ran on direct hires) | **fixed** (`hire = direct`) |
| C3 | Mark as joined could end in an error page: the document gate threw an exception the page did not catch | **fixed** (`JoiningNotReady`) |
| C4 | The API lifecycle endpoint moved a joiner to joined without recording the real joining date | **fixed** (`ConfirmJoiningAction`) |
| C5 | Recruitment joiners ignored the confirmation policy's probation; confirming a joining on another day than planned left the probation end where it was | **fixed** |
| C6 | Half-day holidays are processed as full holidays by attendance (the flag is read only by time-office requests) | roadmap M5 |
| C7 | Notice buyout: the policy field exists but nothing reads it | roadmap |

### Functional gaps (partial capabilities)

Hourly leave refused; monthly-only payroll periods; statutory rule packs India only and all still *draft* (await a
second admin's verification); no per-employee payment reconciliation; no document category access restriction or
retention schedule for live employees; managers cannot initiate transfers, promotions or manager changes, and promotions
apply without approval; internal mobility is an interest record only; no skill matrix view; no asset loss or damage
liability; grievance escalation weak and untested; promotion and salary-revision letters not drafted automatically;
letter template versions are a counter only; no recruitment hand-over analytics; no error monitoring or alerting; no
failed-job screen. Details and files: [03-capability-matrix.md](03-capability-matrix.md).

### Employee intake (area C)

Manual, bulk and API hires share `HireEmployeeAction`; the recruitment channel used `CreatePreEmployeeAction` with its own
matching. Before this programme an offer release could create the upcoming joiner, RMS-side verification was never
trusted (good), but HumIQ had no formal hand-over, no acknowledgements beyond employee webhooks, no reconciliation
endpoint and no configurable joining gate beyond the document switch. All built in M1–M2
([../architecture/employee-intake.md](../architecture/employee-intake.md)).

### Stale documentation

`implementation-status.md` (workflow document node, rehire screen, gratuity, checklists, DOCX), `phase-14-analytics.md`
(loans and expenses datasets exist), `phase-13` and `letters.md` (mPDF is installed), `career-talent-succession.md`
(9-box exists), `leave-architecture.md` (deferred list). To be corrected in a documentation pass.

## Baseline tests

At `01dcdd7e` the suite did not load (C1). With only that test-helper rename, a full baseline run was started (24
shards) and stopped after two shards' first tests (183 passed, 0 failed) because the machine was swapping; the full suite
is run once on the changed tree instead, and each failure is checked against `01dcdd7e`. Results:
[12-test-and-acceptance-report.md](12-test-and-acceptance-report.md).
