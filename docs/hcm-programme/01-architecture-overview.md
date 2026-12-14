# 1. Architecture overview

## Product shape

HumIQ is a multi-tenant HCM SaaS: one Laravel application serves many organisations (tenants); each tenant has
companies, legal entities, locations and employees. Platform staff run the service from a separate platform panel.

| Layer | Technology |
|---|---|
| Runtime | PHP 8.5 (composer floor 8.3), Laravel 13.45 |
| Admin and self-service UI | Filament 5.12 + Livewire (panels: tenant admin, employee "My space", platform, website studio) |
| Database | MySQL / MariaDB in production (MariaDB on the current server); SQLite in memory for tests |
| Queue and scheduler | Laravel queue workers + `schedule:run` every minute (integrations, webhooks, accruals, reminders, retention) |
| Files | Private documents disk (no public links; signed 10-minute downloads); public disk for branding only |
| Tests | Pest 5.2: about 4,000 tests (`tests/Unit`, `tests/Feature`) |

## Code layout

- `app/Domain/{Module}/{Models,Services,Actions,Policies,Enums,…}` — 57 modules (Employment, Lifecycle, Onboarding,
  Documents, Attendance, Leave, Payroll, Compensation, Compliance, Integration, Enterprise, Workflow, …). Business rules
  live in Actions and Services; Filament pages and API controllers call them, never the reverse.
- `app/Support/` — cross-cutting primitives: tenancy (`TenantContext`, `BelongsToTenant`), audit (`Auditable`,
  `AuditRecorder`, hash chain), effective dating (`HasEffectiveDates`), safe outbound HTTP (`SafeHttp`), file safety,
  run memoisation.
- `config/humiq.php` — permission keys, setting defaults, catalogues; `config/humiq_setup.php` — the Setup screens.

## Cross-cutting foundations

| Foundation | How |
|---|---|
| Tenancy | Every tenant-owned model uses `BelongsToTenant` (global scope, fail-closed when no tenant is set); the API key or the signed-in user decides the tenant; `tenant_id` is never a form field |
| Data scope | `AccessScope` limits what a user sees to their scope (company, location, reportees …); system processes use `AccessScope::withoutScoping` explicitly |
| Permissions | Keys declared in `config/humiq.php`, synced with `humiq:sync-permissions`; roles hold patterns; policies check keys |
| Audit | `Auditable` models record field changes with a reason; an append-only hash chain links events |
| Settings | `SettingsRepository` (tenant settings over config defaults), many effective-dated policies (`PolicyResolver`) |
| Workflow | `WorkflowEngine` (published versions, tasks, approvals, outcomes) reused by modules through bridges |
| Integration Hub | Signed, idempotent inbound events (`InboundEvents`) with retries, dead letter, needs-review parking; outbound webhooks (`Webhooks` outbox, signed, ordered per subject, retried, replayable) |
| Lifecycle | `LifecycleEngine::transition` is the only way to move an employee's state; guards (joining readiness, documents) run inside it |

## Integration with RecruitmentEdge (RMS)

Two products, two databases, one HTTPS contract ([../api/rms-handover-contract.md](../api/rms-handover-contract.md)):
RMS posts signed events to `POST /api/v1/integrations/{code}/events`; HumIQ answers with signed webhooks to RMS's
receiver and a status endpoint for reconciliation. Details: [../architecture/rms-integration.md](../architecture/rms-integration.md).
