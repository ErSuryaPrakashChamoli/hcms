# HumIQ — technical decisions

Status: 2026-12-16 (acceptance closure). For the owner and the engineering lead. Three registers hold the decisions; this page says where each
kind of decision lives and lists the ones that shape go-live.

| Register | What it holds |
|---|---|
| `docs/architecture/decision-register.md` (ADR-0001 … ADR-0019+) | The architecture: person/employee model, authorisation layers, effective dating, lifecycle, audit, configuration, workflow, integration events, queue tenancy, API contract, entitlements |
| `docs/hcm-programme/decision-log.md` (D1 …) | Decisions taken during the HCM programme (2026-12) by best practice without the owner, each with its reason and how to reverse it |
| `docs/architecture/*.md` per phase | Local design decisions next to the design they shape |

The owner may overturn any decision taken without them. Each entry in the decision log says how to reverse it.

## 1. Decisions that shape go-live

| Topic | Decision | Where |
|---|---|---|
| Tenancy | Fail-closed tenant scope on every tenant-owned model; one database, tenant column; platform services that cross tenants are listed and test-enforced | ADR-0013, `ArchitectureTest` |
| Person and employee | One person, one employee per tenant; employment is effective-dated rows; rehire reactivates the same employee | ADR-0002 |
| Authorisation | Tenant → role → permission → organisation scope → relationship scope → field security, enforced in the back end (policies, `permissionKeys()`, query scopes), never by hiding buttons alone | ADR-0004/0005 |
| Pre-hire case | The upcoming joiner (pre-joining lifecycle states) is the pre-hire case; an offer never creates an employee | D1, D5, D6 |
| Joining gate | One gate for every channel (`JoiningReadiness`), each requirement off by default, enforced inside the lifecycle engine | D2, D6 |
| Joining approval | Workflow-based; HR requests it, or it starts by itself when the joiner is added (setting) | D7, D24 |
| Pre-boarding sign-in | Joiners may sign in before day one with a permission cap and a page allowlist | D21 |
| RMS | Separate products and databases; signed, idempotent, acknowledged contract; RMS verification never trusted; formal hand-over by default for new connections | D3–D5, D8–D12, contract 1.1 |
| API keys | A key's scopes are capped by its issuer's permissions | D14 |
| False success | Channels without a provider are "not sent", never "sent" | D15 |
| Exports | Report exports and scheduled reports need the export right, checked in the service | D16, D19 |
| Leavers | Sign-in ends after the last working day | D17 |
| Audit | Hash chain keyed with HMAC; daily external anchors; legacy rows still verify | D22 |
| Attendance | Half-day holidays count as half days | D20 |
| Operations | One backup command (`humiq:backup`); nightly run opt-in | D25 |
| API lifecycle | Additive-only v1; 12-month deprecation with standard headers; legacy pre-employee intake deprecated | D26 |
| Payroll scope | Monthly pay periods only | D27 |
| Audit resets | A sanctioned delete of a whole chain (demo reset) writes a reset line to the anchor store; APP_KEY rotation never orphans signed events | D28, `AuditChainKey::previousKeys` |
| Roles | Asset Admin holds `onboarding.act` so IT access items can be completed | D29 |
| Audit filters | Filters by department or company on the change history mean the people there **now** ("Department now") | D48 |
| Notifications | A notification about a restricted document goes only to people who may open it | D49 |
| Department head | Departments carry an optional head; workflows can route to the subject's department head (parent's head when none); built-in Finance and Department Head roles | D50 |
| Report scope | Datasets whose records have no access scope of their own apply the reader's organisation scope in the dataset (assets: company / location, fail closed otherwise) | D51 |
| Hourly leave | Held in hours inside the shift, quarter hours, excused like short leave in attendance; never a loss-of-pay day by itself; not encashable | D36–D40 |
| Salary payments | One payment line per employee per closed run; bank responses previewed, never overwrite payroll figures; re-issue through the one bank-file path; separation of duties optional | D41–D47 |
| Entitlements | Commercial plans observed, not enforced (shadow mode) until the owner switches enforcement on | ADR-0018, SaaS.3 |
| Statutory rules | India rule packs are in force but unverified until a second administrator verifies them; nothing is presented as verified law | `statutory-production-readiness.md` |

The module decisions of this programme are recorded next to their design:

| Capability | Decisions recorded in |
|---|---|
| Manager-initiated promotion, transfer and manager change; promotion through `PromoteEmployeeAction` with approval; letters drafted (off) | `architecture/phase-3-employee-core.md` (row B) |
| Notice buy-out and waiver, asset loss and damage charges, F&F statement letter, alumni feedback | `architecture/phase-13-exit-alumni.md` |
| Restricted document types (level = type, not category), retention per type, legal holds; onboarding IT access items; fixed-term contract extensions and expiry alerts | `architecture/phase-6-lifecycle-onboarding.md` |
| Grievance escalation ladder, confidential-case notification limits, case history, SLA analytics | `architecture/phase-12-employee-experience.md` |
| Internal openings and applications (confidentiality, manager informed), skill matrix | `architecture/career-talent-succession.md` §9 |
| Manager's monthly team attendance register | `architecture/attendance-architecture.md` §14 |
| Error tracking, alerts, failed-job screen, heartbeats | `hcm-programme/14-deployment-and-operations.md` |
| Hourly leave (D36–D40) | `architecture/leave-architecture.md`, decision log |
| Per-employee payment reconciliation (D41–D47) | `architecture/payroll-architecture.md` §19, decision log |
| Acceptance closure: asset reach (D52 revised), audit organisation at the time (D48 revised, D53), letters e-signature (D54), release checks (D55), no statutory figures in code (D56), MariaDB deadlock retries and MariaDB accepted (D57–D59), audit migrations refuse a rollback that would destroy the chain's evidence (D60), no false pass for the release check's test e-mail (D61), e-mail to demo accounts recorded as not sent (D62), tenant-deletion claim and cancel retry on a MariaDB deadlock (D63) | decision log, "Acceptance closure (2026-12-15)" |

## 2. Defaults chosen to keep behaviour unchanged

Every new capability that changes what an organisation sees is **off** or set to today's behaviour by default, unless it
fixes a defect or a security gap:

- Off or unchanged by default: joining requirements, automatic joining approval, document retention runs, scheduled
  backups, keyed chain for tenants provisioned with it off, letter auto-drafting.
- On by default (defects or security): half-day holidays as half days (D20), pre-boarding sign-in limited (D21), keyed
  audit chain (D22), leaver sign-in ends (D17), export checks (D16), promotions and manager changes approved by someone
  else when no workflow decides them (`employee.changes.without_workflow` = approval: the audit found promotions applied
  at once without approval), salary payment lines made when a run closes (D41), asset register limited to the
  reader's scope (D52 revised: readers with company, location or department limits now see fewer assets), audit events
  carry their organisation (D48 revised), letters can be sent for e-signature (D54: available, used only when someone
  sends a letter for signature).
