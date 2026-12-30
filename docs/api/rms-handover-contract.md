# Recruitment hand-over contract (RMS → HumIQ), version 1.4

For the team that builds the recruitment system's (RMS) side. It can be built from this document and the generated
connection kit alone, without any change to HumIQ and without access to HumIQ's code or database.

| | |
|---|---|
| Contract | `rms-handover` 1.4 (1.0 = the offer events of 2026-12-08; 1.1 adds the formal hand-over, acknowledgements and the status endpoint; 1.2 adds the masters list, HumIQ codes in the position, `variable_pay` and `joining_bonus`; 1.3 adds the rest of the planned position, the shift, and the candidate's own details in `onboarding`; 1.4 adds separations of people RMS handed over, raised either side, §6a) |
| Transport, headers, signature, error codes | [rms-connection-kit.md](rms-connection-kit.md) (generated from code by `php artisan humiq:rms-kit`; a test fails when it drifts) |
| Machine-readable API | [openapi.json](openapi.json) (`php artisan humiq:openapi`) |
| HumIQ's internal design | [../architecture/rms-integration.md](../architecture/rms-integration.md), [../architecture/employee-intake.md](../architecture/employee-intake.md) |

## 1. Principles

1. RMS and HumIQ are separate products with separate databases. Nothing is shared but this HTTPS contract: no database
   credential, no direct read or write in either direction, no shared file store.
2. Each HumIQ organisation connects its own RMS. The API key decides the organisation before anything is read; a key
   bound to one connection can neither send to nor read from another.
3. A hand-over is a **request to start onboarding**, never an employee. HumIQ creates an upcoming joiner (pre-boarding),
   checks its own joining requirements, and only HR makes the person an employee ("Mark as joined"), on the day.
4. HumIQ never trusts a verification RMS did. RMS may say a document is verified; HumIQ shows that to HR and files the
   document as *pending* until HR verifies it in HumIQ.
5. Every message is signed, timestamped, idempotent and replay-safe in both directions. Nothing is ever reported as
   done when it was not: a refusal or a park is reported back (§6).

## 2. Versioning

- The path carries the major version (`/api/v1`). Within a major version changes are **additive only**: new optional
  fields, new event types, new webhook events. HumIQ ignores fields it does not know; RMS must do the same.
- A breaking change gets a new event type name or a new path version, announced with at least one release of overlap.
- RMS's receiver should answer `2xx` to a webhook event it does not handle yet (RecruitmentEdge does). HumIQ adds a new
  webhook event to a connection's receiver only when the connection is made or HR ticks it on the receiver, so an
  existing connection never starts receiving an event RMS has not built. Exception (2026-12-22): the 1.4
  separation events and webhooks are added to existing recruitment connections by HumIQ's migration, because the
  separation channel is meant to work on both sides at once (RecruitmentEdge answers `2xx` to events it does not know).

## 3. When to hand a candidate over (eligibility)

RMS sends `candidate.handed_over` when **its own** steps for the candidate are complete. The recommended RMS-side checks,
configurable in RMS, are:

| Check (RMS side) | Why |
|---|---|
| The offer is accepted and not withdrawn, declined or expired | A hand-over of an offer still open creates work HR may throw away |
| RMS preboarding is complete (the forms and documents RMS collects) | `preboarding_completed_at` tells HR when |
| An expected joining date is set and not in the past | HumIQ parks the hand-over (`missing`, action by RMS) otherwise |
| The hiring company is one the HumIQ connection may hire into | HumIQ refuses `company_not_permitted` otherwise |
| Every detail HumIQ needs before someone joins is filled in (§7a `onboarding.required`, `onboarding.required_position`) | HR can start the onboarding without asking the candidate or the recruiter again |
| Every position value has its HumIQ code, and a salary structure that applies to the hire is chosen (§7a) | Nothing is left to match by name, and HR's salary draft starts from the right structure |
| An authorised RMS user approved the hand-over | HumIQ records the hand-over time and reference, not who in RMS approved it; keep that in RMS's audit |

HumIQ's own rule for **when an upcoming joiner is created** is set per connection (Integration hub → the connection →
Joiners), and HumIQ's rule for **when an upcoming joiner may join** is set per organisation (Setup → Workforce → Before
joining). Both are listed in §8.

## 4. The event

`POST /api/v1/integrations/{connection-code}/events`, envelope and headers as in the kit:

```json
{
  "event_id": "EVT-20261214-0007",
  "event_type": "candidate.handed_over",
  "occurred_at": "2026-12-14T09:00:00Z",
  "data": {
    "candidate": {"id": "CAN-0001", "first_name": "Asha", "last_name": "Verma", "date_of_birth": "1995-03-04", "gender": "female", "personal_email": "asha.verma@example.com", "personal_phone": "+91 98100 00001"},
    "application_id": "APP-0001",
    "requisition_id": "REQ-0001",
    "offer": {"id": "OFF-0001", "status": "accepted", "accepted_at": "2026-12-12T08:00:00Z", "expected_joining_date": "2027-01-04", "ctc": "1200000.00", "variable_pay": "200000.00", "joining_bonus": "50000.00", "currency": "INR", "salary_template": "STD"},
    "position": {"company": "Acme India Pvt Ltd", "location": "Bengaluru", "department": "Engineering", "designation": "Software Engineer", "grade": "Grade 2", "employment_type": "Full Time",
                 "employee_category": "Staff", "work_mode": "Hybrid", "shift": "General",
                 "codes": {"company": "ACME", "location": "BLR", "department": "ENG", "designation": "SE", "grade": "G2", "employment_type": "FULL_TIME", "employee_category": "STAFF", "work_mode": "HYB", "shift": "GEN"}},
    "manager": {"employee_code": "EMP00012"},
    "handover": {"reference": "HO-0001", "handed_over_at": "2026-12-14T09:00:00Z", "preboarding_completed_at": "2026-12-13T17:00:00Z"},
    "onboarding": {
      "personal": {"salutation": "ms", "marital_status": "married", "nationality": "Indian", "blood_group": "O+", "is_fresher": false},
      "address": [{"type": "current", "address_line_1": "12 Test Street", "city": "Bengaluru", "state_code": "KA", "postal_code": "560001", "country_code": "IN"}],
      "emergency_contact": [{"name": "Kiran Verma", "relation": "spouse", "phone": "+91 98100 00002"}],
      "family": [{"name": "Kiran Verma", "relation": "spouse", "date_of_birth": "1994-05-06", "gender": "male", "is_dependent": true}],
      "education": [{"qualification": "B.Tech", "institution": "Sample Institute", "year_of_completion": 2018, "mode": "full_time", "is_highest": true}],
      "previous_employment": [{"employer": "Example Systems", "designation": "Engineer", "from_date": "2018-07-01", "to_date": "2026-11-30"}],
      "statutory": {"pan": "ABCDE1234F", "uan": "100200300400"}
    },
    "documents": [
      {"id": "DOC-77", "type": "offer_letter", "file_name": "offer-letter.pdf", "url": "https://rms.example.com/…(signed, expires)",
       "sha256": "…64 hex…", "mime_type": "application/pdf", "size_bytes": 182344, "verified": true}
    ]
  }
}
```

| Field | Required | Notes |
|---|---|---|
| `handover.reference` | yes | RMS's code for this hand-over, ≤ 191 characters. Without it the event is refused (`invalid_payload`) and `handover.rejected` is sent. |
| `handover.handed_over_at` | no | ISO 8601; defaults to `occurred_at`. |
| `handover.preboarding_completed_at` | no | ISO 8601; shown to HR. |
| `offer.ctc` | no | The cost to company of **one year**. HumIQ works out the breakup with its own salary structure; no breakup is sent. |
| `offer.variable_pay` | no (1.2) | The part of `offer.ctc` that is variable, for one year. Never more than `offer.ctc` (`invalid_payload`). `"0.00"` = none. |
| `offer.joining_bonus` | no (1.2) | Paid once; **not** part of `offer.ctc`. `"0.00"` = none. Shown to HR. |
| `offer.salary_template` | no | The code of the HumIQ salary structure chosen in RMS (§7a). HR's salary draft starts with it. |
| `position.codes` | no (1.2) | HumIQ's codes of the same position values (§7a). Tried before the names; a code HumIQ no longer has falls back to the name beside it. |
| `position.business_unit`, `division`, `team`, `employee_category`, `work_mode`, `cost_centre` | no (1.3) | The rest of the planned position, by name, and by code in `position.codes`. Placed like the others (an unknown value parks the event, `mapping`). |
| `position.shift` | no (1.3) | The shift the hire will work. A shift HumIQ does not know never holds the hand-over: HR is told. On the joining day HumIQ assigns the work schedule that works that shift when there is exactly one, else it asks HR to. |
| `onboarding` | no (1.3) | The candidate's own details: §4a. |
| everything else | as `offer.released` | See the kit §4: references are business codes, a missing or `null` candidate field never clears a value, masters are names matched by HumIQ. |

What HumIQ does with it:

| HumIQ state of the application | Result |
|---|---|
| Not seen before, or offer events received but no joiner yet | Records the hand-over and creates the upcoming joiner (pre-boarding), whatever the connection's trigger |
| Joiner exists | Records the hand-over; brings the joiner up to date as an `offer.revised` would, and the candidate's details as a `candidate.updated` would |
| Joiner already joined | Accepted, but HumIQ keeps the record as it is. Only letters and proofs are still taken (`offer_letter`, `id_proof`, `photo_id`, `address_proof`, `education_certificate`, `experience_letter`, `relieving_letter`), pending HR's verification |
| Marked not joining | Refused `not_joined` (a new offer needs a new application) |
| Closed earlier (withdrawn before any joiner) | The hand-over is newer than the closure → reopened and created; older → ignored |

The joiner is created by the same rules as every other channel: HumIQ's employee code series, HumIQ's matching
(returning employee or possible duplicate → parked for HR, never merged automatically), HumIQ's employment data
requirements, HumIQ's probation policy.

HR is told by HumIQ, in the application and by e-mail, when a hand-over arrives: who, when they join, the role, manager and
shift, which details arrived and what is still to collect (§4a). A hand-over parked for a question is told to the people who
answer it.

## 4a. The candidate's own details (`onboarding`, 1.3)

What RMS collected from the candidate (a preboarding form) and HumIQ's HR would otherwise ask again. Send it with
`candidate.handed_over`, and with any later event of an application that was handed over (`candidate.updated` when only details
changed). Every section and field is optional. Absent, `null` or empty means "RMS does not keep it" and never clears
anything in HumIQ.

| Section | Fields |
|---|---|
| `personal` {} | `salutation`, `marital_status`, `blood_group` (codes of §7a), `nationality` (text, ≤ 64), `is_fresher` (true = no earlier employment) |
| `address` [] | `type` (`current` or `permanent`; required), `address_line_1` (required), `address_line_2`, `city`, `state_code`, `postal_code`, `country_code` (required) |
| `emergency_contact` [] | `name` (required), `relation`, `phone` (required), `alternate_phone`, `email`. In order of who to call first |
| `family` [] | `name` (required), `relation` (required; a `family_relation` code), `date_of_birth`, `gender`, `phone`, `is_dependent`, `occupation` |
| `education` [] | `qualification` (required), `specialisation`, `institution`, `board_or_university`, `year_started`, `year_of_completion`, `grade_or_score`, `mode`, `is_highest` (one row) |
| `previous_employment` [] | `employer` (required), `designation`, `from_date` (required), `to_date`, `location`, `reason_for_leaving`. Not with `is_fresher: true` |
| `statutory` {} | `pan` (ABCDE1234F), `aadhaar_reference` (≤ 16; RecruitmentEdge sends all 12 digits), `uan` (≤ 12), `pf_number`, `esic_number` (≤ 32) |

- Dates are `YYYY-MM-DD`. At most 20 rows in a list. A list is always sent whole.
- A malformed value refuses the event (`invalid_payload`) and names where it is, rows counted from 0:
  `onboarding.family.0.relation`. The value itself is never repeated in an answer or a log.
- **Bank details are never part of it**; HumIQ collects them itself. Anything else in the block is ignored.

What HumIQ does with it: it files the details on the upcoming joiner's profile, unverified. A later change from RMS
follows. What HR corrected in HumIQ stays until RMS sends a *different* value than before; once HR has changed, added or
verified an entry of a list, that list is HR's. After the person has joined nothing is taken any more. For a returning
employee the details are only shown to HR beside the earlier record. Everything received is in one place for HR under *Details
from recruitment* (upcoming joiners, the employee's page, the connection page), statutory numbers only for people who may see
them. Before the person can be marked as joined, HR checks each section and corrects what is wrong under *Check details*.
The copy is kept encrypted and dropped when the person has joined, does not join, or the offer is closed.

## 5. Idempotency, order and retries (RMS side)

- `event_id` is the idempotency key. Re-sending the same `event_id` with the same body is answered `200` with
  `duplicate: true` and changes nothing; the same `event_id` with a different body is `409 idempotency_conflict`.
- `occurred_at` orders the events of one application: HumIQ applies a field only from a newer event, whatever order
  the events arrive in, and holds a later event (`waiting`) while an earlier one of the same application is unfinished.
- Retry `429` (after `Retry-After`) and `5xx` with backoff, with the **same** `event_id` and body. Do not retry other
  `4xx` unchanged.
- `202` means received and stored, not applied: read the outcome from the acknowledgements (§6) or the status endpoint (§7).

## 6. Acknowledgements (HumIQ → RMS)

Webhooks to RMS's receiver, signed with the webhook secret (kit §6: headers, 10-second answer, 5 retries with backoff,
then a dead letter HR can replay; deliveries about one joiner arrive in order).

| Webhook | Meaning | RMS should |
|---|---|---|
| `employee.created` | The upcoming joiner exists in HumIQ (`employee_code`, `external_references`; `returning: true` when HR linked an earlier employee) | Link the application to the HumIQ employee code |
| `handover.on_hold` | The event is parked. `reasons[]` = {`code`, `action_by`, `message`} | `action_by: sender` → send a new event with the value fixed (`missing`: a joining date to come). `action_by: humiq` → nothing; HR settles it (`mapping`, `requirements`, `possible_duplicate`, `returning_employee`) and HumIQ applies the same event |
| `handover.rejected` | Refused (`status: rejected`, `reason` = the error code, `message`) or given up after retries (`status: given_up`, `reason: processing_failed`, no internals) | Fix and send a **new** event; for `given_up`, HumIQ's team has been told |
| `document.correction_requested` | HR rejected a document RMS sent: `document` {`id`, `type`, `file_name`, `sha256`}, `correction` (HR's note) | Collect a corrected file and send it with the next event (new SHA-256 = new document) |
| `employee.joining_date_changed` | HR moved the expected date in HumIQ, or corrected the date of someone who already joined (`joining_date` is then given too) | Record it on RMS's joining record |
| `employee.joined` | HR marked them joined (or re-employed them). `employee_code` is their employee code, made at this moment; `employee.created` carried only a temporary ID, from the series the organisation set for the company | Take the employee code; close the hand-over in RMS |
| `employee.not_joined` | They will not join (`not_joined_reason`) | Close the hand-over in RMS |

Every acknowledgement carries RMS's own references (`event_id`, `event_type`, `application_id`, `candidate_id`,
`offer_id`, `handover_reference`) and never personal data, offered pay or HumIQ internals. Only the connection's own
receiver hears them.

## 6a. Separations (1.4)

A person RMS handed over and who has joined may leave either way; both sides are told, and so are the people concerned on
each side.

**RMS → HumIQ** (events, same transport as §4; `data` carries `candidate`, `application_id`, `requisition_id`, `offer.id`,
`employee` {`employee_id`, `employee_code`} and `separation`):

| Event | `separation` | HumIQ |
|---|---|---|
| `separation.raised` | `reference` (RMS's code, e.g. `SEP-2027-000001`), `status: raised`, `reason`, `reason_label`, `exit_type` (a HumIQ exit type: `resignation`, `termination`, `absconding`, `contract_expiry`, `other`), `last_working_day` (today or earlier), `joined_on`, `days_served`, `alert` (`high` ≤ 10 days, `medium` < a month, `normal`), `remarks` (for HR), `raised_by` {`name`, `email`, `employee_code`}, `raised_at` | Keeps it for HR (Approval Center → "Separation from recruitment") and tells HR in HumIQ and by e-mail. Approved: the exit opens with that type, **no notice period** and that last working day; the sign-in ends at once, the clearance starts, and the full and final settlement follows; HR completes the exit as for any other. An exit HR opens themselves for that employee meanwhile approves it too. Refused (`handover.rejected`): `unknown_employee`, `employee_mismatch`, `not_employed`, `separation_pending`. |
| `separation.withdrawn` | the same `reference`, `status: withdrawn`, `withdrawn_at`, `withdrawal_reason`, `withdrawn_by` | Withdrawn while HR has not decided (HR is told). Refused `already_approved` once the exit is open: it is then withdrawn in HumIQ. |

**HumIQ → RMS** (webhooks to the connection's own receiver, for every exit of a person it handed over, whoever opened it;
`data` carries `employee_id`, `employee_code`, the references of §6 and `separation` {`exit_number`, `rms_reference` (RMS's
code when the exit answers its request, else null), `origin` (`rms` | `humiq`), `type`, `type_label`, `status`,
`last_working_day`, `previous_last_working_day`, `raised_by`, `note`}):

| Webhook | Meaning | RMS should |
|---|---|---|
| `employee.separation_started` | The exit opened: HR approved RMS's separation, or it was raised in HumIQ (`origin: humiq`, a resignation or by HR) | Mark RMS's separation as under way, or record one for the hire and tell its people |
| `employee.separation_rejected` | HR did not approve RMS's separation (`note` = HR's reason, written for RMS) | Mark it not approved and tell whoever raised it |
| `employee.separation_withdrawn` | The exit was withdrawn in HumIQ; the person stays | Withdraw RMS's separation |
| `employee.separation_date_changed` | The last working day moved | Move it (how early the person left follows it) |
| `employee.separation_completed` | The exit is complete: clearance and the full and final done, the employment closed | Mark the employment closed |

Never the free-text reason HR typed on the exit, its notes or any amount.

## 7. Reconciliation (status endpoint)

`GET /api/v1/integrations/{connection-code}/handovers/{application_id}` with the connection's API key
(`integrations.read`). Another connection's key → `403`; an unknown application or another organisation → `404`.

```json
{"data": {
  "application_id": "APP-0001", "candidate_id": "CAN-0001", "offer_id": "OFF-0001", "requisition_id": "REQ-0001",
  "handover_reference": "HO-0001", "status": "upcoming", "returning": false, "not_joined_reason": null,
  "offer_accepted_at": "2026-12-12T08:00:00+00:00", "handed_over_at": "2026-12-14T09:00:00+00:00", "expected_joining_date": "2027-01-04",
  "employee": {"employee_code": "ACM00421", "lifecycle_state": "preboarding", "joining_date": null},
  "readiness": {"ready": false, "requirements": [{"key": "verified", "met": false}, {"key": "approval", "met": true}]},
  "documents": [{"id": "DOC-77", "type": "offer_letter", "file_name": "offer-letter.pdf", "sha256": "…", "transfer": "stored", "humiq_status": "pending"}],
  "last_event": {"type": "candidate.handed_over", "at": "2026-12-14T09:00:01+00:00"}
}}
```

`status`: `pending` (offer known, no joiner yet), `upcoming`, `joined`, `not_joined`, `closed`. `readiness.requirements`
keys: `documents`, `verified`, `details`, `tasks`, `checked` (HR checked what was handed over), `approval` (only those
the organisation switched on; the reasons are for HR and are not sent). Document `transfer`: `queued`, `stored`, `failed`, `refused`; `humiq_status`: `pending`,
`verified`, `rejected` (with `correction`). The single-event status (`GET …/events/{event_id}`) remains.

Recommended: RMS reconciles every open hand-over once a day, and immediately after any acknowledgement it could not
process.

## 7a. The codes to choose from (masters, 1.2 and 1.3)

`GET /api/v1/integrations/{connection-code}/masters` with the connection's API key (`integrations.read`). Another
connection's key → `403`; another organisation → `404`. A HumIQ older than 1.2 also answers `404`: RMS then sends names only,
as before.

```json
{"data": {
  "generated_at": "2026-12-18T10:00:00+00:00",
  "company": [{"code": "ACME", "name": "Acme India", "legal_name": "Acme India Pvt Ltd", "aliases": []}],
  "location": [{"code": "BLR", "name": "Bengaluru", "companies": ["ACME"], "aliases": ["Bangalore"]}],
  "department": [], "designation": [], "grade": [], "level": [], "employment_type": [],
  "business_unit": [], "division": [], "team": [], "employee_category": [], "work_mode": [], "cost_centre": [],
  "shift": [{"code": "GEN", "name": "General", "companies": null, "aliases": [], "type": "fixed", "start_time": "09:00", "end_time": "18:00", "full_day_minutes": 480}],
  "salary_structure": [{"code": "STD", "name": "Standard", "companies": null, "aliases": [], "versions": [
    {"effective_from": "2026-04-01", "effective_to": null, "currency": "INR", "company": null,
     "applies_to": {"grade": ["G1", "G2"]}, "other_conditions": []}
  ]}],
  "onboarding": {
    "required": ["personal", "statutory"],
    "required_position": ["designation", "grade"],
    "options": {"salutation": {"ms": "Ms"}, "gender": {"female": "Female"}, "marital_status": {"single": "Single"}, "family_relation": {"spouse": "Spouse"},
                "qualification_mode": {"full_time": "Full time"}, "state": {"KA": "Karnataka"}, "country": {"IN": "India"}, "blood_group": ["O+"], "qualification": ["B.Tech"]}
  }
}}
```

- Only the companies the connection may hire into, and the active records that apply to at least one of them.
  `companies` = the codes it applies to, `null` = all of them. `aliases` = RMS's own values HR already mapped to the record.
- A salary structure is offered only when HR could assign it from a yearly CTC. It applies to a hire when one of its
  `versions` covers the joining date, has the offer's currency, has no `company` or the hire's, and **every** field of
  `applies_to` lists the hire's code (a hire without a grade does not match a structure narrowed by grade).
  `other_conditions` names the details outside `applies_to` (business unit, team, …) it is also narrowed by; HR checks those
  in HumIQ.
- `shift` (1.3): the shifts in use, with their timings (`null` for a flexible shift).
- `onboarding` (1.3): `required` = the sections of §4a this organisation needs before someone may join (§8); `required_position` =
  the position fields its employment data requirements ask for on a hire; `options` = the values the fields of §4a take (code →
  label; `blood_group` and `qualification` are the values themselves, and a qualification outside the list is accepted).
- A HumIQ older than 1.3 leaves the 1.3 parts out: RMS then works without them. A HumIQ of 1.3 accepts them from any sender and
  needs none of them.
- No component, formula or amount, and no personal data.

What HumIQ does with the pay: it keeps `ctc`, `variable_pay` and `joining_bonus` encrypted on the hand-over, and the
connection page's *Draft salary* starts with the structure, the CTC and the variable pay exactly as sent. HR checks and
submits it; the approval stays in HumIQ. When RMS revises the pay after the joiner exists, the joiner's timeline says so
(never the amounts), so a salary already drafted is not left with the earlier figures unnoticed.

## 8. Configuration in HumIQ

| Setting | Where | Default |
|---|---|---|
| When the joiner is created: on the formal hand-over / on acceptance / on release | Connection → Joiners (`create_on`) | New connections: the formal hand-over. Connections made before 1.1 keep their setting. |
| Companies RMS may hire into | Connection → Companies | — (required) |
| Mandatory onboarding documents must be uploaded before joining | Setup → Core HR → Employee (`documents.block_joining_without_mandatory`) | off |
| … and verified by HR in HumIQ before joining | Setup → Workforce → Before joining (`employee.joining.require_verified_documents`) | off |
| Details needed before joining (profile sections) | same (`employee.joining.required_profile_sections`) | none |
| Mandatory preboarding tasks done before joining | same (`employee.joining.require_preboarding_tasks`) | off |
| HR must check the details of joiners from recruitment | same (`employee.joining.require_checked_details`) | on |
| Joining approval (a workflow that must approve) | same (`employee.joining.approval_workflow`) | none |

The joining requirements apply to every upcoming joiner, whatever channel brought them in (form, upload, API, RMS).

## 9. Documents

See [../hcm-programme/10-document-transfer.md](../hcm-programme/10-document-transfer.md). In short: RMS serves each file
at a signed HTTPS link that expires (a day is enough); HumIQ downloads it once in the background through its outbound
guard (public addresses only, no redirects, size limit), checks the SHA-256 and the file type, stores it privately as
*pending*, and never makes a public link. A file is known by its `type` and SHA-256 together: the same scan sent as two
types is kept as both. When RMS cannot be reached (no answer, `429`, `5xx`) HumIQ tries again after 1, 5 and 15 minutes; what
still could not be taken shows as `failed` with its `problem` in the status endpoint (§7) and to HR under *Check details*. Salary slips and bank documents are never taken.

## 10. What RMS has to build (checklist)

1. Send `candidate.handed_over` with `handover.reference` when RMS's own hand-over is approved (§3–4).
2. Keep `event_id` stable across retries; retry only `429`/`5xx` (§5).
3. Handle `handover.on_hold`, `handover.rejected` and `document.correction_requested` at the receiver (§6); ask HumIQ's
   admin to tick them on the connection's receiver if the connection was made before 1.1.
4. Reconcile through the status endpoint (§7).
5. Serve document links that are HTTPS, public, signed and short-lived, with the SHA-256 of the exact bytes (§9).
6. (1.3) Collect the sections of `onboarding.required` from the candidate and the fields of `onboarding.required_position` from the
   recruiter before the hand-over, offer the values of `onboarding.options`, and send them (§4, §4a). Never send bank details.
7. Read the masters list, let the recruiter choose the salary structure, grade and level from it, match RMS's own masters to
   its codes, and send the codes, `variable_pay` and `joining_bonus` (§4, §7a). Refresh the list before a hand-over.
8. (1.4) Send `separation.raised` when a joined hire has left and `separation.withdrawn` to take it back while HR has not
   decided; handle the five `employee.separation_*` webhooks, also for exits raised in HumIQ (§6a).
