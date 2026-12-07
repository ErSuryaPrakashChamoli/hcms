# Prompt — RMS → HumIQ: auto-create the joiner when an offer letter is released

Paste everything below the line into a Claude Code session opened in the HumIQ repo.

---

## Goal

We have a separate product, our Recruitment Management System (RMS). When RMS **releases an offer letter**,
the candidate must appear in HumIQ automatically as an upcoming joiner (a real employee record with an
employee code, in pre-joining state). HR then sees them in Upcoming joiners, runs preboarding, and marks them joined on the day.
Setting this up must be easy: an administrator connects RMS in one short wizard, with no developer help.

Work autonomously. Settle open product questions yourself by world-class HCM practice (Workday,
SuccessFactors, Darwinbox, HROne) and record each decision with its reason in the architecture doc.

## Fixed decisions (do not reopen)

1. **No shared database.** RMS never reads or writes HumIQ tables, and HumIQ never reads RMS tables. The connection is
   the existing **Integration Hub**: signed, idempotent events in, signed webhooks out
   (`docs/architecture/integration-contract.md` §3, §5, §6). An architecture test already forbids RMS
   tables/models in HumIQ. Keep it green.
2. **Trigger = offer released** (owner's choice). Each connection has a setting, *Create the joiner when*, set to
   **Offer released** (default) or **Offer accepted**.
3. The joiner is created as **pre-joining** (`LifecycleState::Preboarding`), never as an active or payroll-eligible
   employee. Joining stays an HR action ("Mark as joined"). Nothing from RMS ever finalises pay.
4. HumIQ owns the **employee code**. It comes from the company's employee code series (`EmployeeCodeGenerator`)
   and is returned to RMS. RMS never sends one unless the series is set to manual.
5. **Names first.** RMS may send names *or* codes for company, location, department, designation, grade,
   level, employment type and manager. If a value can't be resolved, the event is **parked for review**, not
   rejected or retried. HR maps the value once, the mapping is stored, and the event is reprocessed.
6. **Never a duplicate person.** Idempotent on the RMS ids. A revised offer for the same candidate updates the same
   joiner. A returning ex-employee is matched (`ReturningEmployees`), and a match not eligible for rehire is parked for HR.

## What already exists (read before writing code)

- `app/Domain/Integration/*`: `IntegrationSystem`, `InboundEvent`, `ProcessInboundEvent` job,
  `Services/InboundEvents` (receive → authenticate HMAC → record → process in one transaction, retry, dead
  letter, audited reprocess), `Contracts/InboundEventHandler`, `Handlers/BgvResultsHandler` (the pattern to copy),
  `Services/IntegrationMappings` (dimension → HumIQ record), `Services/ExternalReferences`, `Support/Signature`,
  `Support/PayloadGuard`, `Support/IpAllowlist`. Handlers are registered in `config/humiq.php` →
  `integration.handlers`.
- Route `POST /api/v1/integrations/{system}/events` (scope `integrations.write`, signed).
- Legacy hand-over `POST /api/v1/pre-employees` + `GET /api/v1/pre-employees/{reference}`
  (`PreEmployeeController`, scopes `rms.write` / `rms.read`) → `CreatePreEmployeeAction`. Keep these working,
  but route them through the same new service so both paths behave the same.
- `app/Domain/Employment/Actions/CreatePreEmployeeAction.php`: Person + Employee (PreEmployee → Preboarding), seat
  via `AssignPositionAction`, line manager via `ChangeManagerAction`. Codes only. Known gaps to fix:
  - it sets `offer_accepted_at = now()` even when the offer is only released;
  - it does not dispatch `employee.created` (only `HireEmployeeAction` does), so RMS never learns the code;
  - it resolves masters by code only and ignores names, integration mappings and company "Applies to";
  - it does no returning-employee check.
- `app/Domain/Employment/Services/UpcomingJoiners.php`: `changeJoiningDate`, `markNotJoining` (reasons incl.
  `offer_withdrawn`, `accepted_other_offer`). These take a `User $actor`, so decide how an integration acts
  (a system actor per integration, audited as `integration:<system code>`) and keep it consistent with `api:<key>` audit sources.
- `app/Domain/Organisation/Resolution/MasterResolver.php` (names → masters, company-aware),
  `app/Domain/Employment/Services/ReturningEmployees.php`, `Onboarding\Listeners\AutoStartOnboarding` (starts
  preboarding plans on entering Preboarding), outbound webhooks (`config/humiq.php` → `enterprise.webhook_events`,
  `WebhookEndpoint`, signed deliveries with retry).
- Filament: `IntegrationSystems` resource (mappings, references, inbound events relation managers),
  `ApiKeys`, `WebhookEndpoints`, `InboundEvents`, `Pages/UpcomingJoiners`.

## What to build

### 1. Recruitment event handlers (Integration Hub)
Register these in `integration.handlers`. They are accepted only from systems of kind `recruitment`, and each runs in the hub transaction:

| Event | Effect in HumIQ |
|---|---|
| `offer.released` | Create the joiner (if the setting is *Offer released*), else store the offer as pending. Update it if one already exists for the candidate. |
| `offer.accepted` | Record `offer_accepted_at`. Create the joiner now if the setting is *Offer accepted*. |
| `offer.revised` | Update position, manager, joining date and offered pay on the same joiner (dated changes, audited). |
| `offer.withdrawn` / `offer.declined` | `UpcomingJoiners::markNotJoining` with `offer_withdrawn` / `accepted_other_offer`. |
| `joining.date_changed` | `UpcomingJoiners::changeJoiningDate`. |
| `candidate.updated` | Update the person's details (name, DOB, gender, personal e-mail/phone) through the People actions. |

Rules: refuse updates once the person has joined (`IntegrationRejected`, clear code). Out-of-order events are
safe: compare the event's `occurred_at` and keep the newest per field. Link RMS ids with `ExternalReferences`
(`candidate`, `application`, `offer`, `requisition`).

### 2. One service, two doors
Create `app/Domain/Employment/Services/RecruitmentHandOver.php` (or a better name), used by both the hub handlers and
`PreEmployeeController`. It handles resolution (mappings → codes → names via `MasterResolver`, respecting
company *Applies to*), returning-employee check, code series, seat, manager, offer fields and events. Fix
the four `CreatePreEmployeeAction` gaps above. Dispatch `employee.created` (with `source = rms`, the external
reference and the employee code) and a new `employee.not_joined` webhook event.

### 3. Parked events ("Needs review")
Add an inbound-event state for "needs review" (not failed, no retries). It covers unmapped names,
a returning employee who is not eligible for rehire, or a company series set to manual. Show it on the connection
page as one list. HR fixes it with one-click answers: map to an existing master (stored as an integration mapping,
so it is asked once), pick the person, or type the code. Then reprocess. Reuse the Match-names look (theme §AA) where it fits.

### 4. Offered pay (draft only)
If the event carries offered CTC and the connection maps RMS salary templates to HumIQ salary structures,
create a **draft** salary assignment for HR review (compensation mapping in contract §4). Never approve it,
never let it reach a payroll run. Without a mapping, keep the offered CTC on the joiner for HR to see.

### 5. Documents (offer letter + candidate files)
`data.documents[]`: `{type, file_name, url (signed, expiring), sha256}`. A queued job pulls each file through
`OutboundUrlGuard` (SSRF), checks size/type/hash, and stores it as an `EmployeeDocument` of the mapped document type
(offer letter → `PREVIOUS_OFFER` or a new `OFFER_LETTER` type) for verification. A failed download never
blocks the joiner; it shows on the joiner's Documents as "Not received".

### 6. Connect RMS (setup wizard)
In Setup → Integrations, add **Connect RMS**, a step wizard in the step-kit look, with a Review outcome card. Its steps:
1. Name + which companies it may hire into.
2. *Create the joiner when* (offer released / offer accepted), invite the joiner to preboarding sign-in (off by default).
3. Creates the recruitment `IntegrationSystem`, an API key scoped `integrations.write` + `rms.read` bound to it,
   and the signing secret. The key and secret are **shown once** with copy buttons.
4. RMS webhook URL + secret for messages back (subscribes `employee.created`, `employee.joined`,
   `employee.not_joined`, joining-date change).
5. **Send test event**: a dry run that resolves a sample offer and shows what would be created, writing nothing.

The connection page then shows: status, last event, Needs review list, mappings, recent events, rotate key/secret,
switch off. Also add a downloadable **RMS connection kit** (Markdown/PDF): base URL, headers, the signature
recipe with PHP and Node snippets, one sample payload per event, the error codes, and the webhooks RMS receives.

### 7. Contract, docs, permissions
- Payload envelope: `{event_id, event_type, occurred_at, data}` (what `InboundEvents::receive` already expects). Document
  `data` for each event in `docs/api/openapi.json` (`php artisan humiq:openapi`, drift check passes).
- New doc `docs/architecture/rms-integration.md` (flow diagram, events, states, decisions with reasons); update
  `integration-contract.md` §5 from "proposed" to built.
- New permission keys go in `config/humiq.php`, then `php artisan humiq:sync-permissions`. Gate the feature behind a
  tenant switch (off by default, on for the Demo Group).

## Tests (Pest; mirror `tests/Feature/Api/PreEmployeeApiTest.php` and the BGV hub tests)
- Offer released → joiner in Preboarding with code from the series, onboarding plan started, `employee.created`
  webhook queued with the code. A replay of the same event → same joiner, `Idempotent-Replayed`. Same key with a different body → 409.
- Setting *Offer accepted*: released creates nothing, accepted creates.
- Revised offer updates the same joiner; withdrawn/declined → NotJoined with the right reason; date change works;
  any update after joining is refused.
- Names, codes and mapped values all resolve. An unknown name parks the event, mapping it and reprocessing creates the joiner,
  and the next event with that name needs no review.
- Returning employee not eligible for rehire → parked. Eligible → linked to the existing person, no duplicate.
- Bad signature / stale timestamp → 401. Key of another tenant or non-recruitment system → 403/404. Company outside
  the connection's companies → refused.
- Offered pay creates a draft assignment only. The joiner is not payroll-eligible.
- Legacy `POST /api/v1/pre-employees` still passes its existing tests.
- The test event writes nothing.

## Working rules
- Follow `CLAUDE.md`, `docs/architecture/` conventions, Laravel Boost guidelines; domain code in `app/Domain/...`,
  `BelongsToTenant` + `Auditable`, never `tenant_id` in forms.
- Screens: short wording only (no helper sentences), wizards in the step-kit look, browse layout not card grids.
- Before Pest: `php artisan config:clear` (cached config makes Pest hit MySQL `hcm`). Run long suites via
  `systemd-run --user`, never parallel Pest in the VS Code scope.
- Do not commit or push. Leave the work uncommitted.

## Stop when
Everything above is built, the new tests and the Integration/Api/Employment/Onboarding suites are green, and
OpenAPI has no drift. Then report: what was built, decisions made (with reasons), files changed, test results,
and anything left open. Do not start other work.
