# Attendance & Workforce Time — architecture

Frozen in Phase 2 (27 September 2026). Describes what is implemented; planned items are marked *deferred*. Contract references point at `humiq-architecture-contract.md`.

## 1. Pipeline

```
Attendance source (device adapter · API · web · mobile · manual · import)
  └─ PunchIngestion::record()            raw punch, fingerprint-unique per tenant, never rewritten
Monthly attendance upload (no device)
  └─ attendance_marks                    one day code per employee and date (bulk-uploads.md)
       └─ ProcessAttendanceDay (queued, TenantAwareJob)    work date chosen by punch window
            └─ AttendanceProcessor::process()
                 ├─ ShiftResolver         schedule assignment / rule → shift for the date (effective-dated)
                 ├─ AttendanceTimezone    location tz → shift tz → app tz
                 ├─ HolidayResolver       calendar by rule
                 ├─ PolicyResolver        attendance + overtime policy versions effective on the date
                 ├─ LeaveDayResolver      contract implemented by the Leave domain
                 ├─ approved regularisations (override IN/OUT, WFH / on duty / field duty)
                 ├─ attendance mark from a monthly upload (status; full-day leave still wins)
                 └─ AttendanceRecord      status, times, minutes, exceptions, overtime, basis, version
                      ├─ exceptions → Exception Centre, notifications, workflows
                      ├─ regularisation → approval → recalculation (snapshots kept)
                      ├─ overtime review → approved quantity
                      └─ AttendanceOutput → payroll-ready quantities
```

Vendor neutrality: devices are `attendance_devices` rows with an `adapter` key (`generic`, `essl`, `easytime`); adapters implement `BiometricAdapter::normalise()` and return employee code, timestamp, direction, external id. The domain never references a vendor.

### EasyTime Pro (HumIQ reads the database) — 2026-12-22

ZKTeco EasyTime Pro keeps punches in SQL Server (`iclock_transaction`; devices in `iclock_terminal`). Instead of the device pushing, HumIQ reads them: `EasyTimeSync` (service), `humiq:attendance:easytime-sync` (every five minutes), Devices → Check / Read now.

| Piece | What it does |
|---|---|
| Connection | `config/database.php` `easytime` (`DB_EASYTIME_*`; `DB_EASYTIME_TIMEOUT`, default 10 s). PHP needs `pdo_sqlsrv` or FreeTDS `pdo_dblib` (`php8.5-sybase`; Laravel uses it when `pdo_sqlsrv` is absent). `db:show` does not work on dblib (no server version); test with a `select`. |
| Who may read | The organisation Markedge switches EasyTime on for: platform-controlled feature `attendance.easytime`, Platform → Tenants → **EasyTime** (operator + reason, both audit trails). One organisation at a time (the database belongs to one client): switching on a second one is refused until it is off for the first (`EasyTimeSync::switchFor`). The adapter is offered on Devices only there; one EasyTime device per organisation. |
| What is read | Rows in id order from the device's **Read punches from** date (blank = first day of the month of the first read), optionally only some EasyTime devices (serial numbers). `attendance_devices.sync_state.cursor` is the last row read, so a row a device uploads late is still read. Changing the date or the devices reads again from the start; what is there already is a duplicate. |
| Time | `punch_time` is the device's local time; the offset comes from `iclock_terminal.terminal_tz` (minutes; 330 = +05:30), else the SQL Server's own. It is stored per punch as `source_timezone`. |
| Direction | `punch_state` 0/3/4 in, 1/2/5 out, 255 (no state key) auto. |
| Identity | `external_id` = `{row id}@{punch time}`; the device + external id index makes a second read a duplicate. |
| Matched later | A punch kept as failed for an unknown code becomes the employee's once the code is known (employee code or device user id), on the next read (`rematch`; looked at only when an employee was added or changed since `sync_state.matched_at`). |
| Who pressed it | A read runs inside `AccessScope::withoutScoping()`, as a device push does: Read now by a scoped HR user still matches every employee. |
| Processing | Punches go through `PunchIngestion::ingest` inside `deferProcessing()`: each employee's days (punch date and the day before) are worked out once per read through `AttendanceSheetImports::recalculate` (queue worker, or this process when none runs), not a job per punch. |
| Limits | 500 rows a batch; a scheduled run reads at most `HUMIQ_EASYTIME_MAX_ROWS` (5,000; 0 = all), Read now 2,000. |
| State | `sync_state`: cursor, from, ran_at, read/added/duplicates/unknown, unknown codes (50), more, error. Not fillable, not audited. A read that finds nothing does not touch `last_seen_at`, so the silence alert still works. |

**Attendance → EasyTime** (`EasyTimeRecords` page, `EasyTimeBrowser` service): EasyTime's own records, read-only, for whoever has `attendance.manage` where EasyTime is switched on. Punches (today by default; date, device, code or name) with what HumIQ made of each row (Added + employee, Unknown code, Refused, Excluded, Not read yet), employees with the HumIQ employee each code belongs to and their last punch, and the devices (serial, IP, last heard, people). Built on Filament custom-data tables (no Eloquent model on the foreign database); no passwords, identity or phone numbers are read. Linked from the Time office desk.

Unknown codes are kept as failed punches (retry after setting the employee code or device user id). The server running HumIQ must reach the EasyTime SQL Server on its port; a HumIQ hosted outside the client's network needs a VPN or tunnel, or a sync agent that pushes the same rows (`{"rows": [...]}`) to `POST /api/v1/attendance/devices/{code}/punches` of an `easytime` device.

## 2. Raw punches (`attendance_punches`)

| Column | Meaning |
|---|---|
| employee_id (nullable) | resolved employee; null when the code was unknown (the punch is kept as `failed`) |
| punched_at | stored in the application timezone (UTC in production) |
| source / source_type | legacy source label / canonical type: biometric_device, mobile, web, api, manual, import |
| source_timezone | the zone a wall-clock time was read in: the one the source gave (a time zone or an offset such as `+05:30`), else the employee's attendance clock; null when the time carried its own offset or came as a moment (web, app) |
| attendance_device_id, external_id | device registry and the device's punch id |
| fingerprint | sha256(tenant + device:external_id) or sha256(tenant + employee/code + minute + direction); **unique per tenant** |
| payload | what the source sent (only visible with `attendance.manage`) |
| received_at, processing_status, processing_error, processed_at | lifecycle: received → normalized → processed / failed / ignored |
| correlation_id | request id or import/API correlation |

Attendance clock (2026-12-22, `AttendanceTimezone`): each employee's day is worked out on the zone of their work location effective that day, else the shift's, the company's, the organisation's (tenant `timezone`, Asia/Kolkata by default), and only then the application's UTC. Every typed or uploaded time ("2026-12-22 09:30") — manual punches, punch uploads, regularisations, the API's `punched_at` / `requested_in` without an offset — is read on that clock by `AttendanceTimezone::moment()`; a time with its own offset (`…Z`, `…+05:30`) is kept as it is, and the API's `timezone` field wins when given. The work date of a punch is its date on that clock (`local()`), and "today" for My day and Home is the employee's today (`today()`). Pickers for attendance times are pinned to the application zone so they pass the wall-clock text through unchanged. Displays use the record's `timezone`, the regularisation's `clockZone()` (its kept `source_timezone`) and the punch's `clockTime()`. Before this, a typed "09:30" was kept as 09:30 UTC and days with no location zone were worked out on UTC; migration `2027_03_25_100001` (`AttendanceClockRepair`) read those again once — manual, import and offset-less biometric punches and regularisation times — and worked out the open days again; locked and closed-month days were left as they were.

Idempotency: the pre-check plus the unique index make retries safe for devices, API, queue retries and imports; a lost race throws `UniqueConstraintViolationException`, which ingestion treats as a duplicate. Punches are never updated except for their processing state. `PunchIngestion::retry()` re-resolves a failed punch from its payload.

## 3. Shifts, breaks, schedules, weekly offs, holidays

- `shifts`: fixed or flexible; `start_time`/`end_time` with `crosses_midnight`; `timezone` (optional); grace in/out; full/half-day minutes; overtime eligibility and minimum; effective dates. `Shift::startsAt($date, $tz)` / `endsAt()` compute the scheduled instants in the business timezone and return application-timezone instants.
- `shift_breaks`: named breaks with duration and paid/unpaid; `Shift::unpaidBreakMinutes()` sums unpaid breaks, falling back to the single `break_minutes` when none are configured.
- `work_schedules`: one or more weekly patterns (`[['mon' => shiftId|null, …], …]`); multi-week patterns rotate from the assignment anchor, which expresses second/fourth-Saturday and rotating weekly offs; `null` = weekly off.
- `work_schedule_assignments` (per employee, effective-dated) and `work_schedule_rules` (organisation conditions, priority) resolve the schedule for a date; `holiday_calendars` + rules resolve holidays. Leave is consulted through `LeaveDayResolver`.
- Holiday library (`HolidayLibrary`): platform configuration, no `tenant_id`. Operators upload a CSV per country and year on **Platform → Holiday library** (`date,name,type,half_day,region_code`; an older file's `region_name` column is accepted and ignored). Any ISO 3166-1 country works (`App\Support\Geography\Countries`, from ICU via ext-intl). A blank region is the national list. A region code must be active on the country's region list, with or without the country prefix (`US-CA` = `CA`), and the region's name comes from that list. Dates are `YYYY-MM-DD`, `YYYY/MM/DD`, or with an English month word, day or month first (`26 Jan 2027`, `Jan 26, 2027`); never ambiguous `01/05/2027`. Types are `public` (or national, statutory, gazetted, bank, federal) and `optional` (or restricted, floating). The upload dialog shows this format column by column with a sample file, built from `HolidayLibrary::FORMAT` and `templateCsv()`, and offers the template download. Each region becomes a `holiday_library_lists` row (country, region `*` = national, year) with its `holiday_library_entries`. One invalid row refuses the whole file. Uploads land as draft and replace that region's list (entries for unchanged dates keep their ids); tenants see only published lists. Publish → withdraw → delete; a published list must be withdrawn before deletion. Audited explicitly on the platform chain.
- Region list (`country_regions`, `CountryRegions`; platform configuration, no `tenant_id`): every country's regions, pre-filled by migration with the 3,590 top-level ISO 3166-2 subdivisions of 200 countries from `database/data/countries/regions.php` (generated from Debian iso-codes 4.20.1, LGPL-2.1-or-later; first level only, so the UK has its four nations; bracketed alternates dropped; Indian names without transliteration marks). Codes carry no country prefix and never change. Operators manage it on **Platform → Regions**: add a region, rename it (the name follows into its holiday lists), retire or restore it (a retired region cannot be used in new uploads; its lists stay), and add any standard regions the list lacks (`syncStandard`, which never renames, restores or removes). Audited explicitly on the platform chain. `CountryRegions::match()` maps free text to a region by code, prefixed code or name, ignoring case and accents. Locations' state code field suggests the codes of the location's country. Note: the bundled ISO data codes Telangana `TS`, while `humiq.compliance.states` uses `TG`; locations match by name either way.
- Tenants adopt from published lists with **Holiday calendars → Create from holiday library**, or **Add from holiday library** on a calendar's holidays tab: country → year → region (the national holidays plus the region's), then tick the holidays the organisation observes (public ones start ticked). The picker starts on the tenant's company country, and on the region its active locations in that country are in when they are all in one region; each region names the tenant's locations in it (`HolidayLibrary::locationRegions`). `HolidayLibrary::adopt` copies them into the tenant's `holidays` with `holiday_library_entry_id` (null on delete), skips dates the calendar already has, refuses entries of unpublished lists, and requires `attendance.manage` on the calendar. Copies are the tenant's: later uploads, withdrawals or deletions never change a tenant calendar. Every holiday in a calendar, optional ones included, is a day off for everyone the calendar applies to (no per-employee choice of restricted holidays yet).
- Deferred: split shifts, daily overrides/rosters, compressed weeks (the pattern model supports them additively).

## 4. Calculation engine (`AttendanceProcessor`, engine version `2.0`)

Deterministic and transactional (row lock on the record). Steps: resolve shift/timezone/holiday/policies/regularisations/leave → punch window (shift ± `attendance.punch_window_hours`, or the local calendar day for flexible/no shift) → first IN / last OUT (`resolveInOut`: directed punches win, earliest IN, latest OUT; single punch, only-OUT, only-IN and reversed sequences raise `missing_in`, `missing_out`, `invalid_sequence` and mark the day `incomplete`) → regularisation overrides → late/early with grace → worked = span − unpaid breaks → status → overtime → record.

Status precedence: approved full-day leave, then an `attendance_marks` row for the day (a monthly upload: its status, or for `working` present on a working day and the schedule's weekly off or holiday otherwise; a mark split into halves uses only the half not on leave on a half-day-leave day; no punch exceptions, lateness or overtime; recorded as `attendance_mark_id` in the basis), then punches and regularisations. Half-day leave turns an absent result into leave either way.

Statuses: present, half_day, absent, incomplete (missing punch), weekly_off, holiday, leave, unpaid_leave, wfh, on_duty, field_duty. Exceptions: missed_punch, missing_in, missing_out, invalid_sequence, late, early_leave, short_hours, absent, no_shift, holiday_work, overtime. Regularisation-pending and regularised are derived (`is_regularised`, pending requests).

Each record stores `scheduled_start/end/minutes`, `break_minutes`, `timezone`, `calculation_version` and `calculation_basis` (schedule, shift, policy version ids, holiday, grace, breaks, thresholds, punch ids, regularisation ids, leave request, window), so any day can be explained and reproduced. Historical days use the assignment/shift/policy versions effective on that date; changing a shift's grace today does change a *reprocessed* old day — the basis shows which values were used, and reprocessing is an explicit action.

Overtime: eligible when the shift or an overtime policy says so; minutes beyond the full day (beyond zero on holidays/weekly offs) above the minimum; policy rounding (`rounding_minutes`) and daily cap (`max_daily_minutes`); `overtime_status` none → pending (approval required) → approved / rejected; a review survives reprocessing while the calculated quantity is unchanged.

## 5. Regularisation lifecycle

`Regularisations::request()` (policy window, one pending per day, locked days refused) → pending → `approve()` (row lock; stores `original_snapshot`, recalculates, stores `resulting_snapshot`) / `reject()` / `cancel()` by the requester. Types: missed_punch, late, early_leave, wfh, on_duty, field_duty, absent. Audit actions `REGULARISATION_REQUESTED/APPROVED/REJECTED`; events `attendance.regularisation_requested/approved/rejected/cancelled`. Raw punches are never edited.

## 6. Overtime boundary

Attendance produces `overtime_minutes` and the reviewed `overtime_approved_minutes` (+ status, note, reviewer, time). Audit `OVERTIME_APPROVED/REJECTED`; events `attendance.overtime_approved/rejected`. No rates, wages or earnings exist in the domain (architecture test).

## 7. Payroll-ready contract

`AttendanceOutput::forEmployee(employee, from, to)` → `AttendanceDay` objects: status, scheduled/worked/break/late/early minutes, overtime and approved overtime minutes with status, paid-day and half-day flags, regularised/locked flags, calculation version, adjustments (leave request, half-day leave, holiday). `summary()` aggregates paid days, absences, minutes, unprocessed days. Payroll locks days (`is_locked`) when a run is finalised; locked days are not recalculated.

## 8. Leave-ready contract

`App\Domain\Attendance\Contracts\LeaveDayResolver::approvedLeaveOn(employee, date): ?LeaveDay` (request id, session full/first_half/second_half, paid flag, type code), and `approvedLeaveBetween(employee, from, to)` for a range in one read (date => LeaveDay; the monthly attendance upload). The Leave domain binds `AttendanceLeaveDayResolver`; Attendance never reads balances or approvals directly. Leave is recorded only by leave requests: approving or cancelling one recalculates its days, and a monthly upload has no leave code.

## 9. Security model

Tenant scope on every table; `ScopedByEmployee` on punches, records, regularisations and schedule assignments; `AttendanceRecordPolicy` checks permission **and** `AccessScopes::allows()` (organisation + relationship scope) for view/update/approve/regularise, and self-access for employees; the records and regularisations resources restrict employees without `attendance.view` to their own rows server-side; the API binds the tenant from the key and never returns payloads; payload column is visible only with `attendance.manage`; punch imports need `attendance.manage` + `employee.import` and use the private disk.

## 10. Queue and scheduler

`ProcessAttendanceDay` implements `TenantAwareJob` with `BindTenantContext`; it is dispatched per affected work date on every accepted punch (`attendance.process_on_punch` setting) and by retries; a failure marks the day's punches `failed` with the error. `humiq:attendance:process` (02:00, overlap-guarded, one server) recalculates the previous day for every employed employee per tenant.

## 11. Troubleshooting

| Symptom | Check |
|---|---|
| Day shows `incomplete` | Punches register: direction and window; a lone or only-OUT punch; regularise or add the missing punch |
| Punch `failed` with unknown code | Employee code in the device; retry after fixing the employee |
| Late minutes look wrong by hours | The attendance clock (location → shift → company → organisation zone) vs the device's (`source_timezone`); the record's `timezone` and `calculation_basis.window` |
| Overnight shift punches land on the wrong day | Shift `crosses_midnight`; the window is start−4h … end+4h |
| Duplicate punches on repeated sync | Not possible for same device+external id; same-minute duplicates are dropped |
| Nothing recalculates after a punch | Queue worker not running (`docs/operations/queue-and-scheduler.md`) |
| Record cannot be changed | `is_locked` by a finalised payroll run |

## 12. Configuration guide

Shifts (timezone, breaks, grace, thresholds, overtime) → work schedules (patterns, weekly offs) → assignments or rules → holiday calendars → attendance policy (grace, regularisation window, approval) and overtime policy (minimum, rounding, daily cap, weekly cap, approval) → devices (adapter, timezone in settings) → settings `attendance.punch_window_hours`, `attendance.process_on_punch`, `attendance.regularisation.window_days`.

## 13. My attendance (employee self-service on the attendance calendar)

`AttendanceCalendar` (Attendance → "My attendance" for people without `attendance.view`, "Attendance calendar" for HR) is the employee's attendance page and the landing of the Time & leave area for anyone who cannot open the time-office desk; Home's hero links to it for the employee lens. On one's **own** month each day opens the day panel (`day` action, slide-over; `AttendanceCalendar::dayPanel()`): the day's status, times, late / early minutes, its leave requests and regularisations (any status), and two footer buttons that replace the panel with a form for that date — **Regularise** (`regularise`; `Regularisations::request`) on a past day missing something (absent, missed punch, half day not taken as leave, late, left early, or not processed) when no request for it is pending or approved and the day is inside `Regularisations::window()` (the policy's regularisation window as `request()` applies it; null = not allowed), and **Apply leave** (`applyLeave`; `LeaveActions::applyForm` / `apply`, starting on that day) on a working day without active leave while paid leave is left. A note says why an option is missing. On one's own month both actions resolve the viewer's own employee from `user_id` (never the `employee` URL parameter). Days carry chips for pending leave / regularisations and approved leave not yet processed.

**HR / admin view of anyone.** A viewer with `attendance.view` searches an employee in scope (by employee ID or name; before anyone is picked the month still shows — plain days, the holidays of the calendar everyone follows (an active rule without conditions), empty totals and a "Find an employee" note) and gets the same page for them (`AttendanceCalendar::subject()` = the access-scoped employee on screen): every day opens the same day panel, the same balance and counts sit under the month. The panel offers **Regularise** on their behalf to `attendance.manage` (as the register's "Raise on behalf": approve now — reprocessed at once — or send for approval; the window is the one the policy gives the requester) and **Apply leave** on their behalf to `leave.manage` (as "Apply on behalf"; the request goes to the employee's approver), by the same day rules; someone with only `attendance.view` gets the panel read-only. The panel's **Punches & corrections** opens the HR day drawer (`DayDrawer`, `pos-day-drawer-open`) for punches, the status override and reprocessing.

Under the month, for whoever is shown (HR sees the same for anyone in scope), `App\Domain\Experience\Services\TimeAndLeaveSummary`: the leave balance of the current leave year (stored `leave_balances` rows, available = closing − pending; read only) and the leave requests and regularisations of the selected month, its financial year (`FinancialYear`, April–March) and till date — applied / approved / pending / rejected / cancelled, plus approved leave days inside each period. A leave request counts in a period when any of its days falls in it; a regularisation by the day it corrects. Tests: `tests/Feature/Attendance/MyAttendanceTest.php`.

**Payroll month view** (owner, 2026-12-18). When the organisation has a pay cycle other than calendar months (`PayCycle::changes()` not empty, e.g. the 25th to the 24th) the month card offers **Calendar month / Payroll month** (`AttendanceCalendar::setCycle`, `?cycle=payroll`, remembered in the session). The payroll month is the one named after the month it ends in: the employee's company's attendance month (`AttendanceCycle::window`, so a payroll month fixed by a run keeps its dates; with nobody picked, `PayCycleReader::window`). Its days fill the grid (the first day and each 1st carry the month, "25 Oct", "1 Nov"), and the totals, paid days (`AttendanceOutput::summary` over those days), the leave balance (as on its last day once past) and the month column of the request counts (`TimeAndLeaveSummary::requests($employee, $month, $days)`) follow it. Switching on the month holding today opens the period holding today ("This month" does the same); another month keeps its name.

**Shifts on the calendar** (employee and HR alike). Each day shows its shift code in its top row, beside the status code, so it shows however short the day is (fit mode drops only the notes; on phones a day without a shift keeps an amber dot) (the shift it was processed with, else the roster's: assignment, schedule rule or shift override; the title gives `AttendanceCalendar::shiftLabel()`, the name with its times added when the name lacks them); an employee's day that is neither a weekly off nor a holiday and has no shift carries an amber **No shift** mark. Under the employee's name the month's shifts are listed, with "Shift not assigned" (no shift all month) or "Shift not assigned on N days"; the day panel shows the shift or "No shift assigned" with a note (the employee is told to ask HR; HR to assign one with a work schedule or the roster). With no employee picked there is no shift to show.

## 14. Team attendance register (managers)

`TeamAttendance` page (Me → Team attendance, area My team; `TeamAttendanceRegister`): a calendar month (current and 24
back) with days across and the manager's people down. Each day shows its `AttendanceCalendar::CODES` code from the
processed record (a day told by half — half-day holiday or HR's half statuses — shows both halves, e.g. `P/HO`); `–` a
past day not processed; blank ahead and outside employment. Totals per person from `PaidDayTally::fromDays`: present,
leave, unpaid leave, absent, half days. The team is worked out on the server: reports today through a manager
relationship type (`humiq.performance.manager_relationship_types`; never mentors, buddies, project leads), with
`attendance.team_register.indirect` (off) every level below (`humiq.access.max_depth`), always intersected with the
viewer's access scope, never the viewer. Permissions `attendance.team_register` (page, managers with current reports) and
`attendance.team_export` (CSV, formula-safe cells, audited `export` with the employee ids), both on the Manager role.
Tests: `tests/Feature/Attendance/TeamAttendanceRegisterTest.php`.
