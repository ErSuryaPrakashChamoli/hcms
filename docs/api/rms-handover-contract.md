# Recruitment hand-over contract (RMS → HumIQ), version 1.2

For the team that builds the recruitment system's (RMS) side. It can be built from this document and the generated
connection kit alone, without any change to HumIQ and without access to HumIQ's code or database.

| | |
|---|---|
| Contract | `rms-handover` 1.2 (1.0 = the offer events of 2026-12-08; 1.1 adds the formal hand-over, acknowledgements and the status endpoint; 1.2 adds the masters list, HumIQ codes in the position, `variable_pay` and `joining_bonus`) |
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
  existing connection never starts receiving an event RMS has not built.

## 3. When to hand a candidate over (eligibility)

RMS sends `candidate.handed_over` when **its own** steps for the candidate are complete. The recommended RMS-side checks,
configurable in RMS, are:

| Check (RMS side) | Why |
|---|---|
| The offer is accepted and not withdrawn, declined or expired | A hand-over of an offer still open creates work HR may throw away |
| RMS preboarding is complete (the forms and documents RMS collects) | `preboarding_completed_at` tells HR when |
| An expected joining date is set and not in the past | HumIQ parks the hand-over (`missing`, action by RMS) otherwise |
| The hiring company is one the HumIQ connection may hire into | HumIQ refuses `company_not_permitted` otherwise |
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
    "candidate": {"id": "CAN-0001", "first_name": "Asha", "last_name": "Verma", "personal_email": "asha.verma@example.com", "personal_phone": "+91 98100 00001"},
    "application_id": "APP-0001",
    "requisition_id": "REQ-0001",
    "offer": {"id": "OFF-0001", "status": "accepted", "accepted_at": "2026-12-12T08:00:00Z", "expected_joining_date": "2027-01-04", "ctc": "1200000.00", "variable_pay": "200000.00", "joining_bonus": "50000.00", "currency": "INR", "salary_template": "STD"},
    "position": {"company": "Acme India Pvt Ltd", "location": "Bengaluru", "department": "Engineering", "designation": "Software Engineer", "grade": "Grade 2", "employment_type": "Full Time",
                 "codes": {"company": "ACME", "location": "BLR", "department": "ENG", "designation": "SE", "grade": "G2", "employment_type": "FULL_TIME"}},
    "manager": {"employee_code": "EMP00012"},
    "handover": {"reference": "HO-0001", "handed_over_at": "2026-12-14T09:00:00Z", "preboarding_completed_at": "2026-12-13T17:00:00Z"},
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
| everything else | as `offer.released` | See the kit §4: references are business codes, a missing or `null` candidate field never clears a value, masters are names matched by HumIQ. |

What HumIQ does with it:

| HumIQ state of the application | Result |
|---|---|
| Not seen before, or offer events received but no joiner yet | Records the hand-over and creates the upcoming joiner (pre-boarding), whatever the connection's trigger |
| Joiner exists | Records the hand-over; brings the joiner up to date as an `offer.revised` would |
| Joiner already joined | Refused `already_joined` |
| Marked not joining | Refused `not_joined` (a new offer needs a new application) |
| Closed earlier (withdrawn before any joiner) | The hand-over is newer than the closure → reopened and created; older → ignored |

The joiner is created by the same rules as every other channel: HumIQ's employee code series, HumIQ's matching
(returning employee or possible duplicate → parked for HR, never merged automatically), HumIQ's employment data
requirements, HumIQ's probation policy.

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
| `employee.joining_date_changed` | HR moved the expected date in HumIQ | Record it on RMS's joining record |
| `employee.joined` | HR marked them joined (or re-employed them) | Close the hand-over in RMS |
| `employee.not_joined` | They will not join (`not_joined_reason`) | Close the hand-over in RMS |

Every acknowledgement carries RMS's own references (`event_id`, `event_type`, `application_id`, `candidate_id`,
`offer_id`, `handover_reference`) and never personal data, offered pay or HumIQ internals. Only the connection's own
receiver hears them.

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
keys: `documents`, `verified`, `details`, `tasks`, `approval` (only those the organisation switched on; the reasons are
for HR and are not sent). Document `transfer`: `queued`, `stored`, `failed`, `refused`; `humiq_status`: `pending`,
`verified`, `rejected` (with `correction`). The single-event status (`GET …/events/{event_id}`) remains.

Recommended: RMS reconciles every open hand-over once a day, and immediately after any acknowledgement it could not
process.

## 7a. The codes to choose from (masters, 1.2)

`GET /api/v1/integrations/{connection-code}/masters` with the connection's API key (`integrations.read`). Another
connection's key → `403`; another organisation → `404`. A HumIQ older than 1.2 also answers `404`: RMS then sends names only,
as before.

```json
{"data": {
  "generated_at": "2026-12-18T10:00:00+00:00",
  "company": [{"code": "ACME", "name": "Acme India", "legal_name": "Acme India Pvt Ltd", "aliases": []}],
  "location": [{"code": "BLR", "name": "Bengaluru", "companies": ["ACME"], "aliases": ["Bangalore"]}],
  "department": [], "designation": [], "grade": [], "level": [], "employment_type": [],
  "salary_structure": [{"code": "STD", "name": "Standard", "companies": null, "aliases": [], "versions": [
    {"effective_from": "2026-04-01", "effective_to": null, "currency": "INR", "company": null,
     "applies_to": {"grade": ["G1", "G2"]}, "other_conditions": []}
  ]}]
}}
```

- Only the companies the connection may hire into, and the active records that apply to at least one of them.
  `companies` = the codes it applies to, `null` = all of them. `aliases` = RMS's own values HR already mapped to the record.
- A salary structure is offered only when HR could assign it from a yearly CTC. It applies to a hire when one of its
  `versions` covers the joining date, has the offer's currency, has no `company` or the hire's, and **every** field of
  `applies_to` lists the hire's code (a hire without a grade does not match a structure narrowed by grade).
  `other_conditions` names HumIQ-only details (business unit, team, …) it is also narrowed by; HR sets those in HumIQ.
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
| Joining approval (a workflow that must approve) | same (`employee.joining.approval_workflow`) | none |

The joining requirements apply to every upcoming joiner, whatever channel brought them in (form, upload, API, RMS).

## 9. Documents

See [../hcm-programme/10-document-transfer.md](../hcm-programme/10-document-transfer.md). In short: RMS serves each file
at a signed HTTPS link that expires (a day is enough); HumIQ downloads it once in the background through its outbound
guard (public addresses only, no redirects, size limit), checks the SHA-256 and the file type, stores it privately as
*pending*, and never makes a public link. Salary slips and bank documents are never taken.

## 10. What RMS has to build (checklist)

1. Send `candidate.handed_over` with `handover.reference` when RMS's own hand-over is approved (§3–4).
2. Keep `event_id` stable across retries; retry only `429`/`5xx` (§5).
3. Handle `handover.on_hold`, `handover.rejected` and `document.correction_requested` at the receiver (§6); ask HumIQ's
   admin to tick them on the connection's receiver if the connection was made before 1.1.
4. Reconcile through the status endpoint (§7).
5. Serve document links that are HTTPS, public, signed and short-lived, with the SHA-256 of the exact bytes (§9).
6. Read the masters list, let the recruiter choose the salary structure, grade and level from it, match RMS's own masters to
   its codes, and send the codes, `variable_pay` and `joining_bonus` (§4, §7a). Refresh the list before a hand-over.
