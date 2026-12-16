# HumIQ — architecture

Status: 2026-12-16 (acceptance closure), branch `feature/dec_14_feature`. For the owner, the engineering lead and operators. Detail lives in
`docs/architecture/` (one file per phase or subsystem); this page is the map.

## 1. Product shape

HumIQ is a multi-tenant HCM SaaS. One Laravel application serves many organisations (tenants). Each tenant has
companies, legal entities, locations and employees. Platform staff run the service from a separate platform panel. The
recruitment system (RecruitmentEdge, "RMS") is a separate product with its own database, connected optionally over a
signed HTTPS contract.

| Layer | Technology |
|---|---|
| Runtime | PHP 8.5 (composer floor 8.3), Laravel 13 |
| UI | Filament 5 + Livewire: tenant admin panel, employee "My space", platform panel, website studio; public website |
| Database | MySQL 8 / MariaDB 10.11+ in production (MariaDB on the current server; the release, backup and restore were rehearsed on MariaDB 10.11.20 and the concurrency suite passes there); SQLite in memory for the feature suite |
| Queue and scheduler | Laravel queue workers (database or Redis) + `schedule:run` every minute (inventory: `docs/operations/queue-and-scheduler.md`) |
| Files | Private documents disk (no public links; signed short-lived downloads, fingerprint checked); public disk for branding only |
| Tests | Pest: about 600 test files, 4,000+ tests (`tests/Unit`, `tests/Feature`, `tests/MySql` for MySQL-only behaviour) |

## 2. Code layout

- `app/Domain/{Module}/{Models,Services,Actions,Policies,Enums,Events,Listeners}`: 57 modules. Business rules live in
  Actions and Services; Filament pages, API controllers and commands call them, never the reverse. A module changes
  another module's data only through that module's Actions or events.
- `app/Support/`: cross-cutting primitives (tenancy, audit, effective dating, `SafeHttp` outbound guard, file safety,
  observability, operations).
- `config/humiq.php`: permission keys, setting defaults, catalogues, API scopes and deprecations, audit, backup;
  `config/humiq_setup.php`: the Setup screens. Permissions are synced into roles with `php artisan humiq:sync-permissions`.

| Group | Modules |
|---|---|
| Organisation and people | Organisation, People, Employment, Lifecycle, Onboarding, Offboarding, Exit, Alumni, Documents, Letters, Bgv |
| Time and pay | Attendance, Leave, Payroll, Compensation, Tax, Compliance, ComplianceReports, Claims, Expense, Loans, Payments |
| Talent | Performance, Feedback, Learning, Development, Skills, Career, Talent, Succession, Recognition, Engagement |
| Service and experience | ServiceDesk, Grievance, Knowledge, Communication, Notifications, Experience, Assets, Projects, Workforce |
| Platform | Identity, Configuration, Workflow, Audit, Integration, Enterprise, Analytics, Ai, Platform, Signup, Subscriptions, Billing, Entitlements, Partners, Website, ProductFeedback |

## 3. Cross-cutting foundations

| Foundation | How | Detail |
|---|---|---|
| Tenancy | `BelongsToTenant` global scope, fail-closed when no tenant is bound; the signed-in user or API key decides the tenant; `tenant_id` never a form field; scheduled commands iterate tenants through `TenantRunner` | `architecture/saas-2-foundation-hardening.md`, `security-invariants.md` |
| Data scope | `AccessScope` limits rows to the user's scope (company, location, reportees …); system work opts out explicitly with `AccessScope::withoutScoping` | `phase-4-configuration-platform.md` |
| Permissions | Keys in config; roles hold patterns; every check resolves in `User::permissionKeys()` (`Gate::before` maps abilities to keys); policies on every resource; pre-joiners capped to `humiq.preboarding.permissions` | `11-security-and-permissions.md` |
| Audit | `Auditable` models record field changes with a reason; `AuditRecorder` appends to a per-tenant hash chain, now HMAC-keyed (`hmac1:<key id>`), verified daily (`humiq:audit:verify`) and anchored outside the database daily (`humiq:audit:anchor`) | decision log D22 |
| Settings | `SettingsRepository` (tenant settings over config defaults, Setup screens), effective-dated policies (`PolicyResolver`), configuration applicability per company (`EntityApplicability`) | `configuration-applicability.md` |
| Workflow | `WorkflowEngine` (published versions, approvals, escalations, outcomes), started by domain events through `WorkflowTrigger`; company-limited workflows start only for their companies | `phase-5-workflow-platform.md` |
| Lifecycle | `LifecycleEngine::transition` is the only way to change an employee's state; guards (joining readiness, documents) run inside it | `employee-intake.md` |
| Notifications | `NotificationEngine` (tenant rules, templates, channels); channels without a provider are recorded "not sent", never "sent" | decision log D15 |
| Integration Hub | Signed, idempotent inbound events with retries, dead letter and needs-review parking; outbound webhooks (outbox, signed, ordered per subject, retried, replayable); API keys with scopes capped by the issuer | `phase-14-platform-integration.md`, `rms-integration.md` |
| Observability | Health and readiness checks, scheduler heartbeat, error tracking with alerts, failed-job screen (platform panel) | `saas-8-platform-operations.md`, `docs/operations/` |

## 4. Employee intake (three channels, one foundation)

```
 Manual (Hire wizard)   Bulk (Data import)   API (POST /employees)            RMS (candidate.handed_over)
          └──────────── HireEmployeeAction ────────┘                          RecruitmentHandOvers
                                 │                                                     │
                                 │                                        CreatePreEmployeeAction
                                 ▼                                                     ▼
     Person + Employee (code series) · AssignPositionAction (requirements) · ChangeManagerAction · probation policy
                                 │
        joining date to come ─► pre_employee → preboarding (upcoming joiner: not employed, not in payroll;
                                 │             limited pre-boarding sign-in; joining approval may start at once)
        joining date today/past ─► joined → probation (direct hire)
                                 │
              ConfirmJoiningAction ─► JoiningReadiness (documents · verified · details · tasks · approval)
                                 │    enforced again inside LifecycleEngine
                                 ▼
                         joined → probation ─► employee.joined webhook ─► RMS closes its hand-over
```

An offer never creates an active employee. Detail: `docs/architecture/employee-intake.md`,
`docs/hcm-programme/07-manual-and-bulk-intake.md`.

## 5. RMS integration boundary

Two products, two databases, one contract (`docs/api/rms-handover-contract.md`, version 1.1). RMS posts signed events
to `POST /api/v1/integrations/{code}/events`. HumIQ answers with signed webhooks to RMS's receiver
(`employee.created`, `handover.on_hold`, `handover.rejected`, `document.correction_requested`, `employee.joined` …) and
offers a reconciliation endpoint. No database credential is shared, and neither product reads the other's database.
Status: [HUMIQ_INTEGRATION_STATUS.md](HUMIQ_INTEGRATION_STATUS.md).

## 6. Runtime topology (production)

| Process | Count | Notes |
|---|---|---|
| Web (PHP-FPM behind Nginx/Apache) | 1+ | Stateless; sessions in the database or Redis |
| Queue workers | 1+ | `php artisan queue:work`; imports, documents, webhooks, notifications, reports |
| Scheduler | exactly 1 trigger per minute | Every entry `withoutOverlapping()->onOneServer()` (test-enforced) |
| Database | 1 primary | MySQL 8.0+ / MariaDB 10.11+ (LTS); dumps via `humiq:backup` |
| Object storage | optional | S3-compatible for multi-node (documents disk) |

Deployment, configuration and recovery: [HUMIQ_DEPLOYMENT_RUNBOOK.md](HUMIQ_DEPLOYMENT_RUNBOOK.md).

## 7. Building blocks added in the go-live programme

| Block | Where | Detail |
|---|---|---|
| Joining gate for every channel | `JoiningReadiness`, `ConfirmJoiningAction`, `StartJoiningApproval` listener | `employee-intake.md`, D1–D11, D24 |
| Manager change requests | `EmploymentChanges`, `EmploymentChangeAccess`, `EmploymentChangeWorkflowBridge`; promotions only through `PromoteEmployeeAction` | `phase-3-employee-core.md` |
| Hourly leave | `Leaves::hourlyDay`, `AttendanceLeaveDayResolver::hourlyLeaveOn`, `LeaveOutput::unpaidDays` | `leave-architecture.md` §15, D36–D40 |
| Salary payment reconciliation | `PayrollPayments`, `PayrollPaymentLine`, run page Payments tab | `payroll-architecture.md` §19, D41–D47 |
| Exit money and assets | Notice decisions, asset liabilities, F&F statement, alumni feedback | `phase-13-exit-alumni.md` |
| Document governance | Restricted document types, retention per type, legal holds | `phase-6-lifecycle-onboarding.md` |
| Keyed audit chain and anchors | `AuditChainKey`, `AuditAnchors`, `AuditIntegrityVerifier` | D22, D28 |
| Operations | `ErrorTracker`, failed-job screen, heartbeats, `DatabaseBackups` (`humiq:backup`), `ApiDeprecation` middleware | `14-deployment-and-operations.md`, D25, D26 |
| Asset reach | `AssetReach` through the `Asset` model's `AccessScope`: one rule for register, details, search, edits, fulfilment and reports | D52 (revised) |
| Organisation on audit events | `AuditOrganisation`; `org_*` columns sealed into the keyed hash for new events only; change history filters by "Department at the time" | D48 (revised), D53 |
| Release checks | `humiq:release:check --stage=before/after` (`ReleaseChecks`); `audit_anchors` disk for anchors off the app's storage | D55, runbook §1 |
| Letters e-signature | `LetterSigning`, `LetterSigningRequest` / `LetterSigner`, drivers `humiq` (built in) and `rest` (`RestSignatureDriver`), `SignLetter` page, `SignedLetterPdf`, `POST /webhooks/esign/{driver}`, `humiq:letters:esign-expire` | D54, `docs/architecture/letters.md` |
| Deadlock retries for MariaDB | `DB::transaction(…, 3)` on signup link confirmation and lease recovery, compensation steps, payroll finalisation, the tenant-deletion claim and deletion cancel / reject | D57, D59, D63 |
| Audit evidence on rollback | The `down()` of `key_the_audit_chain` and `add_organisation_to_audit_events` refuse while events depend on their columns | D60, runbook §5 |
| Undeliverable recipients | `SuppressUndeliverableMail` (production) takes reserved addresses off messages; `EmailChannel` records a delivery with only such recipients as `not_sent` (`RecipientNotMailed`); `ReleaseChecks::mail` refuses them | D61, D62 |
