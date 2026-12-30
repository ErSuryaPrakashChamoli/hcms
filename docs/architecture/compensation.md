# Compensation & Rewards (Phase 11)

For: engineers extending HumIQ compensation, and anyone changing how Payroll, Letters or Exit read pay.

Code lives in `app/Domain/Compensation`. This file starts with the ownership decision and the caller
map that preceded the refactor, then describes the design. Phase report: `docs/HumIQ-Phase-11-Report.md`.

## 1. Architecture decision: Compensation owns employee compensation (ADR, Phase 11.1)

> employee_salary_assignments remains the single canonical physical assignment history, but
> Compensation is its domain owner and sole write authority. Payroll and other modules consume
> compensation through controlled read contracts.

**Decision (owner's choice, Option B):**

- `employee_salary_assignments` remains the canonical physical assignment history. There is no second
  salary-assignment table.
- Compensation is the domain owner and sole write authority of that table.
- Payroll and every other module consume compensation through controlled read contracts.

**Why:** discovery found that Payroll owned salary assignment in a way the Phase 11 design could not
sit on top of:

- `Salaries::assign` wrote the table directly, with no approval boundary;
- it deleted future-dated rows whenever an earlier change was made;
- the payroll calculator, Letters, Exit and two AI services read the table or the Payroll service
  directly.

The phase stopped at its §49 condition; the owner chose Option B over extending the Payroll-owned path
(A) or keeping Payroll's direct path (C).

**Boundary:**

| Compensation owns | Payroll owns |
|---|---|
| compensation structures, grades / ranges, compensation components (a structure's composition and compensation attributes), employee compensation assignments, effective dating, proposals, approvals, changes, history, cycles, planning | payroll-period calculation, attendance / leave inputs, statutory calculations, deductions, employer costs, payslips, runs, approval / finalisation, statutory returns, and the **payroll component catalogue** (calculation method, taxability, PF / ESI applicability, statutory flags), which Payroll and Statutory need to decide treatment |

**What changed in the move:**

- **Models moved, tables unchanged:** `EmployeeSalaryAssignment`, `SalaryStructure` and
  `SalaryStructureComponent` moved from `App\Domain\Payroll\Models` to
  `App\Domain\Compensation\Models` with the same class and table names.
- **History stays visible:**
  - Audit rows written before the move keep their stored class name (the hash chain forbids
    rewriting them). The models list it in `auditEntityAliases()`, so "What changed?" still shows them.
  - Polymorphic references (timeline sources, configuration changes) resolve through morph aliases
    for both the old class names and the new neutral names (`compensation.salary_assignment`,
    `compensation.salary_structure`, `compensation.salary_structure_component`).
- **`Payroll\Services\Salaries` is gone.** Its writer became `Compensation\Services\AssignmentWriter`,
  an internal executor that only takes an approved `CompensationChange`. Its reader became the
  `CompensationOutput` contract.

## 2. Caller map (before the refactor) and treatment

Baseline `49eff96`. Every read and write of employee salary, classified as the owner asked.

| # | Caller | Read / write | Classification | Phase 11 treatment |
|---|---|---|---|---|
| 1 | `Payroll\Services\Salaries::assign` | **Write**: insert, close the previous row, **delete later rows** | Compensation owner/write (misplaced in Payroll) | Removed. `AssignmentWriter` (internal) writes only from an approved change; it refuses instead of deleting |
| 2 | `Payroll\Services\Salaries::current` | Read | Compensation read | `CompensationOutput::on()` |
| 3 | `Payroll\Models\EmployeeSalaryAssignment` | Model | Compensation owner | Moved to `Compensation\Models`; model guard refuses any create / update / delete outside the writer |
| 4 | `Payroll\Models\SalaryStructure`, `SalaryStructureComponent` | Model | Compensation owner | Moved to `Compensation\Models` (same tables) |
| 5 | `PayrollCalculator::segments()` and the structure's items | Read (direct table) | Payroll consumer | `CompensationOutput::forPayroll()` (and `forPayrollMany()` for a batch, the same result per employee: payroll readiness, remediation I.8) |
| 6 | `PayrollComputation::$assignment` | Read | Payroll consumer | `CompensationSegment` value object (`$compensation`) |
| 7 | `PayrollRuns::calculate`: entry FK `employee_salary_assignment_id` | Read | Payroll consumer | The id comes from the contract segment; the column is unchanged |
| 8 | `PayrollRuns::finalize` | None | Payroll consumer | New: refuses entries whose compensation fingerprint changed since calculation |
| 9 | `PayrollEntry::assignment()` relation | Read (unused) | Payroll consumer | Removed (no callers); the FK column stays |
| 10 | `PayrollControlRoom`: "without salary" counts | Read (direct) | Payroll consumer | `CompensationOutput::coveredEmployeeIds()` |
| 11 | `PayrollDefaults::seed`: STANDARD structure | Write (configuration) | Compensation owner | Moved to `CompensationDefaults`; Payroll seeds components only |
| 12 | `PayrollConfigPolicy` for structures and assignments | Authorisation | — | `CompensationConfigPolicy` (`compensation.configure`), `CompensationPolicy` |
| 13 | `SalaryStructureResource` (Payroll navigation) | Write (configuration) | Compensation owner | Compensation navigation; `compensation.configure` |
| 14 | `Letters::context` via `Salaries::current` | Read | Letters consumer | `CompensationOutput::on()` |
| 15 | `FinalSettlements` via `Salaries::current` and the calculator | Read | Exit/F&F consumer | `CompensationOutput::on()`; the calculator reads through the contract |
| 16 | `Ai\PayrollAnomalyDetector` (revisions in a run's period) | Read (direct) | Payroll (AI) consumer | `CompensationOutput::history()` |
| 17 | `Ai\AttritionRisk` (date of the last revision) | Read (direct) | AI consumer | `CompensationOutput::history()` |
| 18 | `Analytics\EmployeesDataset` (`ctc_annual` column) | Read (relation) | Reporting consumer | `CompensationOutput::annualCtcOn()`; the field now needs `compensation.view` |
| 19 | `Employee::salaryAssignments()` | Relation | Employee 360 presentation | Kept (read-only presentation); `compensationChanges()` added |
| 20 | `SalaryRelationManager` (Employee 360) | Read + **direct write** ("Assign / revise salary") | Employee 360 presentation/action | `CompensationRelationManager`: read + "Propose compensation change"; new `CompensationChangesRelationManager` drives the approval chain |
| 21 | `config/humiq.php` classification (financial) and risk tier | Classification | — | Moved class; `CompensationChange` added (financial; internal notes highly sensitive) |
| 22 | `DatabaseSeeder::seedPayroll` | Write via `Salaries::assign` | Test/support | Full flow with four seeded users |
| 23 | Tests: the `salariedEmployee()` helper and 8 direct `Salaries::assign` calls in 7 files | Write | Test/support | `compensate()` helper (tests/Pest.php) runs propose → review → approve → execute |
| 24 | Architecture tests naming `EmployeeSalaryAssignment` (Talent, Workforce, Learning, Performance) | Negative scans | Test | Unchanged (they match the class name) |
| 25 | `EmploymentEvent employee.salary_changed` | Event | Webhook / notification consumers | Still emitted by the executor; no amounts |
| 26 | API | None | — | New read-only `/api/v1/compensation` (Phase 11.4) |
| 27 | Stored data on dev: 10 / 1 / 4 audit rows and 5 timeline rows naming the old classes | Data | — | Aliases above; nothing rewritten |

## 3. Concepts

| Concept | Record | Meaning |
|---|---|---|
| Definition | `salary_structures` + `salary_structure_versions` + `salary_structure_components` | Which payroll components pay is built from, in which order, with which overrides, from when |
| Component | Payroll's `salary_components` (catalogue) + the version line's `pay_nature` / `frequency` | What a component is. Statutory treatment stays in Payroll's catalogue; Compensation adds fixed / variable and frequency |
| Range | `compensation_ranges` | What a grade (optionally narrowed) permits: minimum, midpoint, maximum |
| Assignment | `employee_salary_assignments` | What one employee actually receives, effective-dated (the canonical history) |
| Change | `compensation_changes` | A proposed or decided change to one employee's compensation |
| Payroll consumption | `CompensationOutput` | What Payroll may consume for a period: approved, effective compensation only |

Position ≠ compensation: positions and employees carry no pay columns (architecture test), and two
people in one position can be paid differently. A position's grade, role and organisation only select
the applicable range.

## 4. Structures and components (§6, §7)

```
draft ─submit─► pending_approval ─approve (≠ preparer)─► scheduled ─(its date)─► active ─► superseded
  ▲                    │                                                      archive: draft, pending, superseded
  └──── return ────────┘
```

- **Versions:** a structure is an identity (code, name, status). Its composition is a series of
  effective-dated versions with currency, pay frequency and applicability (one company or every
  company; a list of grades or every grade; optionally lists of any other position dimension —
  designation, level, department, division, business unit, team, location, employment type,
  employee category, work mode, cost centre — kept in `applicability` as {position column: [ids]}).
- **Applicability match:** `SalaryStructureVersion::mismatch()` checks the employee's position on
  the proposal's effective date. Every narrowed dimension must match (values within one are
  alternatives); a position with no value in a narrowed dimension does not match. The refusal names
  the dimension. The admin picks dimensions in the draft form ("Fix this version to particular …").
- **No parallel table:** the existing `salary_structure_components` rows are the version lines
  (`salary_structure_version_id`). The Phase 11 migration gave every existing structure version 1,
  in force since 2000-01-01, holding its rows, so payroll calculates exactly as before.
- **Immutable once approved:** model guards refuse content changes after a draft is submitted, and any
  change to the lines of a non-draft version. A checksum is stored at approval.
- **Corrections:** a new version, copied from the latest approved one, from a later date. Approval:
  - closes the previous version the day before;
  - is refused inside a finalized payroll period (`PayrollClosureReader::latestClosedPeriodEnd`);
  - is refused on or before an approved version's start.
- **Starting the current version earlier (owner, 2026-12-23):** for a version approved with too late a
  start date, while no payroll on those months is finalised. Example: Markedge set up STANDARD in
  December 2026 as v2, v3 and v4, one day apart, so a pay change dated 1 Dec read v2's formulas.
  - Run on the server: `php artisan humiq:structure:restart {tenant} {structure} {from} --by=<email>
    --reason=…`. It shows the plan; `--apply` makes the change.
  - The version in force today keeps its setup and its approval and starts on the date. Its checksum is
    recomputed.
  - The approved versions it then covers are archived. So is an earlier version that no active salary
    on the structure falls in.
  - An earlier version that a salary does fall in ends the day before instead.
  - Nothing is deleted. Each change is audited (ARCHIVE, CORRECTED) with the reason and the person.
  - Refused:
    - when a finalised payroll period ends on or after the date;
    - while a draft or a version awaiting approval exists;
    - when the date is not earlier than the current start;
    - without compensation approve permission.
  - Open payroll runs in the months covered are listed for recalculation.
  - The model guard lets only the start date move, and an earlier version close again, and only inside
    `SalaryStructureVersion::correctingDates()` (`CompensationStructures::restartFrom`).
- **Activation:** the daily processor turns a scheduled version active on its date and supersedes the
  one before it.
- **Parameters and formula check (§30):** a version carries `parameters`, named numbers its formulas
  use (`basic_pct => 50`). They are part of its content: copied to a new version, frozen on submit,
  and included in the checksum when present. Creating, saving or submitting a draft runs Payroll's
  `StructureFormulas::check` and refuses the draft on any formula error. Payroll receives the
  parameters on `CompensationSegment::$parameters`. The contract version and fingerprint are
  unchanged, since a version's parameters never change once approved. See payroll-architecture §2.1.
- **Salary structure builder (2026-11-11):** drafts are now built and changed in the five-step builder
  (plain rules, or plain English, compiled to formula overrides in calculation order); it writes the
  numbers into the formulas and saves drafts without parameters. Approved versions that use parameters
  keep them and pay the same. See [salary-structure-builder.md](salary-structure-builder.md).

## 5. Ranges, range position and compa-ratio (§8, §25)

- **Applicability:** a range belongs to a grade, optionally narrowed to a structure, company, job
  family or designation. `applicability_key` identifies "the same definition".
- **Approval:** drafted, submitted and approved by a second person. Approved definitions with the same
  key never overlap: a later version closes the earlier one; an earlier or equal start is refused.
- **Validation:**
  - minimum ≤ midpoint ≤ maximum, and no negative amount (also MySQL CHECKs);
  - ISO 4217 currency (`humiq.compensation.currencies`);
  - no reversed dates.
- **Range model:** `humiq.compensation.range_model`. `min_mid_max` requires a midpoint; `min_max`
  makes it optional.
- **Lookup:** `CompensationRanges::rangeFor` returns the most specific approved range in force
  (designation > job family > company > structure > grade only).

`CompensationRanges::position()` is descriptive arithmetic only. A monthly range is ×12, and
currencies are never converted.

| Measure | Definition | Undefined when |
|---|---|---|
| Range position | (CTC − minimum) / (maximum − minimum) | minimum = maximum |
| Compa-ratio | CTC / midpoint | no midpoint (or midpoint 0) |
| Band | below (< minimum), within, above (> maximum) | currency differs, no range, invalid range |

## 6. Employee compensation and effective dating (§10–§12, §41, §42)

**Dates:** `effective_from` and `effective_to` are inclusive. A revision from D closes the previous row
on D − 1, so `getCompensation(employee, D − 1)` and `getCompensation(employee, D)` return different
rows and no date returns two.

**Rows:**
- **Active** rows form the timeline (unique `(employee_id, effective_from, active_key)`).
- **Superseded** rows were replaced by a same-date correction.
- **Cancelled** rows were scheduled and then cancelled.
- Neither kind is deleted. A cancelled correction restores the row it superseded.

**What a row may change:** amounts, structure, currency and start date never change once written. Only
the end date (the timeline closing or reopening around another row) and the status move
(`EmployeeSalaryAssignment::MUTABLE`).

**Lifecycle** (`humiq.compensation.lifecycle`):

| May receive | States |
|---|---|
| Compensation effective today or earlier | preboarding, onboarding, joined, probation, confirmed, active, on leave, suspended, notice period |
| Future compensation | the same, plus pre-employee |
| Cycle lines | probation, confirmed, active, on leave |
| A correction on or before the exit date | exited |

- Nothing may start after an exit date.
- Exited and alumni employees receive nothing new.
- A rehire is the same employee record: the new row closes the old open row, and all history stays.

## 7. Write path and separation of duties (§13, §14)

```
Proposal ─► Review ─► Approval ─► Schedule (executor) ─► Effective-date processor
  draft      submitted   approved     canonical row written,     status effective
             under_review             effective-dated (future     (event, notifications)
                                      or today)
reject / return (reviewer or approver) · cancel (proposer before a decision; an approver who did not propose it afterwards)
```

**Four different people:**
- proposer (`compensation.propose`), reviewer (`compensation.review`), approver
  (`compensation.approve`), executor (`compensation.execute`);
- enforced in `CompensationChanges`; the MySQL CHECK on `compensation_changes` keeps only the proposer apart
  (since 2026-12-08, see "Two people for a change of pay");
- nobody acts on their own compensation, whatever their permissions.

**When the canonical row is written:** at **scheduling**, not on the effective date. The row's
`effective_from` decides when it is in force. This is a deliberate reading of the owner's flow
(Proposal → … → Schedule → Effective-date execution → canonical assignment):

- `getCompensation(employee, futureDate)` (§11) must return approved future compensation.
- Payroll for a period must see an approved mid-period change even if the effective-date processor
  has not run yet. Otherwise a run finalized before the processor ran would pay the old salary, and the
  processor would then be refused by the closed period.

**Effective-date processor:** `humiq:compensation:effect`, daily at 00:20, `EffectDueCompensation`
job. It marks scheduled changes **Effective** on their date. Until then a scheduled change can be
cancelled: its row is kept as `cancelled` and the timeline closes around it.

**Every step:**
- locks the change row and re-checks status and organisation scope on the locked row;
- bumps `lock_version`;
- audits (SUBMITTED, REVIEWED, APPROVED, REJECTED, CANCELLED, SCHEDULED, EFFECTED, CORRECTED,
  SALARY_CHANGED);
- emits a `CompensationEvent`.

**Stale approvals:** approval and execution refuse a change whose "compensation in force on the date"
moved since submission (return it for a new decision).

**`AssignmentWriter` rules** (`@internal`; the only writer of the table; a model guard refuses
anything else):

| Situation | Result |
|---|---|
| Date inside a finalized or paid payroll period | Refused (pay the difference as an arrear), as before |
| An active row already starts on the date | Refused, unless the change is a `correction`, which supersedes it. A correction is refused for a row whose change has not taken effect yet (cancel that change instead) |
| A previous row | Closed the day before |
| A later row (already scheduled) | **Kept.** The new row ends the day before it (`Salaries::assign` used to delete it) |
| Database backstop | Unique active start date; MySQL CHECKs on amounts, dates, status / active_key |

**Lock order** (the same order as payroll finalisation, so the two wait for each other instead of
deadlocking):
1. change row;
2. payroll runs of periods ending on or after the date (`PayrollClosureReader::closedOnOrAfter`);
3. employee row;
4. the employee's active rows (locking reads);
5. budget row (approval only).

## 8. Bulk cycles (§15)

`compensation_cycles` (annual increment, promotion, market adjustment). Its lines are ordinary
`compensation_changes` (`source = cycle`, unique per cycle and employee), so every employee-level step
is the same controlled, audited path.

- **Populate** (preparer):
  - snapshots the eligible employees: company / unit / location, cycle lifecycle states, the
    preparer's organisation scope, never the preparer's own record;
  - snapshots their compensation in force on the cycle date;
  - proposes `previous × (1 + % / 100)`. The % is the cycle default or, when a Phase 7 performance
    cycle is named, the % for the employee's **finalized** rating label (`PerformanceOutcomesReader`).
  - stores a snapshot checksum. Re-populating replaces draft lines deterministically.
- **Submit → review → approve → execute:** four different people (service; the MySQL CHECK keeps only the preparer
  apart since 2026-12-08).
- **Execution:**
  - runs every line in one transaction under one audit operation id (BULK_OPERATION); any failing
    line rolls back all of them, and the cycle stays approved;
  - is idempotent: an executed cycle returns its operation id and changes nothing.
- **Notifications:** per-line notifications are suppressed during bulk steps (`quietly`); the cycle
  emits one event. Audit is per line.

A rating only prefills a proposal; people review, approve and execute every line. No "update
salaries" mass action exists.

### Salary uploads

**Compensation › Salary uploads** (`SalaryImports`, import type `salaries` on the shared
`employee_imports` staging tables) loads amounts from a CSV file. The file never writes pay. Running it
prepares a cycle of type `salary_upload` and sends it for review, and that cycle goes through the same four-person chain.

- **Columns:** employee code, salary structure code and annual CTC (required). Optional: effective
  from, currency, variable target, change type, and one column per fixed-amount, non-statutory
  component (monthly). "Download template" writes every column header. Amounts may use thousands
  separators ("6,00,000").
- **Mapping:** the person mapping the columns chooses the company (one upload = one cycle = one
  company) and a default effective date for rows that have none.
- **New or existing:** at upload (changeable when mapping) the uploader chooses *Assign CTC to new
  employees* (no active salary assignment yet), *Revise CTC of existing employees* (has one) or *Both*.
  A row outside the choice is skipped with the reason (`ImportMode`, see `bulk-uploads.md`).
- **Validation:** runs as the uploader and touches no compensation.
  - Each row passes `CompensationChanges::check` (the same rules as `propose`).
  - Each row also passes the timeline rules `AssignmentWriter` would refuse at execution: employee not
    in the company on the date, another open change, compensation already starting on the date
    (identical → skipped; different → needs change type `correction`), and payroll finalized on or
    after the date.
  - This keeps one stale row from blocking the cycle's all-or-none execution.
  - With no change type given, a row is `hire` when the employee has no earlier compensation, and
    `revision` otherwise.
  - Validation is not wrapped in one transaction, so the payroll-closure locks are not held for the
    whole file.
- **Run:** `CompensationCycles::fromUpload` creates the cycle and one line per row (source `import`)
  under one audit operation. The uploader becomes the preparer. A line a rule refuses is reported on
  its row; a cycle that gets no line is cancelled. An upload cycle is never populated, and
  `CompensationCycles::create` refuses the upload type.
- **Access:** `compensation.cycles` + `compensation.propose`. Each person sees and acts on only the
  files they uploaded, because the rows hold pay (`EmployeeImportPolicy`, `SalaryImportResource`
  query).

## 9. Budgets (§16)

`compensation_budgets`: an amount of **annualised CTC increase** (new annual CTC − annual CTC before
the change) for a company (optional unit / location) and period, in one currency. Gross pay, employer
cost and payroll cost are never mixed in.

| Measure | Changes counted |
|---|---|
| Budget | The approved amount |
| Planned | draft, submitted, under review |
| Approved | approved, not executed |
| Committed | scheduled + effective |
| Actual | committed and in force on the as-of date |
| Variance | budget − (approved + committed) |

**Approval charging:**
- Approval charges `charged_amount` on the **locked budget row** and refuses an increase larger than
  what is left. Cancelling an approved change releases it.
- A locking read over other change rows was tried first: it deadlocked two approvers, each holding its
  own change row (MySQL race 3), so the running total replaced it.
- Other currencies, other periods and unapproved budgets are never charged.
- An optional link to a Phase 10 workforce budget is a reference only.

## 10. Payroll contract (§18, §19)

`App\Domain\Compensation\Contracts\CompensationOutput` (version `compensation-output-1`), implemented
by `CompensationLedger`. It reads active rows and approved structure versions only, so draft,
submitted, rejected, cancelled and approved-but-unexecuted compensation never reaches a consumer.

| Method | Consumer |
|---|---|
| `forPayroll(employee, from, to)` | Payroll calculator: one segment per (compensation row × structure version) in the window, with that version's components; a part with no approved version yields a segment with no components (Payroll raises `no_structure`) |
| `fingerprints(ids, from, to)` | Payroll finalisation (one query; ranges clipped to the window) |
| `on(employee, date)` | Letters, Exit / F&F, Employee 360, API (getCompensation) |
| `history(employee)` | AI payroll auditor, attrition signal, My compensation, API |
| `coveredEmployeeIds(date)` | Payroll control room readiness |
| `annualCtcOn(ids, date)` | Analytics dataset |

**Payroll engine `payroll-2.3`** = 2.2 plus reading compensation through the contract:
- amounts, proration and statutory treatment are unchanged;
- each entry records the contract version and a fingerprint of the rows and versions it used;
- `finalize` (after locking the run) refuses an entry whose fingerprint changed: recalculate first.

Payroll owns `PayrollClosureReader` (closed periods, with the run lock) for Compensation; nothing else
crosses the boundary.

## 11. Workforce, performance and career integration (§9, §17, §26, §27)

- **`CompensationPlanning::priceVersion`:** prices a workforce plan version at the applicable ranges
  (minimum / midpoint / maximum annual CTC × signed headcount). Read-only; lines without a grade or
  range are reported as unpriced.
- **`proposeFromPosition`:** the explicit action from planning to people. It creates a **draft** change
  from the position's range, with from / to position and grade references. It moves nobody.
- **Never written:** positions, plans, budgets, performance, career, talent and succession records
  (architecture tests).

## 12. Access and field security (§20–§23)

`CompensationAccess::level()` follows the chain tenant → permission → organisation scope →
relationship → field → record:

| Level | Who | Sees |
|---|---|---|
| full | `compensation.view`, in organisation scope | Everything: current, history, scheduled, superseded / cancelled rows, components, range position, changes and their reasons |
| team | `compensation.team` and a configured manager relationship (`PerformanceRelationships`: line, functional, dotted, secondary, hrbp; never mentor, buddy or project) | Approved compensation of reports. No proposals, reasons or notes |
| self | `compensation.self` and the tenant setting `compensation.self_service` (default on) | Own approved compensation (My compensation page). Never proposals, reasons, internal notes or ranges |

- **Changes:** visible to full readers and to the people with a duty on that change, never to the
  employee concerned.
- **Payroll permissions:** grant no salary access; payroll admins get `compensation.view` and
  `compensation.execute` through the role template.
- **Reports:** the analytics dataset's CTC field needs `compensation.view`.
- **Classification:** assignments, changes, ranges and budgets are financial (amounts and reasons
  masked in audit); `compensation_changes.internal_notes` is highly sensitive (encrypted); cycles are
  confidential.
- **Audited reads:** opening the Compensation tab or My compensation, and API reads.

**Role templates:**

| Role | Compensation permissions |
|---|---|
| tenant-hr-admin | `compensation.*` (duties still split per change) |
| hr-manager | view, propose, review |
| payroll-admin | view, execute |
| employee | self |
| executive | analytics |
| auditor | view |
| manager | none: tenants grant `compensation.team` explicitly |

## 13. API (§31)

`/api/v1/compensation`, read-only:

| Scope | Endpoints |
|---|---|
| `compensation.read` | `structures` (approved versions and components), `grades`, `ranges` (`?on=`), `cycles` |
| `compensation.read` + `compensation.sensitive` | `employees/{code}` (`?on=`) and `employees/{code}/history`. Every read is audited (VIEW, source api) |

- Codes, not ids; another tenant's code returns 404.
- **No write endpoints:** they could not yet meet the same four-person approval chain as the UI.

## 14. Audit, events, notifications, jobs (§28–§32)

- **Audit:** the existing `AuditRecorder` hash chain:
  - new actions REVIEWED, SCHEDULED, EFFECTED and CORRECTED, plus the existing SUBMITTED, APPROVED,
    REJECTED, CANCELLED, SALARY_CHANGED, BULK_OPERATION, EXPORT, VIEW, CREATE / UPDATE;
  - sensitive values masked.
- **Events:** `CompensationEvent` carries `compensation.change.*`, `compensation.structure.approved`,
  `compensation.range.approved`, `compensation.cycle.*` and reminders. Context holds a reference,
  type, status, dates and employee code: never amounts, reasons or notes.
- **Notifications:** in-app, to the next people in the chain only, never to the employee.
- **Webhooks:** the allow-list covers change approved / scheduled / effective / cancelled, structure
  approved and cycle executed. `employee.salary_changed` (EmploymentEvent) is still emitted by the
  executor for existing integrations.
- **Jobs and scheduler:**
  - `EffectDueCompensation` and `SendCompensationReminders` are TenantAwareJob + BindTenantContext and
    unique per tenant;
  - `humiq:compensation:effect` runs at 00:20 and `humiq:compensation:send-reminders` at 08:15,
    both `withoutOverlapping()->onOneServer()`;
  - reminders are throttled through `compensation_reminder_logs`.

## 15. Analytics and privacy (§24, §43)

`CompensationAnalytics::summary(viewer, filters, asOf)` reports, within organisation scope and in a
constant number of queries:
- totals per currency;
- breakdowns by grade, department, location and employment type;
- range penetration (below / within / above, average compa-ratio);
- change counts.

**Privacy:** the small-group rule (`analytics_min_group`, 5, the same threshold as workforce, talent
and learning) applies to every group, to every count, and to the filtered population. A filter leaving
fewer than five people returns nothing but that fact.

**No judgements:** no recommendation, pay-fairness verdict, performance inference or attrition
prediction.

**Export:** CSV export of the compensation in force needs `compensation.export` and
`compensation.view`, and is audited (EXPORT).

## 16. Concurrency (real MySQL, `tests/MySql/CompensationConcurrencyTest.php`)

| # | Race | Protection | Without it |
|---|---|---|---|
| 1 | Two approvers, one change | Change row lock + status re-check | Both approved |
| 2 | Two executions, overlapping dates, one employee | Employee row lock + locking reads of active rows | Overlapping open rows |
| 3 | Two approvals, last of a budget | Budget row lock + running total | Both charged, budget exceeded |
| 4 | Two executors, one cycle | Cycle row lock + status (idempotent) | Second run fails mid-way on line locks |
| 5 | Cancellation vs effective-date processor | Change row lock in both | Both acted (two decisions audited) |
| 6 | Execution vs payroll finalisation | Payroll run lock (same lock order) + fingerprint check at finalisation | Deadlock (audit chain vs payslip FK) every time |

## 17. Known limitations

- **Pay frequency:** Payroll calculates monthly; other pay frequencies are refused until Payroll
  supports them.
- **Structure versions:** they apply to everyone on the structure from their date, and cannot start
  inside any finalized period of the tenant (tenant-wide, conservative).
- **Differencing:** amounts are suppressed below five people, but two filters that differ by fewer than
  five people can still be compared (a differencing attack). Mitigate by granting
  `compensation.analytics` narrowly.
- **Optional workflow:** the generic WorkflowEngine is not used for compensation approvals; the
  four-person chain is enforced in the domain service (as in Phases 5–10).
- **API:** no write API.
- **Range lookup:** for Employee 360 range position it uses the employee's position today.

## 18. Statutory

Unchanged:
- 24 rule versions, 0 verified, 5 open notices;
- the payroll component catalogue (statutory flags) and the statutory engine are not touched.

**Statutory production readiness: NOT DECLARED.**

## 19. Current salary on Employee 360, and revisions on CTC, gross or net pay (2026-11-27)

Owner request (2026-11-27): see the salary structure assigned to an employee with its full breakup and the statutory
details; see at a glance who has a salary and who is left; assign, revise or edit it from the employee; keep a complete,
audited history since joining (when, how often, by how much); and give a hike % (or a new amount) on CTC, gross pay or
net pay and let the structure work the salary out.

**Where things are**

| Place | What it holds |
|---|---|
| Employee 360 → Rewards → **Current salary** (`App\Livewire\Compensation\CurrentSalary`, first of `EmployeeResource::VIEW_LISTS['rewards']`) | Assigned / scheduled / not assigned said once; the salary in force today line by line (earnings, gross, deductions with the read-only statutory estimate, net pay, employer contributions, CTC, variable target); statutory details (applicability, PT state, regime; PAN/UAN/ESI only "on file / missing"); salary checks and pay mode; variable pay plans; the revision analysis. Actions: Assign salary, Revise salary, Edit salary in force, Print breakup. |
| Employee 360 → Rewards → **Salary history** (`CompensationRelationManager`, was "Compensation") | Every approved row with a **Change** column (% and amount against the row before) and a **Compare** slide-over: line by line against the previous salary on the same date, plus the audit trail of the change (proposed, submitted, reviewed, approved, executed, took effect — who and when, reference, reason). The old one-form "Propose compensation change" was removed (the wizard replaces it); "Propose from position" stays. |
| Pay → **Employee salary structures** (`SalaryStructureRegister`) | "Salary assigned" / "Not assigned yet" cards by the salary in force today (each filters the register), request chips (pending / approved / rejected), a **Salary** column; row actions **Assign salary** (never had one) or **Revise salary**, **View salary** (opens Current salary), More → Edit salary in force, Employee 360. The old "Status" chip column is hidden by default. |

**One wizard** (`App\Filament\Support\Compensation\SalaryChangeWizard`), used by both places: Employee statutory →
Salary details → Compare (Breakup for a first salary) → Review (outcome card). Purposes: `assign`, `revise`, `correct`.
"Edit salary in force" is a `correction` on the effective date of the salary in force; the server forces the type and
date whatever the form sends. Every purpose only **proposes** through `SalaryAssignments::propose` →
`CompensationChanges` (review, approval and execution by other people, as before); a change already open blocks another.

**The hike decided on the same page** (owner, 2026-11-28): under the hike % (or the new amount) on Salary details,
`SalaryChangeWizard::impact` → `filament.compensation.salary-change-impact` shows the annual CTC, gross pay a month and
net pay a month as **in force on the effective date → with this change**, the change and its %, with the row the change
is given on (CTC, gross or net) marked. It refreshes as the hike is typed (debounced; the date, basis, mode, amount and
currency fields are live). Before a hike is entered it shows the salary in force alone; a hike that would be refused says
why. The figures come from `previewData` (so they are exactly the Compare step's), with a stand-in reason while Reason —
typed below the hike — is still blank (Next still requires it). `SalaryRevisions::compare` headline carries
`ctc_before` / `gross_before` / `net_before`. A back-dated date adds the arrears line. Compare keeps the line-by-line
breakup.

**Revising on gross or net pay** (`App\Domain\Compensation\Services\SalaryRevisions::resolve`):
- *CTC* on a structure that balances to CTC: passed through to `SalaryAssignments` unchanged (percent or amount).
- *Gross pay* or *net pay* (a month), and *CTC* on a structure built from component amounts: solved. The target is the
  amount given, or the figure in force × (1 + %); the solver searches the CTC (or one scale for the component amounts —
  inputs are quantities and never scale) until the structure's own formulas give the target within 0.50 a month (1.00 a
  year for CTC): proportional and secant steps, then halving a bracket (a cliff such as the ESI ceiling has no exact
  answer; the closest side wins). Net pay is the take-home of the read-only statutory estimate (verified rules only,
  TDS excluded) — without verified rules it is gross less non-statutory deductions, and the screens say so.
- A hike on CTC starts from the CTC **recorded** on the salary in force (not what the same amounts would cost under
  today's statutory rules — the EPF ceiling change of September 2026 makes these differ for component-built structures).
- The CTC percentage of every revision made this way is recorded on the change (`increase_percent`, via
  `recorded_percent` in `SalaryAssignments::proposal`).

**Before → after** (`SalaryRevisions::compare`): both sides on the change's effective date (so only the revision
differs); pay rises are shown as good news, deduction changes neutral. **The salary story** (`SalaryRevisions::history`):
approved rows since joining with change, months since the previous one and the change's actors; analysis = revisions,
increases / reductions, total growth, growth a year (CAGR from the first salary to today or the exit date, after a year),
average and highest hike, last revised and months since, average months between revisions, service; a CTC sparkline.

**Access**: `CurrentSalary::canViewForRecord` = `CompensationAccess::mayViewCompensation`. Full readers see everything;
compensation.team managers see the salary, breakup and analysis (statutory facts only with employee.sensitive.view; no
open requests); the employee is pointed to My compensation (its own switches decide). Opening Current salary is an
audited sensitive read (`SensitiveAccessAuditor`, scope `compensation`, purpose `current_salary`); opening a wizard
records the statutory view as before; Print breakup is audited as an export.

Fixed along the way: the wizard's preview and review read the "Fixed amounts and inputs" field as raw key/value rows
while the form is open, which refused any proposal with a fixed amount ("Component [0] is not part of structure") in the
register's preview; `SalaryChangeWizard::keyValues` normalises it.

**Layout (redesigned the same day, owner: "it looks like a rough note")**: Rewards opens on Current salary — its overview
cards (which only pointed to Current salary and the payslips below) are not shown to whoever sees the panel. The panel is
a pay card (ink to iris, as the Home hero: "Salary assigned" / "Starts …" / "No salary assigned", the annual CTC in large
figures, the month, structure and since-when, the actions, and a bar of where the month's CTC goes: take-home, deductions,
reimbursements, employer contributions), then "Breakup a month" as three boxes (earnings with each line's share of gross,
deductions, employer contributions, each with its total), the month spelt out (gross − deductions = take-home; gross +
employer = CTC a month, with any unallocated remainder named), then Statutory (applicability chips, PT state, regime, IDs
as On file / Missing, the estimate in one sentence per state) beside Checks and payment, then Revisions since joining.
Amounts read in the currency's own grouping (`SalaryFormat`: ₹48,00,000, $4,800,000; paise only when there are any).
Styles: theme.css §X2 (`.pos-paycard`, `.pos-paysplit`, `.pos-paybox`, `.pos-payequation`, `.pos-statchip`, …).

Tests: `tests/Feature/Compensation/CurrentSalaryTest.php` (solver on CTC / gross / net / component amounts, compare,
history and analysis, the panel and its access, revise and edit from Employee 360, the register cards and actions);
updated `CompensationOwnershipTest` (4), `PayrollPagesRenderTest`, `IntelligenceTest` (360 card facts).

## 20. Salary uploads on the annual CTC, and arrears of back-dated changes (2026-11-27/28)

Owner: "what do we upload to give new joiners their first salary — just CTC or gross? Is there a bulk revision upload with an
effective date that pays past-month arrears, and does an individual revision do the same?" Then (2026-11-28): "if CTC
alone is needed and gross is not, just take CTC; add gross only if it is required." Gross is never required — the
structure's formulas work out gross, every component, PF, ESI, PT and take-home from the CTC — so the upload takes the
CTC only. (Structures built from component amounts instead of a CTC have their own upload, *Salary structure (employee
CTC manual)*. The Employee 360 wizard still lets HR give an individual salary on gross or net.)

**Salary upload** (Data import → Payroll → *CTC (employee CTC auto)*, `SalaryImports`, type `salaries`). One row per
employee; modes *Assign CTC to new employees*, *Revise CTC of existing employees* or *Both*. The downloadable starting
file has only Employee code, Salary structure, Annual CTC, Effective from and Reason; the format guide lists the rest.

| Column | Required | Notes |
|---|---|---|
| Employee code | yes | |
| Salary structure | first salary | by name (or code); blank on a revision keeps the structure in force |
| Annual CTC **or** Hike % | yes | a revision gives the new CTC, or a Hike % (−5 for a cut) |
| Hike on | no | CTC, gross or net, row by row; otherwise the upload's **"A Hike % is on"** choice made when mapping (CTC by default) |
| Effective from | yes (or a default date at mapping) | joining date for a new joiner |
| Reason, Currency, Variable target (annual), Change type | no | |
| one column per fixed / input component | no | monthly amount; blank = the structure's default |

Owner, 2026-11-28: "for revisions let the admin decide — a CTC amount, or a hike % on CTC, gross or net — so the impact
is easy to see". The admin picks what a Hike % is on when mapping the columns (a Hike on column differs row by row); the
structure's formulas are solved for the CTC that gives that rise (`SalaryRevisions::resolve`, as the Employee 360 wizard
does). Every revision row then shows how its CTC was reached ("Hike +10% on gross pay → annual CTC …") and its
**impact** — CTC, gross and take-home a month before → after, each with its % change (`SalaryRevisions::compare` on the
effective date; kept on the row as `match.impact`) — before anyone approves. A back-dated row's note also says which
months its arrears cover. Running the upload still prepares a draft compensation cycle (four people decide it).

**Arrears of back-dated changes** (`App\Domain\Payroll\Contracts\SalaryArrearsWriter`, `SalaryArrears`; setting
`payroll.arrears.back_dated`, default on, Setup → Payroll → Payroll run). Before, a change dated in a month whose
payroll was finalised was refused ("pay the difference as an arrear") by `AssignmentWriter` and the upload checks. Now:

1. `AssignmentWriter::write` still locks the payroll runs concerned, and with arrears on accepts the closed date; the
   timeline row keeps its true effective date. Closed entries, lines and payslips are never touched.
2. `CompensationChanges::schedule` (the executor's step, also used by cycle execution and so by uploads) then calls
   `SalaryArrearsWriter::record`: every finalised month of the employee from the date is calculated again by
   `PayrollCalculator` on the timeline as it now stands (the month's own attendance, loss of pay, proration and segments)
   and each **salary-structure** earning / reimbursement is compared with what was paid for it — the entry's own line plus
   arrears or recoveries of earlier back-dated changes for that month (so a later correction pays only the rest).
3. Each difference becomes a `PayrollAdjustment` in the employee's next open payroll month: type `arrear` (with the pay
   item, so its tax, PF and ESI treatment applies there — as the Salary arrear upload does) or `recovery` (a plain
   deduction with no pay item, so PF / ESI wages are never cut; the pay item's code ends the note), named
   "Basic arrear Sep 2026", with `reference_period_id` = the month it is for and source `compensation_change` / change id.
   They follow "payroll adjustments need approval". A month whose arrears cannot be worked out (formula error, no
   structure) refuses the execution with the reason.
4. `PayrollMonthReopen::blocker` refuses to reopen a month whose difference waits as arrears (the new salary would be
   paid twice) until those arrears are deleted on Payroll → Adjustments.

5. Owner, 2026-12-30: arrears are never taken without asking. `CompensationChanges::schedule(…, ?bool $arrears)` refuses a
   change that reaches a closed month until the executor answers; "No" writes the salary and records no arrears (kept in
   the audit metadata as `declined`). Asked by `ArrearsQuestion` on Execute of a change and of a cycle (uploads), and by the
   approval card (`AsksAboutArrears`); bulk approval cannot answer, so it refuses such a cycle. One answer covers a whole
   cycle. A later change reaching the same month asks again, and its difference includes what was declined.

The wizard's Compare step shows the closed months, the paying month and a rough figure (change in gross × months from
the date); its Review says the same. Salary history → Compare lists the arrears a change recorded (month, pay item,
amount, paying month, status). With the setting off, everything behaves as before (refused).

Known limits: PF on arrears is counted in the paying month's PF wages under the rule in force (the separate EPFO arrear
return is not built — see the Data import note on *PF arrear*); an employee who exits before the paying month gets the
adjustment in that month, which the full and final settlement does not read yet. Tests:
`tests/Feature/Compensation/SalaryArrearsTest.php`, `SalaryUploadTest` (CTC-only file, hike % on CTC / gross / net, impact), `CompensationOwnershipTest` #14 and
`PayrollFoundationTest` (refusal with the setting off).

## 21. Statutory deductions state-wise, ESI and gratuity on wages under the Labour Codes (2026-11-28)

The owner reported that employee PF was missing from the salary breakup while employer PF showed. They also asked for:

- gratuity, with the company choosing whether it is part of CTC or over and above it;
- LWF and PT by state ("a state without it: not applicable");
- a state picker in the salary change wizard;
- ESI on wages up to ₹21,000 rather than gross, and no switching ESI on above that;
- the same rules in the public CTC calculator, which must not deduct PT or LWF until a state is chosen.

The statutory positions behind these changes were researched first; see
`docs/compliance-research/2026-11-28-statutory-review/`.

- **Why employee PF was missing.** `SalaryProposalPreview::estimate` estimated only VERIFIED rule versions, and none
  are verified yet. Employer PF still showed because the structure works it out for balancing to CTC (`pf_employer`)
  from the same draft rule. The estimate now uses the version in force. Each scheme carries `verified` and the estimate
  carries `provisional`; screens say "estimated from draft rules (not yet verified)". Scheme states are `estimated`,
  `not_applicable`, `not_due`, `not_levied` (a state without PT or LWF), `no_state`, `not_covered` (ESI above the
  ceiling) and `no_rule`. `complete` holds when no scheme is `no_state` or `no_rule`.
- **Code wages.** `App\Domain\Payroll\Support\CodeWages` returns the greater of basic + DA + retaining allowance and
  half of the counted pay (config `humiq.payroll.code_wages`, from 21 Nov 2025; new classification `retaining`).
  ESI coverage and contributions use it (`PayrollComputation::codeWages`), as do the gratuity provision and PF wages.
  For PF, the owner decided the same day ("apply PF on code wages too"). `PayrollComputation::pfWages` counts the core
  heads and the earnings marked PF applicable in full, plus the rest of gross above half of it. Employer PF depends on
  the balancing component it is taken from, so `StructureFormulas::preview` re-evaluates until `pf_employer` settles on
  the whole breakup (totals `pf_employer`, `pf_wages`). `PayrollCalculator` then reads the settled `pf_employer` for the
  segment, so payroll pays the special allowance the breakup shows. Before 21 Nov 2025 the old basis applies.
- **Gratuity.** The provision is 15/26 of a month's Code wages a year, a twelfth a month. The rate comes from the
  GRATUITY rule: `StatutoryEngine::gratuityRateOn`.
  - `company_statutory_profiles.gratuity_in_ctc` defaults to false (over and above CTC), so existing salaries keep
    their breakup. It is set per company on Compliance → Statutory profiles → **Gratuity** (header button, needs
    `payroll.manage`; moved there 2026-12-10 from the older company profile page). A company without a saved profile
    is over and above CTC, so a profile row is created only when a company chooses "Part of CTC"; such a row alone does
    not bring back the "Company statutory profiles (older setup)" menu.
  - When it is true, the provision comes out of the structure's balancing component.
    `StructureFormulas::balancingCode` picks the last CTC earning worked out from CTC less other components. The
    provision is taken off it, unless its formula already uses the new variable `gratuity_ctc` (0 when over and above
    CTC). The preview iterates until the provision settles, since it depends on the gross it reduces.
    `PayrollCalculator` takes the same provision off the same line.
  - Preview totals carry `gratuity`, `gratuity_in_ctc` and `gratuity_wages`. The Current salary card shows
    "Gratuity (part of CTC)" under employer contributions, or a note "over and above CTC". The Compare step lists it.
  - No gratuity line is posted in payroll: the accounting provision stays actuarial.
  - **People outside gratuity (2026-12-19).** `employee_statutory_details.gratuity_applicable` (null = applies) takes a
    person, such as a consultant who is not an employee, out of gratuity. It is set on Edit employee → Statutory, the
    salary wizard or the Employee statutory upload. `EmployeeStatutoryDetail::gratuityAppliesTo` is the one reader:
    - the breakup and payroll have no provision, so where gratuity is part of CTC that amount goes back into gross pay;
    - the settlement adds no gratuity line (`GratuityDetermination::NOT_APPLICABLE`);
    - the gratuity register lists the person as "Does not apply".
    It is a switch on the person, not on the employment type: fixed-term and contract employees do earn gratuity.
    Tests: `tests/Feature/Compliance/GratuityApplicableTest.php`.
- **All the company pays by law is part of the CTC (owner, 2026-12-20: "everything would be part of ctc").** Employer PF,
  the PF administration and EDLI charges, employer ESI and the company's labour welfare fund come out of the CTC, never on
  top of it. Gratuity (the company's setting) and variable pay stay a choice, and since 2026-12-21 a structure may put PF
  over the CTC, since 2026-12-22 the PF charges alone (next item).
  - **From when.** Months that end on or after `StatutoryEngine::EMPLOYER_IN_CTC_FROM`: 1 Apr 2026, the start of the
    financial year (owner, 2026-12-22; it was 1 Dec 2026 until then, engine payroll-2.6). Earlier months stay as they were
    paid, also when a back-dated change works them out again (`SalaryArrears`): the charges and the fund over the CTC,
    employer PF and ESI in it only where a formula took them out. A back-dated change into April–November 2026 works those
    months out with all of it inside the CTC, so its arrears are smaller by what comes off the balancing component.
  - **How.** `StructureFormulas::preview` takes off the balancing component what its formula does not name itself
    (`employerCostCode`, `employerCostsOff`), so no saved structure has to change; a structure with a single earning worked
    out from the CTC gives it up there. `gross_monthly` leaves all of it out. A structure built from component amounts adds
    it to its CTC. A structure with no such component is told so.
  - **How it settles.** Every amount follows the pay it leaves, so it is worked out again until none changes. An amount that
    flips between two figures by a rupee's rounding keeps the higher one, so the CTC is never exceeded. One kept while the
    others still moved goes back to what is due if the month holds with it. No month is settled before every formula has
    read the same amounts, so basic can be a percentage of `gross_monthly` (until 2026-12-21 it was then worked out before
    PF had come off). ESI is settled as if covered and dropped when
    the pay that leaves is above its limit. Where an amount flips, the payslip's own line can be a rupee (the charges: two)
    below what was taken.
  - **The fund** is a twelfth of the company's share for the year in the employee's state
    (`StatutoryEngine::employerLwfForYear`), in whole rupees, rounded up so that twelve months cover the year
    (`WholeRupees::setAside`): Maharashtra 150 a year → 13 a month, Karnataka 100 → 9, Delhi 4.50 → 1, Haryana up to 840 → 70.
    Its lines are still posted in the fund's own months.
  - **Who it applies to.** `StructureFormulas::statutoryInputs` gives every caller the same answer for PF, ESI and the fund:
    the country, the establishment's or company's switch, and the employee's own (`StatutoryEngine::schemeApplies`). Nothing
    comes off for a scheme that does not apply.
  - **Payroll** (engine payroll-2.7) takes the same amounts off the same line and records them on the segment
    (`employer_in_ctc`). The statutory lines are the engine's own, so returns and challans do not change.
  - **Totals** carry `pf_charges`, `pf_charges_in_ctc`, `employer_in_ctc`, `lwf_employer`, `lwf_employer_year` and `lwf_state` beside
    `pf_employer` and `esi_employer`.
  - **Where it shows.** `SalaryRevisions::side` lists it all under `employer` (in CTC), so gross pay plus those contributions
    come to the CTC; the letter annexure has a line for each. `employer_over` keeps gratuity outside the CTC, and ESI that
    goes on to the end of its contribution period on a salary already above the limit, for which nothing is set aside.
  - Tests: `tests/Feature/Payroll/EmployerCostsInCtcTest.php`.
- **Company PF and the statutory bonus: in the CTC or over it (owner, 2026-12-21).** Two choices of a structure version,
  `pf_in_ctc` (default true) and `bonus_in_ctc` (default false), so that the payslip matches an offer RecruitmentEdge made
  with the same choices. The defaults are what every structure did before, and leave its checksum as it was. They hold in
  every month the version covers.
  - **PF over the CTC.** Nothing comes off the pay for PF or its charges, and `pf_employer` reads 0 in formulas. PF is still
    worked out and paid in full, and the employee's own share is still deducted.
  - **Bonus in the CTC.** A twelfth of the year's bonus comes off the balancing component and out of `gross_monthly`. It is
    worked out as a bonus run pays it (`BonusBasis::ofYear`): on basic + DA up to the calculation ceiling, at the company's
    percentage (`BonusRuns::rateUnder`), less a bonus the structure already pays every month. Above the eligibility ceiling
    nothing is set aside, settled as ESI is. No formula names it and no payslip line shows it: it is paid once a year by
    Pay → Process bonus.
  - **Where it shows.** Totals carry `pf_over_ctc`, `bonus_in_ctc`, `bonus_set_aside`, `bonus_wages` and
    `bonus_wage_ceiling`. `SalaryRevisions::side` lists the bonus under `employer` and PF over the CTC under
    `employer_over`; the letter annexure has a line for the bonus, and none for PF over the CTC. Payroll records `pf_over_ctc` and `bonus_set_aside` on the segment.
  - **PF charges over the CTC (owner, 2026-12-22).** A third choice, `pf_charges_in_ctc` (default true), asked in the
    builder's step 2 only when Company PF is part of the CTC; over it, the charges go with PF whatever it says. False: employer
    PF still comes out of the CTC, the PF administration and EDLI charges do not, so nothing comes off the pay for them.
    Totals carry `pf_charges_in_ctc` (true only in a month from April 2026, with PF and the charges both chosen in);
    `employerCostsOff` leaves the charges where it is false. `SalaryRevisions::side` lists them under `employer_over`, the
    letter annexure leaves them out, and payroll records `pf_charges_over_ctc` on the segment. The checksum takes the choice
    only when false, so the checksums of approved versions reproduce.
  - Tests: `tests/Feature/Payroll/CtcChoicesTest.php`.
- **PT and LWF by state.** `StateLevies` and `StatutoryEngine::professionalTax` / `labourWelfareFund` apply; see
  `docs/compliance/pt-lwf.md`. The employee's chosen state (`pt_state_code`) is the LWF state too.
  `employee_statutory_details.lwf_applicable` (null = applies) is the LWF switch on the employee. Company statutory
  settings now default LWF to on.
- **Salary change wizard, step 1.**
  - The state is a list in which each state says what it levies ("Uttar Pradesh — no PT, no LWF"), and it decides PT
    and LWF.
  - PT and LWF toggles give way to "not applicable" for a state without them.
  - The ESI toggle is disabled (off) when the salary in force gives Code wages above the ESI ceiling. Submitting with
    ESI switched on is refused when the proposed salary does (`SalaryProposalPreview::esiEligibility`).
- **Public CTC calculator.**
  - A state list; PT and LWF come from that state's rule version in force (`CalculatorRules::states()`, cached an hour).
    They are left out until a state is chosen.
  - ESI and gratuity are on Code wages. The gross is settled by iteration, because the employer's ESI and an in-CTC
    gratuity come out of CTC.
  - The take-home is a typical month (April); PT and LWF list their other months.
  - The gratuity calculator follows the Code: Code wages, and one year pro rata for fixed-term staff.
- **Tests:** `tests/Feature/Compliance/StatutoryStateWiseTest.php`.

## Employer ESI inside CTC (`esi_employer`, 2026-12-07)

Owner request: employer ESI can be part of CTC, the way employer PF already is.

- **Variable.** `esi_employer` (`FormulaVariables::PAY`) is the employer's ESI on the ESI wages of the whole breakup. A
  balancing formula takes it out of CTC: `max(0, ctc_monthly - basic - hra - … - pf_employer - esi_employer)`. It is
  refused in a structure built from component amounts, like `pf_employer`.
- **How it settles.** `StructureFormulas::preview` iterates as for `pf_employer`. ESI wages follow
  `StatutoryEngine::apply()`: Labour Code wages over the ESI-counted earnings, the disability ceiling, the employee
  exemption and the employer's disability relief (`StatutoryEngine::esiOn`).
  - Cover is tested on the gross left once employer ESI is out of CTC. This is the usual Indian payroll practice, and it
    picks the covered answer when both answers are consistent.
  - When even that gross is above the ceiling, `esi_employer` is 0.
  - If rounding flips between two rupee amounts, the higher one is kept, so the CTC is never exceeded.
  - `PayrollCalculator` reads the settled figure (totals `esi_employer`), so payroll pays what the preview shows.
    Employer ESI in payroll is still the statutory engine's own `ESI_ER` line.
- **Who it applies to.** The establishment's ESI switch and the employee's `esic_applicable` decide it:
  `StructureFormulas::statutoryInputs`.
- **Builder.** Until 20 Dec 2026 step 2 asked "Employer ESI: Part of CTC / Over and above CTC". It is always part of CTC
  since then (see "All the company pays by law is part of the CTC" above), so the question is gone, and
  `StructureFormulas::balancingFormula` always writes `- esi_employer` when the structure has ESI-counted earnings. Saved
  formulas without it need no change.
- **Check step.** Shows Employer ESI in the CTC table. A "Deducted from pay" table lists PF (employee), ESI (employee)
  with its wages, or why ESI does not cover the sample, other structure deductions, and
  take-home before PT and income tax. The sample has a "Covered by ESI" switch. The structure-version preview shows
  employer ESI and employee PF + ESI too.
- **Where it lands.** `SalaryRevisions::side` puts `ESI_ER` in the in-CTC `employer` group (`esi_in_ctc`). The letter
  annexure lists "Employer ESI" under employer contributions.
- **Tests:** `tests/Feature/Payroll/EmployerEsiInCtcTest.php`.


## Gross pay inside the CTC (`gross_monthly`, 2026-12-10)

Owner report (live): an annual CTC of 4,17,828 with gratuity inside it showed gross pay of 34,819 a month, the whole
monthly CTC, with the gratuity provision of 1,201.92 on top. The structure had basic at least 25,000 and
`HRA = min(0.5*basic, ctc_monthly - basic)`. HRA took everything basic left of the CTC, so the balancing special
allowance was 0 and had nothing to give up for gratuity. Payroll would have paid 1,201.92 a month over the agreed CTC.

- **Market practice.** Only the annual CTC is uploaded. Gross pay is derived: CTC = gross + all the company pays by law
  (employer PF and its charges, employer ESI, labour welfare fund) + gratuity (when part of CTC). Uploading gross as well would let the two disagree.
- **Variable.** `gross_monthly` (`FormulaVariables::PAY`) is the monthly CTC less all the company pays by law (before
  April 2026: employer PF, and employer ESI when a formula uses `esi_employer`; the PF charges only where the structure has
  them in the CTC, from 2026-12-22), and less the gratuity provision when
  the company keeps it inside CTC (statutory profile). A formula that takes "what is left" uses it:
  `HRA = min(0.5*basic, gross_monthly - basic)`, or `SPECIAL = max(0, gross_monthly - basic - hra - conv)`.
  - Using it puts employer PF inside CTC (`pf_in_ctc`), as `pf_employer` does. With PF off for the employee it is 0,
    so only gratuity comes out.
  - It is refused in a structure built from component amounts.
  - The check warns when a formula takes `pf_employer`, `esi_employer` or `gratuity_ctc` off it again (counted twice).
- **How it settles.** `StructureFormulas::preview` settles it over the same passes as employer PF, ESI and gratuity.
  When it is used, employer PF is taken on the whole breakup, under the Labour Codes or not. Totals carry
  `gross_monthly`, and `PayrollCalculator` reads that settled figure, so payroll pays what the preview shows.
- **Balancing.** A formula on `gross_monthly` and other components counts as the balancing component
  (`balancingCode`, `balancingErrors`). Gratuity is never taken off it a second time: the hidden take-off skips formulas
  that use `gross_monthly`, as it skips `gratuity_ctc`.
- **Over the CTC is said, never hidden.**
  - The preview names the earlier formula that took what was left of `ctc_monthly` when the breakup is over the CTC:
    "HRA takes what is left of ctc_monthly, leaving nothing for the employer PF, ESI, gratuity or welfare fund inside
    the CTC: use gross_monthly there in place of ctc_monthly."
  - `SalaryProposalPreview::checks` starts with a `ctc` check, "Breakup and CTC" on the Current salary card: "The
    breakup is ₹1,201.92 a month more than the CTC of ₹34,819." or "The breakup adds up to the CTC." The salary change
    wizard's preview shows it too.
  - The Current salary card's sum ends in "Comes to …" instead of "CTC a month" when the two differ, with "₹… a month
    over / under the CTC of ₹…" beneath it.
  - Pre-payroll checks already list it (`unbalanced_ctc`).
- **Builder.** The Check step has a "Gratuity part of CTC" sample switch. It is on when a company of the organisation
  keeps gratuity inside CTC, and it shows "Gratuity a month". The formula guide lists `gross_monthly` and two recipes.
- **Fixing the live structure.** Change HRA to `min(0.5*basic, gross_monthly - basic)` in the builder and have the new
  version approved. Breakups are worked out from the version in force, so salaries already assigned follow from the
  new version's start date without a new upload.
- **Statutory bonus a month (formula guide recipe).** `if(basic <= 21000, round(min(basic, 7000) * 8.33 / 100), 0)`:
  eligible on wages up to 21,000 a month, worked out on at most 7,000, at the minimum 8.33%, in whole rupees (the
  BONUS rule v2 under the Code on Wages; a higher Central minimum wage is entered on the bonus run). The live structure
  had `if(basic <= 21000, basic*0.0481)` (the gratuity rate, no 7,000 base). Bonus paid monthly through a `bonus`
  earning counts as already paid in the yearly bonus run (`BonusBasis::paid`). The component's own rounding (Nearest
  rupee) keeps part months whole on the payslip.
- **Tests:** `tests/Feature/Payroll/GrossInsideCtcTest.php`.

## Two people for a change of pay (`compensation.approval_people`, 2026-12-07)

Owner request: four people is too many for a small company.

- **Setting.** Setup → Payroll → Salary changes → "People needed to change pay".
  - **Four** (default): the preparer, reviewer, approver and executor are four different people, as before.
  - **Two**: the preparer, and one other person who reviews, approves and executes.
- **What it covers.** Single salary changes (`CompensationChanges`), pay review cycles and salary uploads
  (`CompensationCycles`; an upload's lines go through `CompensationChanges` too). One rule, in
  `Compensation\Support\CompensationDuties`:
  - `apart()` narrows the duties `assertNotActor` keeps apart: with two people, only the proposer / preparer.
  - `mayAct()` decides button visibility for changes and cycles and the approval centre's Approve.
  - `except()` decides who is told about, or reminded of, the next step.
- **What does not change.**
  - The preparer never decides their own change.
  - Nobody acts on their own compensation.
  - A change is still reviewed before it is approved.
  - Each step still needs its own permission (`compensation.review` / `approve` / `execute`) and writes its own audit
    record.
  - Structure versions, ranges and budgets keep their own two-person approval.
- **Database checks (fixed 2026-12-08).** The October CHECKs `comp_changes_sod_check` and `comp_cycles_sod_check` still
  demanded four people, so on MySQL/MariaDB the second person's Approve failed ("CONSTRAINT comp_changes_sod_check
  failed", approved_by = reviewed_by). SQLite tests do not enforce CHECKs, so the suite stayed green. A CHECK cannot
  read a tenant setting, so migration `2027_02_17_100001_relax_compensation_duty_checks_for_two_person_mode` keeps
  only what holds in both modes: the preparer never reviews, approves, rejects, schedules or executes their own change.
  The four-person separation stays in the services.
- **Database errors in decisions.** `ApprovalDecisions` reports a `QueryException` and shows "This could not be saved.
  The error has been logged for your administrator." instead of the SQL (which named the server and database).
- **Tests:** `tests/Feature/Compensation/TwoPersonPayApprovalTest.php`.

### Pay review cycles in My work (2026-12-07)

Owner report: a salary upload stayed "Pending" and the second person had no option to approve it. The upload had made a
draft cycle only the uploader could submit, and cycles were not in My work.

- **An upload submits itself.** Since 2026-12-10 `CompensationCycles::fromUpload` submits it, for every upload screen
  (see "Every upload goes to review" below). If that fails, the cycle stays a draft and My work lists it for the uploader
  under Needs attention ("Send for review: …", `WorkInbox::uploadDrafts`).
- **One item per cycle.** `Experience\Sources\CompensationCycleApprovalSource` lists a submitted, under-review or
  approved cycle (upload or merit) for the person whose step is next. Its lines are no longer listed one by one in the
  approval centre (`compensationChanges` skips changes with a `compensation_cycle_id`).
- **Approve takes it as far as the person may.** `steps()` is review, then approve, then execute, each allowed by
  permission and `CompensationDuties::mayAct`. With four people that is one step ("Mark reviewed", "Approve" or
  "Execute"). With two it is all three ("Approve and execute"). Each step still runs through `CompensationCycles`. If a
  later step fails, the earlier ones stay and the message says where it stopped.
- **Reject** (with a reason) while submitted or under review.
- **The preparer** sees their cycles under Waiting on others ("Waiting for review / approval / to be executed").
- **Uploads run before this.** `php artisan humiq:compensation:submit-draft-uploads` (`--dry-run`, `--tenant=`)
  submits every salary upload cycle still in draft, as its uploader. `deploy.sh` runs it on each deploy; it is
  reported, never fatal, and does nothing when no upload is in draft. Merit cycles in draft are left alone.

### Approve or reject some employees of a cycle (2026-12-08)

Owner request: on review, pick one, several or every employee to approve or reject, so that "all except one" is possible.

- **Inbox / Approval Center / My work drawer.** A cycle under review (submitted or under review, two or more open lines)
  shows its employees with tick boxes, all ticked, an All toggle and each line's CTC before → after (amounts only for
  people who may see them, `CompensationAccess::mayViewChange`). The buttons read "(3 of 4)" while some are unticked.
  - **Approve** with some unticked: the unticked lines are rejected first (the note, or "Not approved with the rest of
    CODE."), then the cycle goes through its usual steps. Both happen in one transaction.
  - **Reject** with some ticked: only those are rejected (a reason is required). The cycle keeps its status and stays
    in the queue for the rest.
  - Everything ticked = the whole cycle, as before.
- **Cycle page.** The employees table has "Reject selected" for reviewers and approvers who did not prepare it.
- **Code.** `CompensationCycles::leaveOut` (locks the cycle, rejects each line through `CompensationChanges::reject`,
  audits the cycle, notifies the preparer with `compensation.cycle.lines_rejected`; rejecting every open line rejects
  the cycle). The Experience side uses the optional `DecidesInParts` contract, implemented by
  `CompensationCycleApprovalSource`. `ApprovalDecisions::decide(..., $parts)` sends the ticked ids to it.
- **Tests:** `tests/Feature/Compensation/PickCycleEmployeesTest.php`.

### Every upload goes to review, and says where it stands (2026-12-10)

Owner report (production, upload 25, "Payroll & Compensation (master upload)" › Salaries): the sheet was imported,
the employee's pay change showed "Draft", the uploader could not see with whom it was pending, and the approver's inbox
was empty.

- **Root cause.** Only `SalaryImports::run` submitted its cycle (2026-12-07). The Data import sheets
  (`CompensationRowImports`: Salary structure (employee CTC manual) = the workbook's "Salaries" sheet, and pay group
  changes) prepared their cycle and left it a draft. A draft waits for its preparer alone, so it reached no inbox.
- **Fix at the source.** `CompensationCycles::fromUpload` sends every upload cycle for review as it is made, whatever
  the upload screen. If the submission is refused, the cycle stays a draft (reported), and the uploader is reminded in
  My work and gets **Send for review** on the upload page.
- **One account of where it stands: `Compensation\Support\CycleProgress`.**
  - `of()` gives the stage ("Waiting for review", "Waiting for approval", "Waiting to be executed", "Executed: in force
    from …", "Rejected", "Not sent for review"), the people who may take the next step by name, and since when.
  - The people: active holders of the step's permission whom `CompensationDuties::mayAct` allows and whose
    organisation scope reaches the cycle. A draft waits with its preparer.
  - `timeline()` builds every step from the cycle's audit events: uploaded, sent for review, reviewed, approved,
    employees left out, rejected or cancelled with the reason, executed. Each step has who and when.
  - `ofImport()` finds the cycles an upload made, including those of the sheets of a workbook.
- **Where it is shown.**
  - **Upload page:** a "Pay changes" panel (stage, With: names · since, timeline, Open cycle). The upload's next-step
    note says the same.
  - **Cycle page:** "Where it stands" at the top.
  - **Approver's Inbox / Approval Center:** the item's facts read "Waiting for review since …". Its "Workflow and
    policy" trail is the cycle's timeline with "Waiting with … since …". This works through the optional
    `Experience\Contracts\TellsItsTrail` contract, which `RequestTimeline::forItem` asks first.
  - **Uploader's My work:** Waiting on others reads "Waiting for review · Shivangi Rajawat · since …".
  - **Employee 360 → Compensation changes, the Compensation changes queue, and the Salary structures register's
    Latest request:** "In UPLOAD-25 · Waiting for review · …". This is worked out once per cycle per request
    (`lineOfChange`, `once()`).
- **Production.** Uploads already left in draft are sent for review by the deploy step
  `humiq:compensation:submit-draft-uploads`, or by their uploader with Send for review.
- **When it cannot go, it says why (same day, after the deploy).** `CompensationCycles::sendForReview` is the one way an
  upload is sent: by the upload run, by the deploy step and by the Send for review button. When the submission is
  refused, the reason is kept on the cycle's record (a StatusChange audit event with `event = not_sent`). The timeline
  then shows "Could not be sent for review" with that reason. A database refusal is logged, and the record says only
  that it was logged.
- **Who cannot act, and why.** `CycleProgress::of()['not_with']` lists the active holders of the step's permission whom
  a rule keeps out. The reasons are "uploaded it" / "prepared it", "reviewed it" / "approved it" (four people), and
  "outside their data access". The upload panel and the inbox trail show these as "Can't act: …", so a missing name
  explains itself.
- **Setup link to one setting.** `?setting=` opens the settings wizard on the step that holds it and now scrolls down to
  it, past the module's screens and policies.
- **Tests:** `tests/Feature/Compensation/CycleProgressTest.php`. `PayrollImportsTest` now expects a submitted cycle.

## Structures for particular employees, and which structure wins (2026-12-10)

Owner: a salary structure can be set up for one employee or a hand-picked group, beside the company, unit,
department and other position dimensions it already covered, and a structure set up for an employee takes precedence
over one that covers them only through their company or position.

- **Naming employees.** `salary_structure_versions.employee_ids` (JSON, null = names nobody). In the builder's
  "Who it applies to" step the "Only for some people?" pills end with **Particular employees**; ticking it opens an
  employee search (name, code, work e-mail, designation; within the chosen company; leavers left out; the reader's
  access scope narrows it; a code typed in full comes first). Under it, **Paste employee codes** takes a column
  copied from Excel (one code a line; tabs, commas, semicolons or spaces work too; any case). When the box is left,
  or on **Add**, every match is added and each shows as "code · name" to cross-check. One code shows "Added E001 ·
  Name". Codes not found, in another company or of leavers stay in the box, named in one line
  (`StructureApplicabilitySchema::pastedEmployees`). `CompensationStructures` checks every id exists, refuses an employee who works in
  another company when the structure is for one company, caps a version at 2,000 names, keeps the names on the next
  version and freezes them with the rest of the content once submitted. The checksum includes them only when set,
  so earlier checksums still reproduce.
- **Who a version covers** (`SalaryStructureVersion::mismatch($position, $employeeId)`): the company first (a name
  never reaches into another company). Then a named employee is covered whatever their position. A version narrowed
  by dimensions covers the people matching every dimension, plus the named ones. A version that names employees and
  narrows nothing else covers only them (`NAMED_ONLY`: "is only for the employees it names").
  `CompensationChanges` and the transfer/promotion check (`PositionRequirements`) pass the employee, so a named
  employee's structure still fits after they change department.
- **Which structure wins** (`StructureMatches`): every active structure whose approved version in force on the date
  covers the employee, ordered:
  1. named for the employee;
  2. narrowed by position dimensions (the more dimensions, the closer the fit; one company before every company);
  3. their company;
  4. every company.

  Each match carries its reason ("Named for this employee", "For their department and grade", …). When the first
  two are equally specific (two structures naming the same person, two company-wide structures), nothing is picked
  and the person choosing names one. The builder's Save step lists "Also named in …" for such overlaps.
- **Where it is used.**
  - The Employee 360 salary wizard lists the structures that fit first, each with its reason, and a first salary
    starts on the one that wins.
  - Bulk *Assign salary* offers "The structure that applies to each one" (`SalaryAssignments::APPLIES`).
  - A salary upload with the structure blank on a first salary takes the one that applies; no match or a tie is
    the row's error. A blank cell on a revision still keeps the structure in force.

  A structure is still assigned by a person: payroll reads the assignment, never the precedence.
