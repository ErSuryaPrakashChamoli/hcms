# Prompt — RMS side: send offer events to HumIQ

Paste everything below the line into a Claude Code session opened in the **RMS** repo, after the HumIQ side is built.
Attach the "RMS connection kit" that HumIQ's Connect RMS wizard lets you download (it has the exact payloads).

---

## Goal

When an offer letter is **released** in our RMS, the candidate must appear in HumIQ (our HRMS) as an upcoming
joiner automatically. RMS sends signed events to HumIQ's Integration Hub over HTTPS. RMS never connects to the HumIQ
database, and HumIQ never connects to ours.

Read this repo first: where offers are released, accepted, revised, withdrawn or declined, where joining dates change,
and how candidate details are stored. Then hook the events below into those places. Use the repo's own conventions
and stack.

## Settings (per RMS account / client)
`humiq_enabled`, `humiq_base_url`, `humiq_system_code`, `humiq_api_key`, `humiq_signing_secret`,
`humiq_webhook_secret`. Store the key and secrets encrypted, never log them, and give admins a **Test connection** button.

## Events to send

| When in RMS | `event_type` |
|---|---|
| Offer letter released | `offer.released` |
| Candidate accepts | `offer.accepted` |
| Offer changed after release | `offer.revised` |
| Offer withdrawn by us / declined by candidate | `offer.withdrawn` / `offer.declined` |
| Joining date changed | `joining.date_changed` |
| Candidate edits personal details | `candidate.updated` |

Request: `POST {base}/api/v1/integrations/{system_code}/events`
- Headers: `X-Api-Key`, `Content-Type: application/json`, `Idempotency-Key: <event_id>`,
  `X-HumIQ-Timestamp: <unix seconds>`, `X-HumIQ-Signature: sha256=<hex HMAC-SHA256(signing_secret, timestamp + "." + raw_body)>`.
- Body: `{event_id (uuid, stable per event), event_type, occurred_at (ISO-8601), data}`.
- `data`: `candidate {id, first_name, middle_name, last_name, date_of_birth, gender, personal_email, personal_phone}`,
  `application_id`, `requisition_id`, `offer {id, status, released_at, accepted_at, expected_joining_date, ctc, currency, salary_template}`,
  `position {company, location, department, designation, grade, level, employment_type}` (**names as shown in RMS**;
  HumIQ maps them), `manager {employee_code or email}`, `documents [{type, file_name, url, sha256}]`.
- Document URLs: signed, read-only, expiring after 24 hours or less. Never send files inline or public links.

## Delivery rules
- **Outbox pattern:** write the event to an `integration_outbox` table in the same transaction as the offer
  change. A queued worker sends it, so no event is lost if HumIQ is down.
- Retry on network errors, 429 and 5xx with backoff (1, 2, 4, 8 … max 60 min, 10 attempts). Then mark it **failed** and show it
  on an admin screen with Retry. Do not retry 401/403/409/422. Show the error `code` and `message` HumIQ returns.
- Send events for one offer in order. The same `event_id` on every retry.
- A `202`/`200`/`201` response or `Idempotent-Replayed: true` = done. Store the HumIQ event id.

## Messages back from HumIQ (webhooks)
Add a receiver endpoint for `employee.created`, `employee.joined`, `employee.not_joined`, joining-date changes.
- Verify `X-HumIQ-Signature` over `X-HumIQ-Timestamp + "." + raw_body` with `humiq_webhook_secret` in constant time.
  Reject timestamps older than 5 minutes and dedupe on `X-HumIQ-Delivery`.
- On `employee.created`, store the HumIQ **employee code** on the candidate/offer and show it on the candidate page.
  Mark the candidate *Joined* / *Not joined* from the other events.

## Tests
Signature matches HumIQ's recipe (fixed sample from the connection kit). Each RMS action writes exactly one outbox
event. Retries reuse `event_id`. 4xx stops retrying. Webhook signature and replay checks. Employee code is saved.

## Rules
No HumIQ database credentials anywhere in RMS. No candidate data in logs. Do not commit or push. Stop when it's built
and tested, then report files changed, test results and anything open.
