# HumIQ — technical decisions

Status: 2026-12-14. For the owner and the engineering lead. Three registers hold the decisions; this page says where each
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
| Entitlements | Commercial plans observed, not enforced (shadow mode) until the owner switches enforcement on | ADR-0018, SaaS.3 |
| Statutory rules | India rule packs ship as drafts pending a second administrator's verification; nothing is presented as verified law | `statutory-production-readiness.md` |

Decisions added by the module builders (manager-initiated changes, internal postings, contracts, grievances, documents,
exit and assets, operations, hourly leave, payment reconciliation) are in the decision log after D27.

## 2. Defaults chosen to keep behaviour unchanged

Every new capability that changes what an organisation sees is **off** or set to today's behaviour by default, unless it
fixes a defect or a security gap:

- Off or unchanged by default: joining requirements, automatic joining approval, document retention runs, scheduled
  backups, keyed chain for tenants provisioned with it off, letter auto-drafting.
- On by default (defects or security): half-day holidays as half days (D20), pre-boarding sign-in limited (D21), keyed
  audit chain (D22), leaver sign-in ends (D17), export checks (D16).
