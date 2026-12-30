# Payroll — architecture

Phase 4 (27 September 2026). Describes what is implemented; *deferred* items are not built. Statutory rates remain **illustrative** (see §8).

## 1. Pipeline (engine `payroll-2.4`: 2.1 = Phase 5 establishment-resolved statutory context; 2.2 = salary TDS by payment date; 2.3 = compensation through `CompensationOutput`; 2.4 = formula flexibility, §2.1)

```
PayrollPeriod (company, month; open → closed)
  └─ PayrollRun  draft → calculated → validated → approved → finalized → paid   (approved → draft allowed, audited; finalized and paid runs are never reopened, 2026-10-28)
       └─ PayrollCalculator::calculate(employee, period)
            1 eligibility window (joining / exit)
            2 salary segments — every EmployeeSalaryAssignment effective in the window (mid-month revisions split)
            3 loss of pay — AttendanceOutput (absent day 1; half day 0.5; half-day leave with nothing in the other half 0.5) + LeaveOutput::unpaidDays (approved unpaid leave) + approved manual LOP; at most 1 a day
            4 divisor — setting payroll.proration_basis: calendar_days | fixed_days (payroll.proration_fixed_days) | working_days (scheduled days from AttendanceOutput)
            5 earnings per segment (FormulaEngine, sandboxed arithmetic) — prorated components per segment; fixed and overtime-driven components once, on the current salary
            6 approved adjustments (earning, deduction, reimbursement, arrear, recovery, correction, lop)
            7 statutory lines — StatutoryEngine from versioned ComplianceRules (EPF, ESI, PT, LWF, TDS; generic SS/TAX for other jurisdictions)
            8 net, negative-net policy, bank check → exceptions
       └─ PayrollEntry + PayrollEntryLine (basis per line) → Payslip snapshot on finalization
```

The engine never reads punches, never recalculates attendance and never touches leave balances (architecture test). Attendance and leave are consumed only as `AttendanceOutput` / `LeaveOutput`.

### 1.1 Pay cycle (2026-10-28)

A payroll month's dates come from the tenant's **pay cycle**, setting `payroll.pay_cycle`. It holds a list of dated changes, `[{from: 2026-11-25}]`, and each `from` is the first day of the first month on a new cycle. From 25 Nov 2026, December runs 25 Nov – 24 Dec and every later month runs from the 25th to the 24th. Before the first change, months are calendar months. A month is named after the month it ends in. Every company of the tenant shares the cycle, so the monthly attendance upload stays one sheet a month.

Admins manage it under **Payroll → Pay cycle** (`PayCyclePage`, `payroll.manage`). They pick **From: the cycle starts on** in a date picker and **To payroll month** (a month, with financial-year ends marked, or **Until changed**; the same month as the first for one month only). The 29th to the 31st are disabled, and so is every date up to the end of the last month with a payroll run; with no run yet (a first set up) the picker goes back two years. Month cards show what the months around the change cover for each company before saving, and a long run of months folds its middle into one card. The reason is audited with the setting. A change that has not started yet can be cancelled; cancelling the scheduled end of a change already in force leaves it running until changed.

- **Where the rules live.** `PayCycle` (`Payroll\Services`) holds them. `PayrollPeriod::for()` and `::containing(company, date)` delegate to it. Other modules read the cycle through `Payroll\Contracts\PayCycleReader`.
- **Changeover month.** The month before a change ends the day before the change starts. A calendar October followed by a change on 25 Nov makes November 1–24 Nov (shorter). Going back to calendar months from 1 Dec after a 25th cycle makes November 25 Oct – 30 Nov (longer). No day is paid twice or left out.
- **Same first month.** A change until changed replaces every change whose first month is not before its own. A change to the day already in force changes nothing and is dropped.
- **Last month.** A change with a last month (`withChange($from, $until)`, `change($from, $reason, $until)`; months as `year * 12 + month - 1`) is stored as two changes: its own and one taking the month after the last back to the cycle that month had (`PayCycle::startOf()`, `dayAt()`). It replaces only the changes during its months; later changes stay. The last month absorbs the changeover: 25th months from December to March, then calendar months, make March 25 Feb – 31 Mar. One month on the 25th between calendar months makes that month 25 Nov – 31 Dec. `financialYearEnd()` gives the March that ends a month's financial year (`humiq.compliance.financial_year_start_month`).
- **Fixed dates.** A month's dates are fixed once a run is opened for it or it closes. Before that, they follow the cycle as it is now: `for()` re-dates the month, and saving a change re-dates every open month with no run. A change must start after `PayCycle::fixedUntil()`, the last fixed month's end. A month next to a fixed month also starts or ends against it.
- **Selecting months by name.** Code that selects months by name uses `year`/`month` or the `monthsBetween($from, $to)` scope, never `start_date`. A month counts when its 1st is in the range, the same as before for calendar months. That covers statutory returns (`StatutoryPayrollSource`, `EpfReturns`), workforce cost, compliance-report payroll states, analytics period columns and the API `period` (`PayrollPeriod::key()`).
- **Wage month.** Statutory wage months (PF, ESI, PT, LWF months) are the month's name. TDS stays on the payment date, which defaults to the period end.
- **Calendar-month registers.** Compliance registers built from attendance (muster rolls, wage registers) still read calendar months (`ReportPeriod`). Whether they follow the cycle is an open decision.

## 2. Salary structure and components

`salary_components` (tenant-configurable, code-unique) with a controlled `type` (earning, deduction, employer_contribution, reimbursement — `SalaryComponent::TYPES`), classification, calculation method (fixed value from the assignment, formula, statutory), flags (taxable, PF/ESI wages, CTC, gross, recurring, proratable, arrear-eligible, statutory) and effective dates. `salary_structures` order components with optional formula overrides. Statutory components are platform-owned and locked.

### 2.1 Formulas (engine `payroll-2.4`)

- **Engine:** `FormulaEngine` (tokenizer + shunting-yard, no PHP `eval`): numbers, `"text"`, variables, `+ - * / %`, comparisons, `&& ||`, and the whitelisted `FormulaEngine::FUNCTIONS`: `min max clamp round round_to ceil_to floor_to floor ceil abs if in between lookup slab`. Arity, alternation of values and operators, and unknown functions are parse errors. `"basic * 40%"` gets a hint, because `%` is the remainder operator, not percent. Text compares ignoring case and is refused in arithmetic. A division by zero poisons only its own value, so an untaken `if` / `lookup` / `slab` branch does not fail the formula.
- **Which formula runs:** `SalaryComponent::formulaFor(override)`. The structure line's override applies whatever the calculation method; otherwise the component's formula when it is formula-calculated; otherwise the fixed amount on the employee's compensation. Payroll 2.3 ignored an override on a fixed component.
- **Names:** `Payroll\Support\FormulaVariables` is the single catalogue, used by the calculator, the draft check, the preview and the in-app guide. It covers:
  - pay and month values (`ctc_annual`, `ctc_monthly`, `variable_target_annual`, `days_in_period`, `paid_days`, `lop_days`, `overtime_*`, `pf_employer`, `esi_employer`, `gratuity_ctc`);
  - employee values read from the position on the last day paid (`grade`, `grade_rank`, `level`, `company`, `location`, `work_city`, `work_state`, `department`, `designation`, `employment_type`, `employee_category`, `years_of_service`), loaded once per entry and only when a formula uses one;
  - the structure version's **parameters** (`salary_structure_versions.parameters`, named numbers such as `basic_pct = 50`, versioned and approved with the version);
  - the lowercase codes of the components above the line.

  These names are reserved: a new component code or a parameter cannot take one, nor a statutory code.
- **Order:** lines run in sort order. A formula may use only the components above it.
- **Draft check:** `StructureFormulas::check` runs when a draft is created, saved or submitted (`CompensationStructures`; errors roll the save back). It reports parse errors, unknown names (with a "did you mean"), components used before they are calculated, components missing from the structure, statutory codes, self-reference and bad parameter names. It also warns when `pf_employer` is used above a PF-wage component.
- **Preview:** `StructureFormulas::preview` gives the full-month breakup for a sample CTC, fixed amounts and employee values, using the same rules as the calculator. The employer-PF estimate goes through `StatutoryEngine::employerPfOn`, the ESI estimate (employer, employee, cover) through `StatutoryEngine::esiOn`; totals also carry a full month's employee PF. The preview reconciles to monthly CTC and shows advisory guardrails from `humiq.payroll.guardrails`. The only one so far is the Code on Wages 50% wage-share check, which is *advisory, not legal advice*; the statutory engine does **not** apply the wage add-back to PF / gratuity.
- **UI:** structure Versions: a **Formula guide** header action, a **Preview** row action, a parameters editor and a live preview in the draft form, and a placeholder showing each line's default formula. The components form links to the guide.
- **Known limit:** editing a catalogue component's formula changes it for every structure without an override, including approved versions, because catalogue formulas are not versioned. Structure-specific formulas belong in an override, which is versioned and approved.

## 3. Effective-dated salary

`employee_salary_assignments` are effective-dated rows; `Salaries::assign()` closes the previous one and is audited as sensitive (`SALARY_CHANGED`) and emits `employee.salary_changed`. A revision whose effective date falls inside a period the employee was already paid for (finalized/paid run) is refused — pay the difference as an arrear.

## 4. Overtime

Only `approved_overtime_minutes` from `AttendanceOutput` are used, through a component whose formula references `overtime_minutes`/`overtime_hours` (the rate is tenant configuration). With approved overtime and no such component the entry gets an `overtime_unpaid` exception; no rate is invented.

## 5. Explainability

Each line keeps `basis` (segments with from/to/full-month/paid/proration, formula, divisor, proration basis; statutory rule id, code, version, jurisdiction, state, effective date, verification status, source; adjustment id and source). Each entry keeps `inputs` (engine version, eligibility window, divisor, LOP by date, manual LOP, attendance summary and calculation versions, the `LeaveOutput` quantities, segments). Each run keeps `calculation_version`, `rule_versions` (every statutory rule version used) and `reconciliation`.

## 6. Exceptions

Blocking: `no_salary`, `no_structure`, `formula_error`, `invalid_component`, `negative_net` (unless `payroll.negative_net_policy = allow`). Warnings: `attendance_missing`, `attendance_incomplete`, `overtime_unpaid`, `no_bank`, and the statutory warnings (`no_pan`, …). Validation refuses a run with blocking entries.

## 7. Approval and finalization

Separation of duties (preparer ≠ approver). Calculation, approval and finalization each lock the run row. Finalization re-checks on the locked row: status approved, calculation version = current engine, no blocking entries, reconciliation balanced, and — when `humiq.compliance.enforce_verified_rules` is on (production default) — every active statutory rule for the jurisdiction verified. It then locks the period's attendance days, closes the period, generates payslips (unique per entry) and audits `PAYROLL_FINALIZED`.

## 8. Statutory verification status

All 22 synced rule versions (India EPF, ESI, PT by state, LWF, TDS; UAE generic) are `illustrative`. Production finalization is therefore blocked until each is verified against its official source and marked `verified` with `verified_at` (compliance phase). Nothing in the code claims statutory compliance.

## 9. Immutability and corrections

Entries and lines of finalized/paid runs refuse update and delete; adjustments of a closed period are refused; attendance days are locked and leave on locked days cannot be approved or cancelled. Corrections: an **arrear** or **recovery** adjustment in an open period with `reference_period_id` pointing at the closed one. `PayrollRuns::reopen()` (an approved run back to draft) refuses a finalized or paid run on the locked row and audits the attempt (`REJECTED`); `PayrollRun`, `PayrollPeriod` and `Payslip` refuse the same change through Eloquent — a payslip's snapshot, number and links never change once issued, only the employee's first view (`viewed_at`). Automatic arrear computation from retro salary/attendance changes is *deferred*.

**Reopening the latest closed month (streamline S2, decision ST-1, owner 2026-11-05).** `PayrollMonthReopen::reopen()` (permission `payroll.reopen_closed`, a reason) is the only way back: refused once the month is marked paid, when a later month of the company is closed or approved, or when a non-cancelled statutory challan, or a return covering the month that was exported or filed, exists. In one transaction, under `App\Support\Settlements\SettlementReversal` (the one switch the run, period, payslip, pledge and reward-point guards accept), it gives back everything closing did: every `PayrollInputSource::unsettle()` returns the records its lines carried to due (ledgers get reversing entries; keys of a month closed again carry `-g{n}`, `PayrollInputs::generation()`), claim accruals are reversed, the payslips are deleted and kept on the append-only `payroll_reopenings` row with the totals and what was given back, attendance unlocks (`PayrollRuns::unlockAttendance()`), the run returns to draft (`reopen_count` + 1) and the period opens; later calculated months return to draft. The next close re-issues payslips numbered `…-R{n}`. Audited `PAYROLL_REOPENED` (`closed_month: true`), event `payroll.reopened`.

## 9a. The guided run (streamline S2)

`App\Filament\Pages\RunPayroll` (/admin/run-payroll, "Run payroll") is the one way into a pay month: pay month · attendance · pre-payroll checks · run payroll · review and approve · close payroll · publish payslips · pay, as a step rail. Every action on the run is `PayrollActions::forRun()` bound to the month's run, so the run page and the wizard behave the same. The payroll desk, control room, run list, Actions panel, command search, mobile bar, Home and My work open it.

- **Attendance first** (`payroll.run.attendance_first`, default on): the run waits until every day of the month is processed for everyone in it, nothing is processing, and — with attendance month close in use — the month is closed (`PayrollRunChecklist::attendance()`, from `AttendanceMonthDesk::overview()`).
- **Pre-payroll checklist** (`payroll.run.checklist_required`, default on): `PayrollRunChecklist::ITEMS` — new joiners, exits and people leaving, full and final settlements, salary uploads not imported, one-time inputs waiting for approval, salary revisions not in force (`CompensationOutput::pendingChanges()`), salary structure missing (**must clear**), CTC and wage checks, statutory details and rules, bank details, loans, claims, holds, declarations and proofs, leave encashment, and people missing from last month's closed payroll. Each item has a status — `PASS`, `WARNING`, `PENDING_APPROVAL` (every row waits for an approval), `BLOCKED` (must clear) or `NOT_APPLICABLE` (its readiness checks could not run) — with its module, count, rows and "as of" time (independent review, 2026-11-10, added transfers and moves, leave and unpaid days, arrears from earlier months and tax regime). Only warnings and pending approvals take a tick (`payroll_prerun_checks`: who, when and the rows seen; it lapses when a new row appears). `PayrollActions` refuses Calculate (and in the background) on any screen, and `PayrollRunCockpit::autoCalculate()` skips the month (audited with why), while `PayrollRunChecklist::blockers()` is not empty.
- **Fix from the check** (2026-12-27): every row opens what fixes it — assign a salary (one person, or everyone on the list), bank account, hold, shift schedule, attendance, approve or reject what waits — in a drawer on the page (`PayrollCheckFixes`, `FixesPayrollChecks`), each behind its own permission; the rest link to their screen.
- **Skip** (2026-12-27; `payroll.run.allow_skip`, default on): whoever may calculate payroll can skip any open check, all of them, or attendance, with a reason where the check blocks (`PayrollRunChecklist::skip()`; `payroll_prerun_checks.resolution` = `skipped`; audited; the approver sees it). A skip holds while everybody on the list was covered by it (`seen_rows`) and lapses when somebody new appears; a tick follows the same rule on what each row says, repeats counted. Attendance cannot be skipped while it is being processed.
- **Left out** (`payroll_runs.left_out`): skipping "Salary structure missing", or "Leave them out and go on" on a calculated run (`PayrollRuns::leaveOut()`), runs the month without those people. They get no payslip, and nothing pays them later by itself: pay it as an arrear. Recalculating pays anyone fixed since. A statutory rule that is not verified is nobody's own problem: it cannot be passed by leaving people out, and a month is never left with nobody to pay.
- **Several companies** (2026-12-27): "Several companies" on the same page runs, approves, closes and publishes the companies ticked (`PayrollRunBatch`, `RunsSeveralCompanies`), one company per request, so no queue worker is needed and one that stops does not stop the rest. Each company keeps its own run, checks, independent approver and verified rules. The bank file and Pay stay per company.
- **Review before approval**: `PayrollRunReview::summary()` — totals with the statutory ones, reimbursements and recoveries, joiners and leavers, exceptions, the change from the company's last closed month and the employees whose net pay moved 20 % and 1,000 or more (`VARIANCE_SHARE`, `VARIANCE_AMOUNT`).
- **Readiness** checks now take the month being run (`PayrollReadiness::evaluate(payMonth: [y, m])`), not the month holding today.
- **Readiness reads in batches** (remediation I.8, 2026-11-25): each employee's compensation (`CompensationOutput::forPayrollMany`) and statutory context (`StatutoryContexts::forMany`, `EstablishmentAssignments::resolveMany`) per batch of 500, people leaving inside the month per leaving day, and the component catalogue once per evaluation. The result is unchanged (the whole result's SHA-256 is identical on the old and new code); 10,000 employees went from about 146,000 queries to a few hundred (`tests/Feature/Payroll/ReadinessVolumeTest.php`: 100 employees in every run, larger sizes with `READINESS_VOLUME`).
- **Close, then publish** (decision ST-2): Close payroll is the old finalize. Payslips reach employees only once published (`PayslipPublishing::publish()`, `payroll.publish`, `payslips_published_at` on the run; `Payslip::published()` on every employee surface) — or as the month closes with `payroll.payslips.release` = `at_close`. Each published payslip fires `payroll.payslip_published`, which tells the employee (it used to be `payroll.payslip_generated`, at finalize). Months closed before 2026-11-05 count as published when they closed.
- **Full and final settlement and the month's run never both pay the final month**: `PayrollRuns::settledInFinalSettlement()` leaves out of the run a leaver whose approved or paid settlement carries that month's salary (listed by the checklist), and `FinalSettlements::approve()` refuses a settlement whose salary lines a payroll run closed after its calculation already paid.

### 9b. How the guided run looks and answers (2026-12-30)

- **Header** (`run-payroll/header`): company and month, net pay with the change on the month before, steps done, and the eight steps on one track.
- **Bar at the bottom** (`run-payroll/dock`): the one thing to do next, from `RunPayroll::nextUp()`. When something was recorded after the calculation it says "Calculate again"; the person who prepared the run is told somebody else has to approve it.
- **Calculating**: `PayrollRuns::calculate()` reports to `PayrollRunProgress` (the `file` cache store, so the count is visible while the calculation's transaction is open) and the page asks `payroll-runs.progress` for it. The count is display only; nothing reads it to decide anything.
- **Results** (`PayrollRunStory`): where the money goes, why net pay changed since the last closed month (new, left, paid more, paid less; the parts add up to the difference), cost by department, months before, every calculation with who ran it and the net, and the employees with filters, search and the breakdown.
- **Files** (`run-payroll/files`): the two report layouts as Excel and CSV, chosen columns, and once closed the bank file and the journal voucher.
- **Correcting and running again**: Add or correct is on the Run payroll step (`PayrollCorrections::GROUPS`: pay, days, deductions and holds). Approved and closed runs are reopened first, as in §7.
- **The page of one run** (`ViewPayrollRun`) has the same look: `RunCockpit` on top (header with the six cockpit steps, the chosen step's counters, Add or correct or Reopen, where the money goes), then the employees, the run's details, and `RunRecords` (why net pay changed, cost by department, step tables with CSV, activity, reminders). Both widgets take the run's `version` from the page, so they follow its actions; the money, change, totals and figures partials in `filament/payroll/run-*` are shared with Run payroll.
- Motion stops under `prefers-reduced-motion`. Styles are theme section AB (`.pos-run-*`); the scripts are `posPayrollRun` and `posCount` in `resources/js/humiq.js`, so a deployment needs the asset build.

## 10. Adjustments

`payroll_adjustments` with status (approved | pending), approver, source reference and reference period. With `payroll.adjustments.require_approval` on, new adjustments are pending until someone other than the creator approves (`PAYROLL_ADJUSTMENT_APPROVED`); every creation is audited (`PAYROLL_ADJUSTED`).

### 10a. Adding, correcting and downloading a run (2026-12-29)

- **Add or correct** (`filament/payroll/corrections`, on the run page and in Run payroll → Run payroll while the run is editable): `PayInputActions::add()` records pay, deductions, reimbursements, arrears, recoveries and loss-of-pay days for one or several people through `RunAdjustments`; the same per employee from the entries table; many at once with the month's sheet (`pay_adjustments` upload). A calculated or validated run returns to draft; an approved run is reopened first. `PayrollCorrections::links()` lists the screens where attendance, salary, statutory amounts, loans, advances, claims and holds are corrected, only those the person may open. `RunAdjustments::changedSince()` says when something was recorded after the calculation.
- **Report** (`PayrollReport`, `PayrollReportActions`): one row per employee. Ready layouts: *Attendance and salary* (every day of the pay period, day counts, bank account, every line) and *Salary breakup* (paid and LOP days, bank account, every line); or any columns, kept under a name in the person's `SavedViews`. CSV or Excel (account numbers stay text). Every line has its own column, so the columns add up to the entry's totals. Full account numbers need `finalize` on the run or `employee.sensitive.view`. Audited as `payroll_run_step`.
- **Breakdown** (`PayBreakdown`): the lines' stored basis in words; ids and checksums are not shown.

## 11. Reconciliation

`PayrollReconciliation::reconcile()` compares stored totals (employees, gross, deductions, net, employer cost, LOP days) to the sum of entries and entry-level net to the sum of lines. Stored on calculation and finalization; an unbalanced run cannot be finalized.

## 12. Payslips and security

Payslips are JSON snapshots (employee, company, period, days, earnings, deductions, employer contributions, net, bank masked) rendered in the panel; views and API reads are audited (`PAYSLIP_ACCESSED`). `PayslipPolicy`: own payslip, or `payroll.view` **and** organisation scope — a manager sees nothing through the reporting line alone. PDF files are *deferred* (no public storage is used).

## 13. Queues, scale, concurrency

`CalculatePayrollRun` (TenantAwareJob, ShouldBeUnique per run) calculates large runs off-request; the population is streamed with `lazyById(200)`. Run rows are locked for calculate/approve/finalize; `(payroll_run_id, employee_id)` and payslip-per-entry are unique; periods are unique per company and month. No scheduler finalizes payroll.

## 14. API

`/api/v1/payroll/`: periods, runs, runs/{id} (totals, rule versions, reconciliation), payslips, payslips/{number} (audited). Scope `payroll.read`; bank numbers are never returned. Employee self-service stays in the panel (API keys are not user identities).

## 15. Legal Entity / Establishment

Runs, periods, bank files and statutory profiles are per company (ADR-0001: Company = legal entity = establishment). Payroll calculation is safe under this model; statutory **filings** (ECR, ESI returns, PT returns, Form 16/24Q) are per establishment/TAN and are not built — they wait for ADR-0001.

## 16. Troubleshooting

| Symptom | Check |
|---|---|
| Run cannot be validated | Entries with blocking exceptions in the run page |
| Finalization says "recalculate" | Run calculated on an older engine version |
| Finalization says "do not reconcile" | Totals were changed outside calculation; recalculate |
| Finalization says rules are illustrative | Compliance rules need verification (production enforcement) |
| LOP seems wrong | `inputs.lop_by_date`: absent days (1), half days (0.5, none when the day also has half-day leave), half-day leave with the other half absent (0.5), and approved unpaid leave; payroll-2.5 onward (2.4 and earlier paid half days in full) |
| Salary revision refused | The date is inside a paid period; use a later date and an arrear |

## 17. Payslip designs (2026-11-27)

Owner: "4–5 payslip templates the client chooses from, as per its structure, or upload its own payslip".

- **Content vs design.** A payslip's figures are its immutable snapshot (`Payslips::generate`, which now also records the
  salary structure code, the company id and the currency). A design only lays the snapshot out, so changing the design
  re-prints every payslip — old ones too — without changing a figure. Pay items hidden from the payslip stay hidden.
- **Designs** (`PayslipDesigns::DESIGNS`, Blade views `resources/views/payslips/designs/*` on the
  `<x-payslip.page>` component — a component, not a layout, because the design gallery renders several in one request):
  Classic, Modern, Compact, Detailed (always with year to date, employer contributions and the tax summary) and
  Statement. Options: accent colour, title, footer, logo, days, bank, IDs, net in words, employer contributions, year to
  date (this employee's payslips of the same April–March year), income-tax summary.
- **Per salary structure**: `by_structure` maps a structure code to a design (e.g. workers on Compact); the rest get the
  organisation's design (`PayslipDesigns::designFor`).
- **The organisation's own Word layout**: uploaded on Payroll → Payslip designs (checked like Word letters:
  `DocxLetter::problem`, and every `{{ variable }}` must be a payslip variable — `PayslipWordTemplate::VARIABLES`); a
  starter file and a filled sample download from the same dialog. `{{ payslip.earnings }}`, `{{ payslip.deductions }}`,
  `{{ payslip.employer }}` on a line of their own become tables (`SalaryAnnexure` with its own headings). Payslips in
  that design download as filled Word files.
- **Settings** `payroll.payslip.design` (one audited tenant setting); page `PayslipDesignsPage` (payroll.manage; a
  wizard: Design with live thumbnails → Look and content with a full preview → Salary structures → Review).
- **Only payroll chooses** (owner, 2026-11-28: "let not the employee choose the payslip format"): the design page needs
  payroll.manage; employees always get the organisation's design (or their structure's).
- **Password-protected PDF** (owner, 2026-11-28): `PayslipPdf` renders the same page with **mPDF** (`mpdf/mpdf` ^8.3, the
  PDF-library decision) and locks it with 128-bit encryption (RC4; mPDF has no AES) — user password = the first four letters of the name in capitals +
  the last four characters of the PAN ("RAHU234F"; the employee code's last four with no PAN), printing allowed, a random
  owner password. `payroll.payslip.pdf_password` (default on, Setup → Payroll → Payslips) turns it off; My payslips tells
  employees the rule unless HR wrote its own help text. Route `payslips.pdf` (`PayslipPdfController`, same checks as the
  print page, audited with part `pdf`). The designs are built from tables with plain colours (no flexbox, grid, CSS
  variables) so the browser and the PDF look the same. The organisation's Word layout has no PDF (Word file, no password).
- **Printing**: `PayslipPrintController` (`/payslips/{id}/print`, signed 30-minute link, the session checks of protected
  downloads, the payslip as `PayslipResource` shows it to this person — payroll within scope, an employee their own
  once published — and its policy; audited as PAYSLIP_ACCESSED with the design). The browser prints it or saves it as a
  PDF. Buttons (Download PDF, Print): the payslip page, the payslip register, Employee 360 → Payslips and My payslips.

Tests: `tests/Feature/Payroll/PayslipDesignsTest.php`.

## 18. Whole rupees (2026-12-11)

Owner: every salary component is a whole rupee: 0 or more, never a fraction, never negative.
`Payroll\Support\WholeRupees` applies setting `payroll.whole_amounts` (Setup → Payroll → Payroll run, "Pay every salary
component in whole rupees"). It is on by default; off keeps amounts to the paisa, as before.

- **Breakup** (`StructureFormulas::preview`): each component is rounded half up as soon as its formula is worked
  out, before later formulas read it. The balancing component (special allowance, "rest of CTC") therefore takes up
  the rounding, and a breakup still comes to the monthly CTC within a rupee; the existing check flags differences of
  ₹1 or more only. The gratuity provision is a whole rupee too; employer PF and ESI already are under their rules.
  The LOP example in the formula guide rounds each prorated component.
- **Payroll run**: `PayrollCalculator` rounds each full-month component the same way, so payroll pays what the
  breakup shows. `PayrollComputation::addLine` rounds every line (components after proration, adjustments, arrears,
  statutory lines including TDS, employer contributions) and floors it at 0. Recoveries were already positive
  deductions. Gross, deductions and net pay are therefore whole. Per-component rounding (up to the rupee, nearest
  ten) still applies first.
- Adjustment records keep the amount typed in; the payslip line pays it rounded.
- **Gratuity inside CTC that flips.** In whole rupees a rupee more gross pay can add a rupee of gratuity that takes it
  back off (₹2.4 lakh: gross 18,449 ↔ 18,450, gratuity 444 ↔ 443). The preview keeps the higher gratuity, so the lower
  gross pay and the CTC never exceeded (as it already did for employer ESI), and reports the gratuity it took off, so
  payroll's balancing takes off the same. The website CTC calculator (`statutory-math.js` `settleCtc`) rounds the same
  way and settles the same flip; `CalculatorParityTest` holds it to the preview and payroll.

## 19. Salary payment reconciliation (2026-12-14)

- `PayrollPaymentLine` (`payroll_payment_lines`): one per employee with net pay above zero of a finalized run — net pay,
  pay mode, masked account plus a keyed hash (`PayrollPaymentLine::accountHash`), status `pending / paid / failed /
  returned / on_hold`, UTR, paid on, reason, attempt, history of earlier outcomes. Tenant-owned, scoped by employee,
  audited; amount, run and employee never change; deleted only when a closed month is reopened.
- `PayrollPayments`: lines made in `PayrollRuns::finalize` (same transaction) or on first open (`ensureLines`); outcomes
  one by one or in bulk (`record`), the bank response file (`readResponse` → `check` → `applyResponse`; the file's
  amount is never applied), re-issue of failed / returned payments (`reissue`, through `BankFile` with an employee
  list, attempt + 1). `markPaid` pays every pending line; the run is `paid` once every line is (`settle`).
- Permission `payroll.payments`; setting `payroll.payments.separate_duties` keeps the closer (`finalized_by`) away.
- Holds follow `SalaryHolds`; a payment on hold stays out of the bank file; `PayrollMonthReopen` refuses a month with
  any payment paid, failed or returned. Screens: run page **Payments** tab (`PaymentsRelationManager`), "N of M paid"
  on the run, the cockpit's Pay step and Run payroll; My payslips shows the employee's own payment status.
- Decisions D41–D47 in `docs/hcm-programme/decision-log.md`; tests in `tests/Feature/Payroll/PaymentReconciliationTest.php`.
