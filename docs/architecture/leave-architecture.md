# Leave Management — architecture

Phase 3 (27 September 2026). Describes what is implemented; items marked *deferred* are not built.

## 1. Flow

```
LeaveType (tenant-configurable)                   leave_types
Leave policy (policy engine, type "leave")        policies / policy_versions / assignment rules
  └─ per-type entitlement rows                    entitlements[] in the policy version settings
LeaveEligibility::check(employee, type, date)     → Eligibility{eligible, reason, rule}
LeaveAccrual (annual / monthly / quarterly, pro-rated) ─┐
LeaveAdjustments (adjust, opening, comp-off, encashment)├─► LeaveBalances::post()  → leave_ledger_entries (append-only)
Leaves (request / approve / reject / cancel …) ─────────┘                          → leave_balances (cached, recomputed)
Approved leave ─► AttendanceLeaveDayResolver (implements Attendance\Contracts\LeaveDayResolver) ─► Attendance engine
LeaveOutput ─► future Payroll (quantities only)
```

## 2. Leave types

`leave_types`: name, description, code, category (earned, casual, sick, … unpaid, comp_off), `unit` (days | hours), min/max per request, paid flag, half-day flag, encashable, `requires_document`, `requires_approval`, `cancellation_policy` (self | approval | not_allowed), gender applicability, colour, order, status, effective dates. Nothing is hard-coded by name; the provisioned set is only a starting configuration. **Hours:** a type with unit Hours takes hourly requests (§15).

## 3. Policies and versioning

Entitlements live on a leave policy of the platform policy engine (Phase 4): versioned, effective-dated, assigned by rules over company, location, department, designation, level, grade, employment type, category, work mode, lifecycle, gender, tenure. Per type: days per year, accrual frequency, `proration` (monthly | daily | none, with `prorate_on_join`), `eligible_after` (immediate | days | months | confirmation) + value, probation eligibility, optional `eligible_states`, carry-forward limit and expiry months, encashment, negative balance limit, half-day, minimum notice, maximum consecutive days, document threshold. Policy changes publish new versions; historical ledger entries are never touched, and accrual/requests use the version effective on their date. Policy-level: count weekly offs / holidays inside a span.

## 4. Eligibility

`LeaveEligibility` checks in order: type active and in effect → gender → a policy grants the type (unpaid types need none) → lifecycle state in `humiq.leave.eligible_states` (joined, probation, confirmed, active, on_leave, notice_period) or the entitlement's override → probation → service period / confirmation. Every refusal carries the reason; requests, the API and the UI all use it.

## 5. Periods, accrual, carry-forward, expiry

Leave year = tenant setting `leave.year_start_month` (calendar year when 1, financial year when 4, …). Accrual is idempotent per `accrual_key` (unique index): annual credit at period start (pro-rated for joiners by remaining months or remaining days), monthly/quarterly slices. Owner, 2026-12-18 (sick leave of 15 a year showed 18, then "show it 1.25 only"): a periodic slice is exact, to two decimals, and the year adds up to the entitlement (15 a year is 1.25 a month); the policy's "Round the yearly credit to" (half / whole days) applies only to a credit made once a year. Months already credited with each slice rounded (1.5 × 12 = 18) are put right once per leave year and type (`rounding-<slices>-<year>`, a negative `accrual` entry dated the run) only when every slice on file matches the old formula under the current policy; slices an opening balance replaced are left alone. Leave → Balances → History shows a row's policy rule and every ledger entry with the balance after it (`LeaveBalanceHistory`); what an opening balance replaced is listed apart.

**Opening balances as on a date** (`OpeningBalances`, owner, 2026-12-18: HR chooses what each person starts with when a company is onboarded; from the next month the policy credits). The balance given is what the employee has at the close of that day. It replaces everything already posted for the leave year up to that day, the policy's credit of that month, and every manual adjustment made before it whatever its date. The policy credits again from the first of the next month. The newest one given counts, whatever its date, so a wrong balance is put right by giving it again; leave and credits after the date, and adjustments made afterwards, count on top. Leave already approved for later days counts from the day it was approved, so it is not taken off again (the Review step names those people). Keys: `opening-<year>-on-<n>` and `opening-<year>-on-<n>-before` (the adjustment that takes back what was there). Both the replaced entries and that adjustment are left out of the balance's figures (`OpeningBalances::split`), so a reset to 0 shows Accrued 0, Adjusted 0. The older key `opening-<year>` (`LeaveAdjustments::opening`, start of the leave year) keeps its rule: credits from its own date on add to it.

Three ways in, one rule: **Leave → Balances → Set opening balances** (`OpeningBalanceAction`: Who, a grid of employees and leave types starting at 0, at today's balance or blank, Review; up to 200 people in the grid, above that one balance for everyone; `leave.adjust`), the **Opening leave balance upload**, and the New hire wizard's **Leave balance** step ("As per the leave policy" or "Set it here", as on the joining date when that is in this month or later, else today). Tests: `tests/Feature/Leave/SetOpeningBalancesTest.php`, `AccrualRoundingTest.php`.

Balances, approvals and encashments show up to two places (`LeaveType::figure`: 12, 1.25).

Year close (auto on the first run of a new period, or `--close-year`): carry forward up to the limit into the next period (`carry_forward`), lapse the rest (`lapse`). `expireCarryForward()` expires carried days not used within N months of the period start (`expiry`, consumed-first). The nightly `humiq:leave:accrue` (01:00, overlap-guarded, one server) runs accrual, year close and expiry per tenant inside one audit operation; ledger rows carry its `operation_id`.

## 6. Ledger and balances

`leave_ledger_entries` types: opening, accrual, comp_off_credit, adjustment, usage, reversal, carry_forward, lapse, expiry, encashment. Entries are append-only (model events + immutable builder refuse update/delete); corrections are compensating entries. `leave_balances` is a cache recomputed from the ledger on every post (opening + carry_forward, accrued, adjusted, used = −(usage+reversal), encashed, lapsed = −(lapse+expiry), closing, pending). `LeaveBalances::recompute()` rebuilds it at any time.

## 7. Requests, approval, cancellation

Statuses: pending → approved | rejected; pending → cancelled (withdrawn); approved → cancelled (reversed) or approved → cancel_requested → cancelled | approved. `approved` and `cancel_requested` count as taken leave; `pending`, `approved`, `cancel_requested` block overlapping dates. Types without `requires_approval` auto-approve. Approval uses the existing workflow bridge when a workflow is configured, otherwise the in-app action; policies decide who may approve (permission + organisation/relationship scope, never self).

## 8. Concurrency

Every balance-changing operation (request, approve, reject, cancel, adjust, accrual, year close, expiry) runs in a transaction that first locks the employee row (`LeaveBalances::lockEmployee`). Requests re-check overlap and balance under the lock (pending requests reserve balance); approval re-reads the request (double decisions refused) and re-checks the committed balance. The accrual unique key and the API idempotency key are enforced by database indexes.

## 9. Attendance integration

Attendance calls only `LeaveDayResolver::approvedLeaveOn()`; the Leave-side `AttendanceLeaveDayResolver` returns the request id, session (full / first_half / second_half), paid flag and type code for approved (or cancel-requested) leave. Pending and rejected leave are invisible to attendance. Approval and cancellation reprocess past attendance days; Leave never writes punches and never computes worked/late/overtime minutes.

## 10. Payroll-ready contract

`LeaveOutput::forEmployee(employee, from, to)` → per type: is_paid, approved_days, paid_days, unpaid_days, reversed_days (approved then cancelled). No amounts.

## 11. Security

`LeaveRequestPolicy`: view = `leave.view` + scope, or own; approve = `leave.approve` + scope, never own; cancel = `leave.manage` + scope, or own with `leave.apply`. Leave requests, balances and ledger entries carry the access scope; the transactions register and the request register show only own rows without `leave.view`; the leave calendar never shows reasons; the API binds the tenant from the key, returns reasons only on single reads, and 404s other tenants' ids.

## 12. API (`/api/v1/leave/…`)

Read (`leave.read`): types, balances, transactions, requests, requests/{id}, calendar. Write (`leave.write`): POST requests (honours `Idempotency-Key`), POST requests/{id}/cancel (idempotent).

## 13. Troubleshooting and configuration

| Symptom | Check |
|---|---|
| "No leave policy grants …" | A published leave policy with an assignment rule matching the employee and an entitlement row for the type |
| "available from …" | `eligible_after` / value on the entitlement; the employee's joining or confirmation date |
| Balance differs from expectations | Transactions register for the employee/type/period; `recompute()` rebuilds the cache |
| Approval says insufficient balance | Another approval or adjustment used the committed balance meanwhile |
| Attendance still shows absent | Leave must be approved; past days are reprocessed on approval; future days when they are processed |

Configure: leave types → leave policy (entitlements) → assignment rules → `leave.year_start_month` → holiday calendars and schedules (for day counting) → notification rules for `leave.*` events.

## 14. Deferred

Sandwich / prefix-suffix rules (today: count or exclude weekly offs and holidays inside a span); leave import of opening balances from files (the `opening()` service exists); encashment amounts (Payroll); statutory leave law; team calendar grid view (a scoped list is provided).

## 15. Hourly leave (2026-12-14)

- A leave type with unit **Hours** takes one date per request, with a start and end time or hours alone
  (`Leaves::hourlyDay`). The request's single `dates` entry has session `hours`, `days` = hours (two places) and
  `minutes`; `from_session` / `to_session` are `hours` (`LeaveRequest::HOURS`, `isHourly`, `quantityLabel`).
- The span lies inside the employee's shift that day (the working half on a half-day holiday); fixed unpaid breaks
  inside it are not debited; quantities are quarter hours. A weekly off, holiday or day without a shift is refused.
- Balances, accrual, ledger and policy figures of an hourly type are hours (the `days` columns hold hours for it); the
  type's minimum / maximum per request and the policy's per-month / per-year maxima are hours. Consecutive-day,
  document-after-N-days and present-day rules stay with day leave; hourly types cannot be encashed.
- Overlaps (`Leaves::assertNoOverlap`): hourly leave refuses any leave day on its date and the reverse; two hourly
  leaves, or hourly and short leave, clash only where their times meet (hours without times meet everything).
- Attendance (`AttendanceLeaveDayResolver::hourlyLeaveOn`, `AttendanceProcessor`): approved hourly leave excuses its
  minutes from lateness first, then early leaving, like short leave; paid hourly leave lowers the full-day
  requirement; the shift's late / early absence criteria are not applied that day; it is never a leave day.
- Payroll: paid hourly leave never costs pay; unpaid hourly leave is never a loss-of-pay day by itself
  (`LeaveOutput::unpaidDays` skips it) and is recorded as `attendance.unpaid_leave_minutes` in the payroll inputs.
- Screens show hourly quantities and balances with "h"; day totals across types leave hourly leave out.
- Decisions D36–D40 (`docs/hcm-programme/decision-log.md`); tests `tests/Feature/Leave/HourlyLeaveTest.php`.
