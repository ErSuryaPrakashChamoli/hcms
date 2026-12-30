<?php

namespace App\Domain\Integration\Support;

use App\Domain\Employment\Services\RecruitmentDocuments;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Employment\Support\OnboardingDetails;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Services\RecruitmentConnections;
use App\Support\Http\SafeHttp;

/**
 * RMS integration: the connection kit a recruitment system's administrator needs to connect to one HumIQ organisation
 * (Markdown). Generated from the implemented contract (handlers, codes, headers, webhook events), never from secrets: the
 * API key and the two secrets are shown once when they are made and are never part of the kit.
 *
 * Downloaded from the connection page (with the organisation's code and base URL) and published generically as
 * docs/api/rms-connection-kit.md (`php artisan humiq:rms-kit`, `--check` for drift).
 */
final class RecruitmentConnectionKit
{
    /** Hub refusals the recruitment system sees over HTTP: status => [code, meaning]. */
    public const HTTP_ERRORS = [
        ['401', 'unauthenticated', 'X-Api-Key missing, unknown, revoked or expired.'],
        ['401', 'invalid_signature', 'X-HumIQ-Signature does not match HMAC-SHA256(signing secret, "<timestamp>.<raw body>").'],
        ['401', 'stale_timestamp', 'X-HumIQ-Timestamp is outside the window (300 s by default). Check the clock.'],
        ['403', 'forbidden', 'The API key is not the one bound to this connection, or lacks integrations.write; or the event type is for another kind of integration.'],
        ['404', '—', 'No connection with this code in the organisation the API key belongs to.'],
        ['409', 'integration_inactive', 'The connection is paused in HumIQ.'],
        ['409', 'idempotency_conflict', 'The Idempotency-Key was already used with a different body. Send a new event id.'],
        ['422', 'invalid_payload', 'The envelope is not event_id + event_type + data (JSON object).'],
        ['422', 'unsupported_event_type', 'HumIQ does not take that event type from this connection.'],
        ['429', '—', 'Too many requests for this API key. Retry after the Retry-After header.'],
    ];

    /** Processing outcomes (asynchronous): the event status HumIQ keeps, readable at GET …/events/{event_id}. */
    public const PROCESSING_ERRORS = [
        ['company_not_permitted', 'The company is not one this connection may hire into (Connection → Companies).'],
        ['candidate_already_upcoming', 'The candidate is already an upcoming joiner from another application.'],
        ['candidate_already_employed', 'The candidate already works in the organisation.'],
        ['candidate_mismatch', 'The application belongs to another candidate in HumIQ.'],
        ['already_joined', 'The joiner has joined; HumIQ keeps the record from then on.'],
        ['not_joined', 'The joiner was marked as not joining; a new offer needs a new application.'],
        ['offer_reference_taken', 'The offer id already belongs to another employee.'],
        ['employee_linked_to_other_candidate', 'The earlier employee HR chose is linked to another candidate.'],
        ['unknown_employee', 'A separation names an application HumIQ has no employee for: only a person handed over and joined can be separated.'],
        ['employee_mismatch', 'A separation names another employee code than the one HumIQ gave that application.'],
        ['not_employed', 'A separation names someone who is not employed here (not joined yet, or already exited).'],
        ['separation_pending', 'Another separation of the same employee already waits for HR.'],
        ['already_approved', 'HR has already opened the exit for this separation: it can only be withdrawn in HumIQ.'],
        ['invalid_payload', 'A field is malformed (the message names it).'],
        ['needs_review', 'Parked for HR: a value to map, a possible returning employee or duplicate, or a missing joining date. Nothing to resend: HR answers and HumIQ applies it.'],
    ];

    /** @param  string|null  $host  the HumIQ address (default: this installation's APP_URL) */
    public static function markdown(?IntegrationSystem $system = null, ?string $receiverUrl = null, ?string $host = null): string
    {
        $base = rtrim($host ?? (string) config('app.url'), '/').'/api/v1';
        $code = $system?->code ?? '{connection-code}';
        $events = implode("\n", array_map(fn (string $t) => '| `'.$t.'` | '.self::EVENT_NOTES[$t].' |', RecruitmentHandOvers::EVENT_TYPES));
        $webhooks = implode("\n", array_map(fn (string $t) => '| `'.$t.'` | '.self::WEBHOOK_NOTES[$t].' |', RecruitmentConnections::WEBHOOK_EVENTS));
        $http = implode("\n", array_map(fn (array $e) => "| {$e[0]} | `{$e[1]}` | {$e[2]} |", self::HTTP_ERRORS));
        $processing = implode("\n", array_map(fn (array $e) => "| `{$e[0]}` | {$e[1]} |", self::PROCESSING_ERRORS));
        $documents = implode(', ', array_map(fn ($t) => '`'.$t.'`', array_keys(RecruitmentDocuments::TYPES)));
        $positions = implode(', ', array_map(fn (string $f) => "`{$f}`", RecruitmentOffer::POSITION_FIELDS));
        $rows = OnboardingDetails::MAX_ROWS;
        $sections = implode("\n", array_map(fn (string $s) => "  - `{$s}`: ".implode(', ', array_map(fn (string $f) => "`{$f}`", OnboardingDetails::FIELDS[$s])), OnboardingDetails::SECTIONS));
        $sample = json_encode(self::samplePayload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $webhookSample = json_encode(self::sampleWebhook(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $mastersSample = json_encode(self::sampleMasters(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $receiver = $receiverUrl !== null && trim($receiverUrl) !== '' ? '`'.SafeHttp::redact($receiverUrl).'`'
            : ($system !== null ? 'not entered yet: ' : '').'the URL RecruitmentEdge shows once it has saved the connection (`POST {rms}/api/v1/hooks/humiq/{public key}`)';
        $name = $system?->name ?? 'your recruitment system';

        return <<<MD
# HumIQ connection kit — {$name}

Connect one recruitment system (RMS) to one HumIQ organisation through the HumIQ Integration Hub. There is no shared
database and no database credential: everything goes over HTTPS, signed, per organisation.

## 1. What you need

| Item | Value |
|---|---|
| Base URL | `{$base}` |
| Connection code | `{$code}` |
| Events endpoint | `POST {$base}/integrations/{$code}/events` |
| Event status | `GET {$base}/integrations/{$code}/events/{event_id}` (same API key) |
| Hand-over status | `GET {$base}/integrations/{$code}/handovers/{application_id}` (same API key) |
| Codes to choose from | `GET {$base}/integrations/{$code}/masters` (same API key) |
| API key | shown once when the connection was made (header `X-Api-Key`) |
| Signing secret | shown once when the connection was made (`whsec_…`), signs every request |
| Webhook receiver | {$receiver} |
| Webhook secret | shown once when the connection was made (`whsec_…`), verifies what HumIQ sends |

Order of setup:

1. HumIQ: Integrations → Integration hub → Connect a recruitment system. Leave the receiver URL blank if you do not have
   it yet; the API key, signing secret and webhook secret are shown once.
2. RMS: save the connection with the HumIQ URL, the connection code and the three values; RMS then shows its receiver URL.
3. HumIQ: on the connection page, Add receiver URL. Webhooks made meanwhile were held and go out now, in order.
4. RMS: Test connection.

Lost a secret? Rotate it on HumIQ's connection page (Integrations → Integration hub → the connection): the old one stops
at once and the new one is shown once.

## 2. Request

Headers on every request:

| Header | Value |
|---|---|
| `X-Api-Key` | the connection's API key |
| `Idempotency-Key` | your event id (a repeat with the same body is answered `200` with `duplicate: true`) |
| `X-Correlation-Id` | optional, ≤ 64 characters; HumIQ's audit trail carries it |
| `X-HumIQ-Timestamp` | Unix seconds when you send |
| `X-HumIQ-Signature` | `sha256=` + hex HMAC-SHA256 of `"<timestamp>.<raw body>"` with the signing secret |
| `Content-Type` | `application/json` |

Body (the envelope):

```json
{"event_id": "EVT-…", "event_type": "offer.released", "occurred_at": "2026-12-08T10:00:00Z", "data": { … }}
```

`occurred_at` orders the events of one application: a field is only ever replaced by a newer event.

### Signature in PHP

```php
\$body = json_encode(\$envelope, JSON_UNESCAPED_SLASHES);
\$ts = (string) time();
\$headers = [
    'X-Api-Key' => \$apiKey,
    'Idempotency-Key' => \$envelope['event_id'],
    'X-HumIQ-Timestamp' => \$ts,
    'X-HumIQ-Signature' => 'sha256='.hash_hmac('sha256', \$ts.'.'.\$body, \$signingSecret),
    'Content-Type' => 'application/json',
];
// POST \$body as the raw request body (never re-encode it after signing).
```

### Signature in Node.js

```js
const crypto = require('crypto');
const body = JSON.stringify(envelope);
const ts = Math.floor(Date.now() / 1000).toString();
const signature = 'sha256=' + crypto.createHmac('sha256', signingSecret).update(ts + '.' + body).digest('hex');
await fetch('{$base}/integrations/{$code}/events', {
  method: 'POST',
  headers: { 'X-Api-Key': apiKey, 'Idempotency-Key': envelope.event_id, 'X-HumIQ-Timestamp': ts, 'X-HumIQ-Signature': signature, 'Content-Type': 'application/json' },
  body,
});
```

## 3. Connection test

Send `{"event_id": "<any>", "event_type": "connection.test", "data": {"source": "rms"}}` signed as above. HumIQ checks
the key, the connection, the organisation, the signature and the timestamp, stores nothing, sends no webhook and answers
`200`:

```json
{"data": {"status": "connected", "test": true, "duplicate": false, "event_id": "<any>", "integration": {"code": "{$code}", "name": "…", "kind": "recruitment", "status": "active"}, "checked_at": "…"}}
```

HumIQ's connection page shows the time of the last successful test.

## 4. Events HumIQ takes

| Event | What HumIQ does |
|---|---|
{$events}

Answers: `202` with `{"data": {"id", "event_id", "event_type", "status": "received", "idempotency_key", "correlation_id", "attempts", "received_at", "processed_at", "error", "error_code"}}`;
the event is applied in the background. A repeat of the same event is `200` with `duplicate: true`.

### Payload (`data`)

```json
{$sample}
```

- References are your business codes (candidate, application, offer, requisition), never database ids.
- A candidate field that is absent or `null` is "not maintained": it never clears a value in HumIQ.
- The `position` values are names (or codes) as you show them (one you do not keep is absent or `null`); HumIQ matches them to its own records (saved mappings first, then names and codes, only among the records of the
  company). A value it cannot place is parked for HR, never created and never a permanent refusal.
  `position.codes` (optional, recommended) are HumIQ's own codes of the same values, chosen from the masters list below:
  HumIQ uses them first, so nothing has to be matched by name. An unknown `shift` never holds the hand-over: HR is told.
- `offer.ctc` is the cost to company of one year. `offer.variable_pay` is the part of it that is variable (never more
  than it); `offer.joining_bonus` is paid once and is not in it. Send `"0.00"` for none. `offer.salary_template` is the code
  of the HumIQ salary structure the pay is split by. HR drafts the salary from these and approves it in HumIQ.
- `manager`: `{"employee_code", "email"}` of an existing employee, or `null`.
- `documents`: {$documents} — each `{"type", "file_name", "url", "sha256"}`, optionally with your own `id`, `mime_type`,
  `size_bytes` and `verified` (whether you verified it). HumIQ downloads each link once in the background (public HTTPS
  only, no redirects), checks the size, type and SHA-256 and files it for HR to verify: your `verified` is shown to HR but
  never counts as HumIQ's verification. Salary slips and bank details are never taken. A document that fails never holds
  up the joiner; a different file of the same type later is a new document, the same file again is ignored.
- `onboarding` (optional): what you collected from the candidate, so HR does not ask again. Send it with `candidate.handed_over`
  and with any later event of that application. Sections: `personal` and `statutory` (one object each), `address`,
  `emergency_contact`, `family`, `education` and `previous_employment` (lists, at most {$rows} rows, always sent whole); the fields are:
{$sections}
  Dates are `YYYY-MM-DD`; codes come from `onboarding.options` of the masters list below. What is absent clears nothing. A malformed
  value refuses the event and names its place (`onboarding.family.0.relation`). HumIQ files it on the joiner's profile,
  unverified, and tells HR; what HR corrects stays until you send a different value. Never send bank details.
- `handover` (`candidate.handed_over` only): `{"reference", "handed_over_at", "preboarding_completed_at"}` — your hand-over
  code (required) and when your side's steps were complete.
- `reason` (declined only, optional): a HumIQ not-joining reason code (for example `accepted_other_offer`); otherwise
  `candidate_declined`.

### The codes to choose from

`GET {$base}/integrations/{$code}/masters` (same API key) answers `data` with one list per position field ({$positions})
and `salary_structure`, only what this connection may hire with, and `onboarding`:

```json
{$mastersSample}
```

- `companies`: the codes of the companies a record applies to; `null` = all of this connection's companies.
- `aliases`: your own values HR already mapped to that record.
- A salary structure applies when one of its `versions` covers the joining date, has the offer's currency, has no `company`
  or the hire's, and every field of `applies_to` lists the hire's code. `other_conditions` names the other details (business
  unit, team, …) it is narrowed by, which HR checks. The list carries no component, formula or amount.
- `onboarding.required`: the sections of `onboarding` HumIQ needs before someone may join; `onboarding.required_position`: the position
  fields a hire must have; `onboarding.options`: the values its coded fields take (code → label; plain values for `blood_group` and
  `qualification`). Fill all of these in before you hand a candidate over.
- Refresh it before a hand-over: a code that HumIQ no longer has falls back to the name you send beside it.

## 5. Errors

Over HTTP (the request itself):

| Status | Code | Meaning |
|---|---|---|
{$http}

Error bodies are `{"message": "…", "code": "…"}`. Retry `429` and `5xx`; do not retry the others unchanged.

While applying (the event's `status` becomes `failed` or `needs_review`; read it at the event status URL):

| Code | Meaning |
|---|---|
{$processing}

## 6. Webhooks HumIQ sends

To your receiver, subscribed to:

| Event | When |
|---|---|
{$webhooks}

Envelope (the `id` is the delivery id and stays the same on every retry):

```json
{$webhookSample}
```

Headers: `X-HumIQ-Event`, `X-HumIQ-Delivery` (= body `id`), `X-HumIQ-Timestamp`, `X-HumIQ-Signature`
(`sha256=` + hex HMAC-SHA256 of `"<timestamp>.<raw body>"` with the webhook secret), `X-HumIQ-Signature-Previous` during a
secret rotation, `X-Correlation-Id`. Answer any `2xx` within 10 seconds. HumIQ retries up to 5 times with backoff
(2, 4, 8, 16 minutes), then keeps the delivery as a dead letter until HR replays it; later events about the same employee
wait behind it, so you always receive them in order. A failed delivery never undoes anything in HumIQ.

Where a hand-over stands (for your reconciliation, any time): `GET {$base}/integrations/{$code}/handovers/{application_id}`
answers its status, the joiner's code and lifecycle state, whether HumIQ's joining requirements are met (keys only) and each
document's transfer and HumIQ verification status (with HR's correction note when rejected).

## 7. Who does what

- The joiner is created on the trigger the connection sets: the formal hand-over (`candidate.handed_over`, recommended),
  the acceptance, or the release of the offer. A hand-over is never an employee by itself: HumIQ checks its own joining
  requirements (documents verified by HR, details, preboarding tasks, approval) before HR may mark them as joined.
- HumIQ creates the employee code (the company's code series) and owns the employee record.
- HumIQ never marks anyone as joined on its own: HR does, on the day ("Mark as joined" or "Re-employ").
- Before joining, the joiner is not in payroll. Offered pay is kept for HR as a draft; HR proposes the salary.
- A candidate who matches an earlier employee or someone already employed is parked for HR to decide (rehire or new).
- HR may move the joining date in HumIQ (`employee.joining_date_changed`). A date you send applies only when it differs
  from the last one you sent, so repeating the offer's date (on acceptance, say) leaves HR's date alone: keep the date
  HumIQ sent on your own joining record.
MD;
    }

    private const EVENT_NOTES = [
        'offer.released' => 'Creates the upcoming joiner (pre-boarding) — or keeps the offer until acceptance, when the connection says so. The offer is recorded as released, not accepted.',
        'offer.accepted' => 'Records the acceptance once; creates the joiner when the connection waits for acceptance.',
        'offer.revised' => 'Updates the upcoming joiner: company, location, department, designation, grade, level, employment type and the other position values, manager, joining date, offered pay. Never a second employee.',
        'offer.withdrawn' => 'Marks the upcoming joiner as not joining ("Offer withdrawn by the organisation"). Someone who has joined is never touched.',
        'offer.declined' => 'Marks the upcoming joiner as not joining (your `reason`, else "Candidate declined the offer").',
        'joining.date_changed' => 'Moves the expected joining date (and the onboarding with it). Past, today or to come.',
        'candidate.updated' => 'Updates name, date of birth, gender, personal e-mail and phone, and the `onboarding` details — before joining only.',
        'candidate.handed_over' => 'Your formal hand-over once your steps (selection, acceptance, your preboarding) are complete: records `handover` and creates the upcoming joiner whatever the trigger (an existing joiner is brought up to date), files the `onboarding` details and tells HR. Needs `handover.reference`.',
        'separation.raised' => 'Contract 1.4: a person you handed over has left (`separation` {`reference`, `exit_type`, `last_working_day`, `joined_on`, `days_served`, `alert`, `reason`, `reason_label`, `remarks`, `raised_by`}). HR approves it (the exit opens with no notice, the sign-in ends at once, clearance and the full and final follow) or turns it down: you hear `employee.separation_started` or `employee.separation_rejected`.',
        'separation.withdrawn' => 'Contract 1.4: takes back a `separation.raised` (same `separation.reference`) while HR has not decided it. Refused (`already_approved`) once the exit is open.',
    ];

    private const WEBHOOK_NOTES = [
        'employee.created' => 'The joiner exists (or HR linked an earlier employee: `returning: true`). Carries `employee_id`, `employee_code`, `source: rms`, `external_references`.',
        'employee.joined' => 'HR marked them as joined (or re-employed them). Carries `effective_date` and `joining_date`. `employee_code` is their employee code, made at this moment: until then it is a temporary ID, so match people by `employee_id`.',
        'employee.not_joined' => 'They will not join (HR, or your withdrawal / decline). Carries `not_joined_reason` (code) and its label.',
        'employee.joining_date_changed' => 'The expected joining date moved in HumIQ. Carries `expected_joining_date` and the previous one. Sent also when HR corrects the date of someone who already joined: `joining_date` is then given too.',
        'handover.on_hold' => 'An event of yours is parked. Carries your references and `reasons` [{`code`, `action_by` (`sender`: send it again with the value fixed; `humiq`: HR settles it), `message`}].',
        'handover.rejected' => 'An event of yours was refused (`reason` = its error code, `message`) or given up after retries (`status: given_up`, `reason: processing_failed`).',
        'document.correction_requested' => 'HR rejected a document you sent. Carries `document` {`id`, `type`, `file_name`, `sha256`} and HR\'s `correction`: send a corrected file with your next event.',
        'employee.separation_started' => 'Contract 1.4: an exit opened for a person you handed over: HR approved your separation (`separation.rms_reference`), or it was raised in HumIQ (`origin: humiq`, `rms_reference` null). Carries `separation` {`exit_number`, `rms_reference`, `origin`, `type`, `type_label`, `status`, `last_working_day`, `raised_by`}.',
        'employee.separation_rejected' => 'Contract 1.4: HR did not approve your separation. Carries `separation.rms_reference` and HR\'s `note` for you.',
        'employee.separation_withdrawn' => 'Contract 1.4: the exit was withdrawn in HumIQ; the person stays. Carries `separation.exit_number`.',
        'employee.separation_date_changed' => 'Contract 1.4: the exit\'s last working day moved. Carries `separation.last_working_day` and `previous_last_working_day`.',
        'employee.separation_completed' => 'Contract 1.4: the exit is complete and the employment closed (clearance and the full and final done).',
    ];

    /** @return array<string, mixed> */
    public static function samplePayload(): array
    {
        return [
            'candidate' => ['id' => 'CAN-0001', 'first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Verma', 'date_of_birth' => '1995-03-04', 'gender' => 'female',
                'personal_email' => 'asha.verma@example.com', 'personal_phone' => '+91 98100 00001'],
            'application_id' => 'APP-0001',
            'requisition_id' => 'REQ-0001',
            'offer' => ['id' => 'OFF-0001', 'status' => 'released', 'released_at' => '2026-12-07T09:30:00Z', 'accepted_at' => null, 'expected_joining_date' => '2027-01-04',
                'ctc' => '1200000.00', 'variable_pay' => '200000.00', 'joining_bonus' => '50000.00', 'currency' => 'INR', 'salary_template' => 'STD'],
            'position' => ['company' => 'Acme India Pvt Ltd', 'location' => 'Bengaluru', 'department' => 'Engineering', 'designation' => 'Software Engineer', 'grade' => 'Grade 2', 'level' => null, 'employment_type' => 'Full Time',
                'business_unit' => null, 'division' => null, 'team' => null, 'employee_category' => 'Staff', 'work_mode' => 'Hybrid', 'cost_centre' => null, 'shift' => 'General',
                'codes' => ['company' => 'ACME', 'location' => 'BLR', 'department' => 'ENG', 'designation' => 'SE', 'grade' => 'G2', 'level' => null, 'employment_type' => 'FULL_TIME',
                    'business_unit' => null, 'division' => null, 'team' => null, 'employee_category' => 'STAFF', 'work_mode' => 'HYB', 'cost_centre' => null, 'shift' => 'GEN']],
            'manager' => ['employee_code' => 'EMP00012', 'email' => 'manager@acme.example.com'],
            'onboarding' => [
                'personal' => ['salutation' => 'ms', 'marital_status' => 'married', 'nationality' => 'Indian', 'blood_group' => 'O+', 'is_fresher' => false],
                'address' => [['type' => 'current', 'address_line_1' => '12 Test Street', 'address_line_2' => null, 'city' => 'Bengaluru', 'state_code' => 'KA', 'postal_code' => '560001', 'country_code' => 'IN']],
                'emergency_contact' => [['name' => 'Kiran Verma', 'relation' => 'spouse', 'phone' => '+91 98100 00002', 'alternate_phone' => null, 'email' => null]],
                'family' => [['name' => 'Kiran Verma', 'relation' => 'spouse', 'date_of_birth' => '1994-05-06', 'gender' => 'male', 'phone' => null, 'is_dependent' => true, 'occupation' => null]],
                'education' => [['qualification' => 'B.Tech', 'specialisation' => 'Computer Science', 'institution' => 'Sample Institute', 'board_or_university' => null, 'year_started' => 2014, 'year_of_completion' => 2018,
                    'grade_or_score' => '8.1', 'mode' => 'full_time', 'is_highest' => true]],
                'previous_employment' => [['employer' => 'Example Systems', 'designation' => 'Engineer', 'from_date' => '2018-07-01', 'to_date' => '2026-11-30', 'location' => null, 'reason_for_leaving' => null]],
                'statutory' => ['pan' => 'ABCDE1234F', 'aadhaar_reference' => null, 'uan' => '100200300400', 'pf_number' => null, 'esic_number' => null],
            ],
            'documents' => [['type' => 'offer_letter', 'file_name' => 'offer-letter.pdf', 'url' => 'https://rms.example.com/api/v1/humiq/documents/…(signed, expires)', 'sha256' => str_repeat('0', 64)]],
        ];
    }

    /** @return array<string, mixed> */
    public static function sampleMasters(): array
    {
        return ['data' => ['generated_at' => '2026-12-08T10:00:00+00:00',
            'company' => [['code' => 'ACME', 'name' => 'Acme India', 'legal_name' => 'Acme India Pvt Ltd', 'aliases' => []]],
            'grade' => [['code' => 'G2', 'name' => 'Grade 2', 'companies' => null, 'aliases' => []]],
            'shift' => [['code' => 'GEN', 'name' => 'General', 'companies' => null, 'aliases' => [], 'type' => 'fixed', 'start_time' => '09:00', 'end_time' => '18:00', 'full_day_minutes' => 480]],
            'salary_structure' => [['code' => 'STD', 'name' => 'Standard', 'companies' => null, 'aliases' => [], 'versions' => [
                ['effective_from' => '2026-04-01', 'effective_to' => null, 'currency' => 'INR', 'company' => null, 'applies_to' => ['grade' => ['G1', 'G2']], 'other_conditions' => []]]]],
            'onboarding' => ['required' => ['personal', 'statutory'], 'required_position' => ['designation', 'grade'], 'options' => ['salutation' => ['ms' => 'Ms'], 'gender' => ['female' => 'Female'],
                'marital_status' => ['single' => 'Single'], 'family_relation' => ['spouse' => 'Spouse'], 'qualification_mode' => ['full_time' => 'Full time'], 'state' => ['KA' => 'Karnataka'],
                'country' => ['IN' => 'India'], 'blood_group' => ['O+'], 'qualification' => ['B.Tech']]]]];
    }

    /** @return array<string, mixed> */
    public static function sampleWebhook(): array
    {
        return ['id' => '01JEXAMPLE0000000000000000', 'event' => 'employee.created', 'occurred_at' => '2026-12-08T10:00:05+00:00', 'tenant' => 'acme', 'correlation_id' => 'EVT-…',
            'subject' => ['type' => 'App\\Domain\\Employment\\Models\\Employee', 'id' => 421],
            'data' => ['employee_id' => 421, 'employee_code' => 'ACM00421', 'expected_joining_date' => '2027-01-04', 'source' => 'rms', 'integration' => 'rms',
                'external_references' => ['candidate' => 'CAN-0001', 'application' => 'APP-0001', 'offer' => 'OFF-0001', 'requisition' => 'REQ-0001'], 'external_reference' => 'OFF-0001']];
    }
}
