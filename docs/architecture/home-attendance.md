# Home: Attendance (2026-12-27)

The Attendance card on every Home (`HomeComposer` block `availability`; it can be hidden or moved in Setup like any card).

| Part | Where |
|---|---|
| Counting | `App\Domain\Experience\Services\AvailabilityAnalysis` |
| Card | `App\Livewire\Experience\TeamAvailability` (lazy: it loads after the page) |
| Styles | theme §AD; fills are `--pos-fill-*` |

## Layout

- It leads Home at full width for managers, HR, executives and administrators (`HomeComposer::MAIN`). Payroll keeps it second and employees fifth, as a card in the column; so does any organisation that moves it down in Setup.
- Top to bottom: ring and state tiles, then the days beside the month to date, then companies beside people. A tile filters the people list.
- People: one day lists absent and not in yet first, then missed punch, half day, late, leave and the rest; several days list the lowest attendance first. Companies: the largest first.
- When nobody was marked present on any finished day shown, the organisation view says so: punches are probably not arriving.

## Rules

- **Today** counts the first punch only. Without one a person is on duty, on leave, on a day off or *not in yet*, never absent. A punch marked "out" is not a first punch.
- **Earlier days** are the processed `attendance_records`: first and last punch, leave, holidays and policies have already decided them. A day without a record reads *Not processed*.
- Each person-day has exactly one state, so a day's states add up to the people employed that day.
- **Attendance %** = (present + half of half days) ÷ (present + half days + absent), finished days only. Leave, days off, missed punches and today are left out.
- Early going is not shown for today: the day is not over.
- A person counts under the company they were placed in on that day.

## Who sees what

| View | Who |
|---|---|
| Organisation | `attendance.organisation_view` (view only; give it to anyone, in any role), or `attendance.view` and `leave.view` plus one of `attendance.manage`, `leave.manage`, `analytics.executive`. The built-in Executive role has it. |
| My team | Anyone with reports (`TeamAttendanceRegister::teamIds`; everyone below them too, unless `attendance.team_register.indirect` is switched off) |
| Me | Every employee |

The viewer's access scope always applies. The view, companies and dates sent by the browser are checked on every request; ranges are at most 92 days and 24 months back.

`HolidayResolver::holidaysOn()` answers one day for many employees; `ShiftResolver::resolveBetween()` reads a single day's rule contexts in bulk.
