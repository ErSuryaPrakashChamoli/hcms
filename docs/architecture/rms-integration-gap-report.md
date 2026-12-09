# RMS → HumIQ integration: gap report (before implementation)

Prepared 2026-12-08 on branch `feature/api_interagion_rms_dec_8` (HEAD 819f70f5), by reading both repositories:
HumIQ (`hcms`) and RMS (`RecruitmentEdge`, HEAD 807bce0, HumIQ client added in that commit). The earlier
prompts in `docs/prompts/rms-integration-*.md` were written before either side existed; nothing in them was
assumed to be built.

## What RMS actually sends and expects (from its code)

| Direction | Contract (RMS source of truth) |
|---|---|
| RMS → HumIQ request | `POST {base}/api/v1/integrations/{system_code}/events`, headers `X-Api-Key`, `Idempotency-Key` (= event id), `X-Correlation-Id` (= event id), `X-HumIQ-Timestamp`, `X-HumIQ-Signature: sha256=HMAC(signing_secret, "ts.body")` (`HumiqClient`, `HumiqSignature`). |
| Envelope | `{event_id (uuid), event_type, occurred_at, data}` (`HumiqDelivery::deliver`). |
| Event types | `offer.released`, `offer.accepted`, `offer.revised`, `offer.withdrawn` (also lapsed offers), `offer.declined` (also joining drop-out / no-show), `joining.date_changed`, `candidate.updated`, and `connection.test` from the Test button (`HumiqEventType`, `HumiqClient::probe`). |
| `data` | `candidate {id, first_name, middle_name, last_name, date_of_birth:null, gender:null, personal_email, personal_phone}`, `application_id`, `requisition_id`, `offer {id, status, released_at, accepted_at, expected_joining_date, ctc, currency, salary_template:null}`, `position {company, location, department, designation, grade:null, level:null, employment_type}` (names), `manager {employee_code, email}` or null, `documents [{type, file_name, url, sha256}]` on released/accepted/revised. All references are RMS business codes. |
| Answers RMS understands | 200/201/202 = done (`data.duplicate` or `Idempotent-Replayed: true` = replay); 429/5xx/no answer = retry; anything else = permanent failure showing `{message, code}`. Test button: 2xx **or** `422 unsupported_event_type` = connected. |
| HumIQ → RMS webhooks | `POST {rms}/api/v1/hooks/humiq/{publicKey}`; signature over `X-HumIQ-Timestamp.body` with the webhook secret (previous-secret header accepted); body `id` must equal `X-HumIQ-Delivery`; `event` in body; `ping` acknowledged. |
| Webhook events RMS applies | `employee.created` (needs `employee_id` **and** `employee_code`; `source` absent or `rms`; references `external_references {candidate, application, offer}` or `external_reference`), `employee.joined` (`effective_date`/`joining_date`), `employee.not_joined`, `employee.joining_date_changed` or `joining.date_changed` (`expected_joining_date`/`joining_date`/`effective_date`/`to`). Others → RMS marks its copy failed. |

## Gaps found in HumIQ (verified in code)

| # | Area | Finding | Severity |
|---|---|---|---|
| G1 | Event handlers | No handler for any of the seven RMS event types: the hub answers `422 unsupported_event_type` to every real RMS event. Only `reference.link`, `reference.retire`, `bgv.results` exist. | Blocker |
| G2 | Connection test | `connection.test` is "proven" only by the unsupported-event 422. No real test operation, no last-test time. | High |
| G3 | Creation path | `CreatePreEmployeeAction` resolves masters by code only (RMS sends names), ignores integration mappings and company applicability, does no returning-employee check, sets `offer_accepted_at = now()` even for a released offer, and dispatches no `employee.created`. | Blocker |
| G4 | employee.created | Only `HireEmployeeAction` emits it, without `external_references` and without `source = rms`; the bridge drops array context values. RMS cannot link a candidate. | Blocker |
| G5 | employee.not_joined | Published by the lifecycle bridge (`employee.<state>`) but not subscribable in the webhook catalogue, and carries no reason and no RMS references. | High |
| G6 | Joining-date webhook | No outbound event when a joining date changes. | High |
| G7 | Webhook scoping | Any endpoint subscribed to `employee.*` receives every employee; an RMS endpoint would receive non-RMS hires (RMS rejects them, and it exposes other employees' codes). No per-employee delivery order. | High |
| G8 | Parking | The hub has no "needs review" state: a value that does not resolve can only fail (final) or retry (then dead-letter). | High |
| G9 | Mappings | `IntegrationMappings` cannot map levels, salary structures or managers; its fallback resolves numeric text as a HumIQ id. | Medium |
| G10 | Actors | `UpcomingJoiners::changeJoiningDate/markNotJoining` and `ReturningEmployees::matches` require a signed-in user; no system (integration) actor. | High |
| G11 | Not-joined reasons | No "candidate declined" reason; withdrawn/declined have no mapping. | Low |
| G12 | Kind restriction | Any integration kind may post any registered event type; recruitment events must be refused from non-recruitment systems at receive time. | Medium |
| G13 | Documents | No inbound document transfer (download, SSRF guard, size/type/SHA-256 checks, storage as employee documents). | High |
| G14 | Offer data | No place for offer status, released/accepted times, offered CTC (as draft information) or the RMS position names. | High |
| G15 | Admin | No Connect RMS wizard; the generic Integration hub screens need code, kind, key and endpoint created by hand; no health, needs-review or webhook view per connection. | High |
| G16 | Docs | Contract §5 still "proposed"; no `rms-integration.md`; OpenAPI says nothing about the RMS events or `connection.test`; no connection kit. | Medium |
| G17 | Setup order (found by the live check) | RMS saves its connection only with all three secrets, webhook secret included, and shows its receiver URL afterwards; the Connect wizard required that URL before issuing the webhook secret: neither side could go first. | Blocker |
| G18 | Outbound transport (found on real HTTP) | `SafeHttp` passed `CURLOPT_PROTOCOLS_STR` in Guzzle's `curl` option, which Guzzle 8 refuses before connecting: every webhook, workflow webhook, SSO call and RMS document fetch failed. Tests fake the client, so none caught it. Fixed: Guzzle's `protocols` option, plus a real-handler test. | Blocker |

## Gaps or limits on the RMS side (not changed here: HumIQ repo only)

| # | Finding | Effect |
|---|---|---|
| R1 | RMS sends `date_of_birth`, `gender`, `grade`, `level`, `salary_template` always null. | Grade/level/structure come from HumIQ mappings or HR; draft pay needs HR to pick the structure. |
| R2 | RMS re-links a candidate to a new HumIQ employee only for a **new application**; a second offer on the **same** application after "not joined" is refused by RMS's link rule. | HumIQ parks that case for HR; RMS needs a follow-up to accept the re-link. |
| R3 | RMS's Test button treats `422 unsupported_event_type` as success; after this work HumIQ answers `200` with `status: connected`, which RMS already treats as success. | Compatible; RMS could drop the 422 branch later. |
| R4 | RMS `employee.joined` handling needs an RMS joining record (offer accepted in RMS); a hire HR joins in HumIQ before the candidate accepts in RMS fails on the RMS side until reprocessed there. | Operational note in the kit. |
| R5 (live check) | A joining date HR moves in HumIQ before acceptance is recorded on RMS's link, but the joining RMS creates on acceptance (and its `offer.accepted`) carry the offer's original date. | HumIQ keeps HR's date (an RMS value applies only when RMS changed it); RMS's joining shows the old date until RMS uses the date it recorded. |
| R6 (real HTTP) | `HumiqClient::send()` sets `stream => true` together with a `curl` option. With streaming, Guzzle uses its stream handler, which refuses `curl` options, so every RMS → HumIQ request fails ("Could not reach HumIQ (InvalidArgumentException)"). | **Blocked production.** Fixed in RecruitmentEdge, uncommitted: no `stream`, the pin kept, a 1 MiB answer limit through Guzzle's `progress` option. RMS's general webhooks had the same defect and are fixed too. |

## Plan (implemented in this change set)

1. Hub: `connection.test` operation; `needs_review` state with review questions/answers, reprocess and dismiss; handler kind restriction; subject reference and employee on each event for monitoring.
2. Employment: `RecruitmentHandOvers` service + `recruitment_hand_overs` table (one row per RMS application) used by the seven handlers and by the legacy `pre-employees` endpoint's action; mapping-first resolution with company applicability; returning-employee and duplicate checks; system actor for upcoming-joiner changes; draft-only offered pay.
3. Webhooks: `employee.created` with `source` and `external_references`, `employee.not_joined` with reason, canonical `employee.joining_date_changed`; endpoints bound to an integration receive only its hand-overs, in order per employee.
4. Documents: queued, SSRF-guarded transfer with size/type/hash checks into employee documents (never pay slips or bank details).
5. Connect RMS wizard + connection page; connection kit; docs; OpenAPI; tests.
