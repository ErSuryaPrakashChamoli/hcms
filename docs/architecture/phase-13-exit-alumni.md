# Phase 13 — Exit and Alumni

Blueprint §40, §59–§62, §121 Phase 13. Built 2026-09-27.

## What exists

**Exit management (`App\Domain\Exit`)**

| Model | Purpose |
|---|---|
| `ExitCase` | `EXIT-YYYY-NNNNN`; type (resignation, termination, retirement, contract expiry, absconding, death, mutual, other), reason, resignation / decision date, notice days, last working day, manager, knowledge-transfer target, rehire eligibility. `initiated → notice → clearance → settlement → completed`, or `withdrawn` / `cancelled`. |
| `ExitClearance` | Five stages from config (manager, IT, finance, asset, HR) with owner user or role, a checklist, remarks, a recoverable amount and cleared-by. The asset stage's checklist is generated from `Assets::clearanceFor`. |
| `ExitInterview` | Reason, 1–5 ratings on seven dimensions, would recommend / rejoin, free text; `source` = `employee` or `hr_inferred`. |
| `FinalSettlement` + `FinalSettlementLine` | `draft → calculated → approved → paid`; every line has a type, code, amount, basis and source (`auto` or `manual`). |

`Exits` service: `initiate` (validates, builds clearances, moves the employee to `notice_period`, stamps the planned `exit_date`, starts clearance immediately for immediate types or when inside the lead window), `resign` (self-service; last day capped at the notice period), `startClearance` (notifies each owner), `clearStage` (asset stage refuses while assets remain in custody unless a recoverable amount is recorded; last stage flips the case to `settlement` and creates the draft settlement), `blockStage`, `markNotApplicable`, `withdraw` (resignations only; employee back to `active`), `complete` (all stages cleared, settlement approved unless explicitly skipped; employee `exited` on the last working day; login suspended), `createAlumni` (employee `alumni`, profile created, login re-enabled with only the Alumni role), `tick` (daily auto-start of clearance).

`FinalSettlements`: `calculate` runs the last month through the payroll calculator (so proration by exit date, LOP and statutory deductions match a normal run; skipped when that month is already finalized), adds leave encashment for encashable paid types (balance × per-day on basic or gross per `exit.encashment_basis`), notice shortfall recovery for resignations (`exit.notice_recovery`), asset recovery from clearances; manual lines survive recalculation. `approve` freezes lines and posts encashment to the leave ledger; `markPaid` records the reference.

`ExitInterviews`: `submit` (employee or HR), `analytics` (reasons split by source, average ratings from employee answers only, would-recommend / rejoin percentages).

**Letter factory (`App\Domain\Letters`)** — `LetterTemplate` (type, subject and markdown body with `{{ employee.name }}`-style variables, approval flag, auto-versioned on content change), `Letter` (`LTR-YYYY-NNNNN`, rendered subject and body frozen at generation with the context snapshot, `draft → pending_approval → approved → issued`, or `rejected`, linked source such as the exit case or alumni request). `Letters` service: `context`, `generate`, `approve`, `reject`, `issue` (stores an HTML document under the employee's documents with a `LETTER_<TYPE>` document type and notifies them), `html`. Nine starter templates per tenant. **2026-10-22:** rich-text and uploaded Word templates, the variables catalogue and guide, the salary annexure and signing authorities: see `letters.md`.

**Alumni (`App\Domain\Alumni`)** — `AlumniProfile` (contact, last role, dates, rehire eligibility, portal flag, consent), `AlumniRequest` (`ALR-YYYY-NNNNN`; experience / relieving letter, employment verification, salary certificate, payslip copy, Form 16, reference, other; `submitted → verified → approved → generated → delivered`, or `rejected`). `Alumni` service: `request`, `verify`, `approve` (generates and issues the mapped letter automatically), `deliver`, `reject`.

**Events** — `ExitEvent` (`exit.*`, `letter.*`, `alumni.*`) with recipient user ids; bridged to notification rules with in-app fallback. `exit.initiated`, `letter.requested` and `alumni.request.created` are workflow trigger events.

**Automation** — `humiq:exit:tick` daily at 04:00.

## Admin UI

- **Exit**: Exit cases (HR sees all; employees "My exit"; managers and clearance owners the cases they act on) with actions initiate, start clearance, exit interview, generate letter, withdraw, complete, create alumni; tabs Clearance (clear with checklist and recoverable amount, block, reopen, not applicable), Full & final (start, breakdown modal, calculate, add line, approve, mark paid), Letters. Exit insights page.
- **Letters**: Templates; Letters (generate, approve, reject, issue, download HTML). Employees see "My letters" (issued only).
- **Alumni**: Alumni directory with profile view and the Requests tab (verify, approve & generate, deliver, reject, open letter). Alumni users get the **Alumni portal** under "Me" (profile, documents, payslips, request form).
- My Day gains a **Resign** quick action. The People Control Centre shows exits in progress and those leaving this week.

**Permissions** — `exit.view|manage|clear|settle|interview|resign`, `letter.view|manage|issue`, `alumni.view|manage|portal`. New system role template **Alumni** (`alumni.portal`, `payroll.payslip`). Employee gains `exit.resign`; Manager gains `exit.clear` and `exit.resign`.

**Settings** — `exit.notice_days` (30), `exit.clearance_lead_days` (7), `exit.encashment_basis` (`basic` | `gross`), `exit.notice_recovery` (true), `exit.it_clearance_role` (`asset-admin`) / `exit.finance_clearance_role` (`payroll-admin`) / `exit.hr_clearance_role` (`tenant-hr-admin`) as role slugs.

## Notice buy-out, waiver and asset charges (2026-12)

- **Notice decisions** (`ExitNoticeDecision`, `END-NNNNNN`, table `exit_notice_decisions`; service `NoticeDecisions`). HR with `exit.manage` (in scope, never on their own exit) records a **buy-out** (employee pays the shortfall; only when the exit policy on the last day has `notice_buyout_allowed`) or a **waiver** with a reason, from the case's "Notice buy-out / waiver" action. Resignations with a shortfall only (`NoticeShortfall`); refused once the settlement is approved. One live decision per case (`open_key`); a new one replaces the old; cancel needs a reason. Withdrawal closes it.
- Setting `exit.notice_decision.requires_approval` (off): the decision waits in the Approval Center (`ExitApprovalSource` kind `notice_decision`); someone other than the recorder approves or rejects (reason required).
- F&F: a waiver removes the notice recovery line; a buy-out adds `NOTICE_BUYOUT` (whole rupees) through the same shortfall rules — the built-in rule or the exit-policy rule (`NoticeRecoverySettlementSource`) — even when `exit.notice_recovery` is off. Approving the settlement refuses while a decision waits or when the decision changed after calculation. The relieving review shows "Bought out" / "Waived".
- **Asset charges** (`AssetLiability`, `ACH-NNNNNN`, table `asset_liabilities`; service `AssetLiabilities`; permission `asset.liability`, granted to Asset admin and HR admin through `asset.*` and to HR manager). Marking an assigned asset lost opens a charge "to assess" for its holder (defect fix, always on); HR records a lost/damaged charge with an amount, reason and optional evidence (FileSafety-checked, `documents` disk, signed download `asset-liability`), assesses, marks it recovered with a payment reference, or waives it with a reason. Finding the asset waives a loss charge. History stays on the asset (Charges tab) and on the exit case (Asset charges tab).
- While a charge is to assess or to recover, the exit's asset clearance cannot be cleared or set not applicable and the exit cannot complete. Each charge to recover becomes an `ASSET_LIABILITY` deduction (amount as assessed); approving the settlement refuses charges still to assess or lines that no longer match, and marks the carried charges recovered through the settlement.
- **F&F statement**: letter type `fnf_statement`, generated from an approved or paid settlement ("F&F statement" on the Full & final tab; `SettlementStatements`, needs `letter.issue` and exit scope). Starter template `FNF_STATEMENT` (approval on) is made on first use when the tenant has no template of that type. `Letters::generate` fills `settlement.*` (statement table `{{ settlement.statement }}`, totals, net, dates, payment reference) whenever the source is a settlement, so "generate again" prints the same figures; an `fnf_statement` template without a settlement is refused. One unissued statement at a time; a new one after payment supersedes the issued one.
- Events `exit.notice_decision_requested|recorded|rejected`, `asset.liability_recorded|waived`. Tests: `tests/Feature/Exit/NoticeBuyoutTest.php`, `tests/Feature/Assets/AssetLiabilityTest.php`, `tests/Feature/Exit/FnfStatementTest.php`.

## Alumni feedback (2026-12)

- Alumni portal → **Give feedback** (`AlumniFeedbacks`): an overall rating 1–5, the questions of the active feedback
  template of process `alumni` (Forms & templates → Feedback templates; the newest if several; questions copied onto the
  answer) and an optional comment (2,000 characters). Only the alumnus, for their own profile. Settings
  `alumni.feedback.enabled` (off) and `alumni.feedback.every_days` (365; 0 = once). Table `alumni_feedback`
  (migration `2027_02_28_100003`); the audit records the rating masked, never the comment or answers.
- **Alumni → Alumni feedback** (`AlumniFeedbackResults`, permission `alumni.feedback`, HR admin and HR manager through
  `alumni.*`; `AlumniFeedbackAnalytics`): one ended calendar quarter at a time (no differencing between views), nothing
  under `engagement.analytics_min_group` answers (also per question), comments and free text only from
  `engagement.text_min_group`, sorted, without names or dates; inside the viewer's access scope.
- Tests: `tests/Feature/Alumni/AlumniFeedbackTest.php`.

## Conventions

- The planned last working day is written to `employees.exit_date` at initiation so payroll prorates the final month; withdrawal clears it. The lifecycle engine stamps it again on completion.
- Completing an exit suspends the login; creating the alumni profile re-enables it with only the Alumni role, so the same person and user record carry through (§62 "exit is not the end of the relationship").
- Letters are HTML documents; PDF rendering is not installed (no PDF library in the project) and is listed as a gap.
- Tests: `tests/Feature/Exit/ExitTest.php`, `tests/Feature/Admin/ExitPagesRenderTest.php`.

## Known gaps / deferred

- PDF generation and e-signature for letters; branding beyond the company name in the HTML header.
- Gratuity in the settlement (the compliance rule exists; years-of-service calculation and eligibility are not wired).
- Exit checklists are global per tenant; per-department or per-role checklists are not configurable yet.
- Alumni public employment-verification links for third parties are not built; verification happens through requests.
