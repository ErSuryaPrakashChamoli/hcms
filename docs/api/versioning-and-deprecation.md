# API versioning and deprecation policy

Status: 2026-12-14 (HCM programme). Applies to every route under `/api/v1`, the SCIM endpoints and outbound webhooks.

## 1. Versions

- The version is in the path (`/api/v1/…`). A version stays stable: within it, changes are **additive only**.
- Additive (no new version): a new endpoint, a new optional request field, a new response field, a new webhook event,
  a new error `code` for a new situation, a new optional query filter.
- Breaking (needs a new version, `/api/v2/…`): removing or renaming a field or endpoint, changing a field's type or
  meaning, making an optional field required, changing an error status for the same situation, changing authentication.
- Clients must ignore response fields they do not know and must not depend on field order.
- A new major version runs alongside the old one for at least **12 months**.

## 2. Deprecation

A route is deprecated by naming it in `config/humiq.php` → `api.deprecations` (route name → `since`, `sunset`,
`successor`). From then on, until its sunset:

- it works exactly as before;
- every response carries:
  - `Deprecation: @<unix time of since>` (RFC 9745);
  - `Sunset: <HTTP date>` (RFC 8594);
  - `Link: <successor>; rel="successor-version"`;
  - and, when `HUMIQ_API_DEPRECATION_POLICY_URL` is set, `Link: <policy>; rel="deprecation"`;
- each call is logged (`Deprecated API route called`) with the route and the API key's public prefix (never the secret).
  Operators use this log to tell the integrator before the sunset.

**Minimum notice:** the sunset is at least 12 months after `since`. A security fix may shorten it; the reason is
recorded in the decision log and integrators are told directly.

**After the sunset:** the route answers `410 Gone` with `code: gone` and the successor in the message. Removing it is a
separate release, noted in the release notes.

## 3. Deprecated now

| Route | Since | Sunset | Successor |
|---|---|---|---|
| `POST /api/v1/pre-employees` (`api.v1.pre-employees.store`) | 2026-12-14 | 2027-12-31 | Integration Hub: `POST /api/v1/integrations/{system}/events` with `candidate.handed_over` ([rms-handover-contract.md](rms-handover-contract.md)) |
| `GET /api/v1/pre-employees/{reference}` (`api.v1.pre-employees.show`) | 2026-12-14 | 2027-12-31 | `GET /api/v1/integrations/{system}/handovers/{application}` |

Why: the legacy intake was built for recruitment systems before the Integration Hub. The hand-over path is signed, bound
to one connection, idempotent, acknowledged and reconcilable. Both paths end in the same `CreatePreEmployeeAction` and
joining gate, so nothing changes for joiners while the old route lives (decision log D26).

## 4. Webhooks

Webhook events follow the same rules: new events and new payload fields are additive. A payload change that is not
additive gets a new event name, and the old event is sent alongside it for 12 months.
