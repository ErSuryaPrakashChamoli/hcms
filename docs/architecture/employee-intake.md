# Employee intake — three channels, one foundation

Status: 2026-12-14, branch `feature/dec_14_feature`, not committed. Contract for the recruitment system:
[../api/rms-handover-contract.md](../api/rms-handover-contract.md). Programme documents: [../hcm-programme/](../hcm-programme/README.md).

## 1. The channels

| Channel | Entry point | Who | Creates |
|---|---|---|---|
| A. Manual | Employees → Hire (wizard) → `HireWithDetailsAction` → `HireEmployeeAction` | HR (`employee.create`) | An employee (joining date today or past) or an upcoming joiner (future date) |
| B. Bulk | Data import → Employees: `EmployeeImports` register → inspect → map → validate → preview → approve → run, each row through `HireEmployeeAction` | HR with `employee.import_export`; approval by the uploader, another person or a workflow (`ImportGovernance`, `imports.approval_mode`) | Same as A, per row (`source = import`) |
| B'. API | `POST /api/v1/employees` (`employees.write`) → `HireEmployeeAction`; the older `POST /api/v1/pre-employees` (`rms.write`, `PreEmployeeController`) → `CreatePreEmployeeAction` | An integration's API key | Same as A (`source = api`); the pre-employee endpoint (built for recruitment systems before the Integration Hub): always an upcoming joiner, `source = rms` |
| C. Recruitment system | `candidate.handed_over` (or the connection's earlier trigger) → `RecruitmentHandOvers` → `CreatePreEmployeeAction` | A connected RMS (signed, bound key) | Always an upcoming joiner (`source = rms`), never an employee |

## 2. The common foundation

Every channel ends in the same records and the same rules:

| Concern | Where | Notes |
|---|---|---|
| Person + employee record, employee code | `HireEmployeeAction` / `CreatePreEmployeeAction`, `EmployeeCodeGenerator` | The company's code series; a channel may pass a code (form, upload) but RMS never does |
| Position (company, location, department, designation, grade, level, employment type) | `AssignPositionAction` | Employment data requirements (Master relationships R2) checked here for every channel |
| Reporting line | `ChangeManagerAction` | From the joining date |
| Probation | Confirmation policy (`PolicyResolver`, `probation_months`), else `employee.probation.default_months` | Now the same for RMS joiners (2026-12-14; before, RMS joiners always got the default) |
| Lifecycle | `LifecycleEngine::transition` only | `pre_employee` → `preboarding` (future joining) → `joined` → `probation` |
| Duplicates and returning people | Form/upload/API: `PersonMatcher` (definite match refused unless overridden in scope); RMS: `ReturningEmployees` + candidate reference → parked for HR | RMS never auto-merges (e-mail / phone are not proof of identity) |
| Joining | `ConfirmJoiningAction` + `JoiningReadiness` (§3) | One path for "Mark as joined" and the API's lifecycle endpoint |
| Outbound | `EmploymentEvent` → webhooks `employee.created`, `employee.joined`, … | Integration-bound receivers hear only their own joiners |
| Source | `employees.source` (`manual`, `import`, `api`, `rms`), `Employee::SOURCES` labels | Shown on Upcoming joiners ("Came from") |

## 3. The pre-hire case and the joining gate

**Decision (ADR, 2026-12-14):** the pending pre-hire case *is* the upcoming joiner: an employee row in `pre_employee`,
`preboarding` or `onboarding`. It is not employed, not in payroll, has no sign-in before day one (owner decision WRK-7 still open), and
carries everything onboarding needs (position, manager, documents, preboarding plan). A separate "pre-hire" aggregate was
rejected: it would duplicate the person, position, document and onboarding data that the upcoming joiner already holds,
and every module already treats the pre-joining states as "not yet employed".

**Activation** is the move from a pre-joining state to `joined`. It is gated for every channel by `JoiningReadiness`:

| Requirement (key) | Setting | Default |
|---|---|---|
| `documents` — mandatory onboarding documents uploaded | `documents.block_joining_without_mandatory` | off |
| `verified` — those documents verified by HR in HumIQ (pending or rejected do not count; the uploader cannot verify) | `employee.joining.require_verified_documents` | off |
| `details` — chosen profile sections filled in | `employee.joining.required_profile_sections` | none |
| `tasks` — mandatory preboarding tasks done (optional and day-one items never hold the joining) | `employee.joining.require_preboarding_tasks` | off |
| `checked` — HR checked every section a recruitment system handed over, and every document is verified or rejected (only joiners with a hand-over, not returning employees; see [rms-integration.md](rms-integration.md) §13) | `employee.joining.require_checked_details` | **on** |
| `approval` — the chosen workflow approved the joining (request from Employee 360; rejection asks for a new request) | `employee.joining.approval_workflow` | none |

- With every setting off, joining behaves exactly as before. The `checked` one is on by default and concerns joiners from a
  recruitment system only.
- `LifecycleEngine` enforces it on any pre-joining → joined move (`JoiningReadiness::guards`), so no screen or API can
  bypass it. `ConfirmJoiningAction` checks first, before writing anything, and throws `JoiningNotReady` (a
  `InvalidLifecycleTransitionException`) with one plain sentence per unmet requirement.
- **Direct hires are exempt**: someone hired with a joining date today or in the past is created and joined in one
  action (`HireEmployeeAction` passes `hire = direct` in the transition metadata, kept in the lifecycle history). Before
  2026-12-14 the document switch refused every such hire; that latent defect is fixed.
- `ConfirmJoiningAction` records the real joining date (not in the future) and moves the probation end (same length)
  and the hire's own position and reporting rows with it, as a change of the expected joining date already did.

Screens: Employee 360 → Mark as joined (shows each requirement ✓/✗ and refuses with the reasons; Request joining approval
when a workflow is set); Upcoming joiners → "Ready to join" ("Ready" or "N to do" with the details) and "Came from".

## 4. Channel C specifics (recruitment system)

- Trigger per connection (`settings.create_on`): `handed_over` (default for new connections), `offer_accepted`,
  `offer_released` (connections made before 2026-12-14 keep theirs; switching to `handed_over` adds the event to an
  older connection's accepted types).
- `candidate.handed_over` records `handover_reference`, `handed_over_at`, `preboarding_completed_at` on the hand-over
  and creates the upcoming joiner whatever the trigger.
- Documents arrive *pending* with their origin (`employee_documents.source = rms`, `source_reference` = RMS's id,
  `sha256`); RMS's own `verified` flag is shown to HR only. HR's rejection publishes `document.correction_requested`
  (`DocumentReviewed` → `RequestRecruitmentDocumentCorrection`).
- Acknowledgements: `InboundEvents` reports needs-review, failed and dead-letter outcomes to handlers that implement
  `ReportsOutcome`; `RecruitmentAcknowledgements` turns them into `handover.on_hold` / `handover.rejected` for the
  connection's own receiver (references only; never exception text).
- Reconciliation: `GET /api/v1/integrations/{code}/handovers/{application}` (bound key only).

Full design: [rms-integration.md](rms-integration.md) §11.

## 5. Files

| File | Role |
|---|---|
| `app/Domain/Employment/Services/JoiningReadiness.php` | Requirements, approval request, the guard |
| `app/Domain/Employment/Actions/ConfirmJoiningAction.php` | Mark as joined (one path) |
| `app/Domain/Employment/Exceptions/JoiningNotReady.php` | Refusal with the unmet keys |
| `app/Domain/Lifecycle/Services/LifecycleEngine.php` | Calls the guard on pre-joining → joined |
| `app/Domain/Employment/Actions/HireEmployeeAction.php` | `hire = direct` exemption |
| `app/Domain/Employment/Actions/CreatePreEmployeeAction.php` | Confirmation-policy probation |
| `app/Domain/Documents/Services/DocumentRules.php` | `requiredFor()` (used by the gate) |
| `app/Filament/Resources/Employees/Pages/ViewEmployee.php` | Mark as joined, Request joining approval |
| `app/Filament/Pages/UpcomingJoiners.php` | Ready to join, Came from |
| `app/Http/Controllers/Api/V1/EmployeeController.php` | `lifecycle` → `ConfirmJoiningAction` for joiners (422 with the reasons) |
| `config/humiq.php`, `config/humiq_setup.php`, `SetupCatalogue` | Settings, Setup fields, options |
| `tests/Feature/Intake/*` | Joining gate and formal hand-over tests |

## Correcting the joining date after joining (2026-12-30)

`JoiningDateCorrections` (Employee 360 → Action → Correct joining date) is for someone who has joined and not left; an
upcoming joiner's date moves through "Change joining date" or "Mark as joined". It needs `employee.lifecycle`, access to
the record and a reason, and nobody corrects their own date.

- Moved in one transaction: `joining_date`, the probation end (while on probation, same length), and the position, reporting
  lines and work schedule that start on the old date. Rows that start on another day are left alone.
- Leave: `LeaveAccrual::joiningMoved()` posts what is missing and one correcting entry per leave type for the current leave
  year. Credits that are not what the policy gave are left for HR. Earlier leave years are not changed.
- Salary: only Compensation writes it. For an earlier date, when the first salary starts on the old date, the same salary
  from the new date can be sent for approval. Whether its closed months are paid as arrears is asked when it takes effect.
- Never changed: closed payroll, attendance on file, onboarding plans and the lifecycle log (append-only: "Joined" keeps the
  day it was recorded with). The review step lists what is left for HR (`JoiningDateMonths` for the payroll months).
- Refused: a future date, after confirmation or leaving, after the first position ended, or while an earlier position here
  was still held.
- Webhook: `employee.joining_date_changed`, with `joining_date` as well as `expected_joining_date`.
