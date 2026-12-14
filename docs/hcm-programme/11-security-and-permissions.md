# 11. Security and permission model (intake and RMS)

## Tenancy and scope

- The signed-in user or the API key sets the tenant before any query; tenant-owned models are scoped fail-closed.
- Users see employees within their access scope. System processes (inbound event handlers, the document job, webhook
  targeting, joining readiness) read across scope explicitly with `AccessScope::withoutScoping`, so a result never
  depends on who pressed a button.

## Permissions involved

| Action | Permission / scope |
|---|---|
| Hire (form) | `employee.create` (+ `employee.sensitive.update` for identity and bank, `employee.lifecycle` for a starting state) |
| Upload employees | `employee.import_export`; approval per `ImportGovernance` |
| Mark as joined, request joining approval | `employee.lifecycle` (policy `transition`) |
| Verify or reject a document | document review rights; the uploader can never verify their own upload |
| Approve a joining | The joining workflow's step assignees (Workflow engine) |
| Connect / change a recruitment system | `integration.manage` + `api_key.manage` + `webhook.manage` (all three) |
| Change the joining requirements | Setup → Workforce (settings permission) |
| API: hire / lifecycle | key scope `employees.write` |
| API: send recruitment events | key scope `integrations.write`, key bound to that connection |
| API: event status, references, hand-over status | key scope `integrations.read`, key bound to that connection (403 otherwise; 404 for another tenant) |

## Inbound (RMS → HumIQ)

| Control | Implementation |
|---|---|
| Authentication | API key (hashed at rest), bound to one connection |
| Integrity and replay | `X-HumIQ-Signature` = HMAC-SHA256(signing secret, `timestamp.body`), verified before the body is read; timestamp window (300 s default); idempotency per connection (same key + different body = 409) |
| Authorisation | Event types limited to the connection's accepted list and to recruitment connections; companies limited to the connection's list |
| Data handling | Payload encrypted at rest and purged after the retention window; offered pay encrypted and masked in audit; no master data ever created from RMS values |
| Errors | Specific codes, no stack traces; dead-letter acknowledgements never carry exception text |

## Outbound (HumIQ → RMS)

| Control | Implementation |
|---|---|
| Integrity | Signed with the webhook secret (`X-HumIQ-Signature`, rotation with a grace period) |
| Targeting | A receiver bound to a connection hears only that connection's joiners and its own acknowledgements |
| Minimisation | `PayloadGuard` strips secrets, identity numbers, bank and pay fields; acknowledgements carry references only |
| Document links | HumIQ fetches from RMS through `SafeHttp` (public addresses, pinned DNS, no redirects); HumIQ never exposes a public link to a stored file |

## Trust boundary for verification

RMS's statements are data, not decisions: its `verified` flag is shown to HR and recorded as `source_status`; HumIQ's
own document status starts at *pending*. Only a HumIQ user (not the uploader) verifies, and the joining gate can require
it. An RMS hand-over never makes anyone an employee.

## Separation from RMS

No shared database, no database credential in either system, no direct read or write, no shared storage. The only
coupling is the HTTPS contract and three per-connection secrets (API key, signing secret, webhook secret), each shown
once and rotatable.

## Product-wide fixes in this programme (M3)

| Finding | Control now |
|---|---|
| S1 API key scopes | `ApiKeys::beyond`: each scope needs the issuer's matching permissions (`humiq.api.scope_permissions`); the key form greys out scopes beyond the signed-in user; rotation keeps scopes |
| S2 False "sent" | Channels marked `NoProvider` record `not_sent` with the reason; pickers say "not set up" |
| S3 Leaver access | `Exits::endAccessAfterLastDay` (daily) ends sign-in after the last working day; existing sessions end at the next request (`EnsureSessionIsValid`); withdrawal or a later last day gives it back |
| S4 Exports | `ReportExports::export` checks `analytics.export` / `analytics.manage` for every caller; birthday and anniversary downloads audited |
| S5 Integration reads | Event, reference and hand-over status lookups only with the key bound to that connection |

