# 7. Manual and bulk intake specification

Both channels already existed and are unchanged except for the joining rule (M1). This specification records how they
work so the three channels can be compared; the shared rules are in
[../architecture/employee-intake.md](../architecture/employee-intake.md) §2–3.

## A. Manual hire (Employees → Hire)

Wizard (`CreateEmployee`): Person → Identity numbers → Returning employee → Employment → Position → Manager → Address →
Family → … → Review. `HireWithDetailsAction` runs the hire and every optional part in one transaction; a refusal by any
part leaves nothing behind.

| Rule | Behaviour |
|---|---|
| Permission | `employee.create`; sensitive parts need `employee.sensitive.update`; starting state needs `employee.lifecycle` |
| Duplicates | `PersonMatcher` definite match refuses the hire unless HR overrides it within their scope (a match outside their scope can never be overridden) |
| Returning people | `ReturningEmployees` runs first; a match not eligible for rehire needs a confirmation and a reason (audited) |
| Employee code | Next in the company's series, or a code HR types (live taken / available check) |
| Joining date in the future | Upcoming joiner (pre-boarding); joins through Mark as joined (§3 of the intake architecture) |
| Joining date today or past | Joined at once (direct hire), then probation, or a historic start state (confirmed / active) |
| Probation | Confirmation policy for the position, else the organisation default, unless HR gives a date |
| Sign-in | Optional "create a sign-in and invite" after the commit |
| Events | `employee.created`; `employee.joined` for a direct hire |

## B. Bulk import (Data import → Employees)

`EmployeeImports` pipeline, each stage audited:

| Stage | What happens |
|---|---|
| register | File stored privately; mode create / update / both |
| inspect | Headers and rows read; formula cells read as shown |
| map | Columns mapped to fields (suggested from the headers; names, not codes, for masters) |
| validate | Each row checked as `HireEmployeeAction` would (masters, requirements, duplicates, codes); rows needing a decision go to review |
| preview | Counts: create, update, review, errors |
| approve | `ImportGovernance`: the uploader, another person (maker-checker) or a workflow, per `imports.approval_mode` |
| run | Each row through `HireEmployeeAction` (`source = import`) |

Future-dated rows become upcoming joiners and follow the same joining rule as every other channel; past-dated rows are
direct hires.

## B'. Hire API

`POST /api/v1/employees` (`employees.write`): the same `HireEmployeeAction`, master codes resolved first, duplicates
answered 422 with the candidates, any business refusal 422 (never 500). `POST /api/v1/employees/{id}/lifecycle` with
`state = joined` for an upcoming joiner goes through `ConfirmJoiningAction` (422 with the reasons while a requirement is
unmet).

## Compared with the recruitment channel

| | Manual / bulk / API | Recruitment system |
|---|---|---|
| Creates | Employee or upcoming joiner (by date) | Upcoming joiner only |
| Matching | `PersonMatcher` (refuse unless overridden) | Candidate reference, `ReturningEmployees`; matches parked for HR |
| Masters | Chosen in the form / names in the file / codes in the API | RMS names → saved mappings → resolver → parked |
| Documents | Uploaded by HR (pending until a second person verifies) | Pulled from RMS (pending until HR verifies) |
| Probation | Confirmation policy | Confirmation policy (since M1) |
| Joining | Mark as joined + readiness | Mark as joined + readiness |
