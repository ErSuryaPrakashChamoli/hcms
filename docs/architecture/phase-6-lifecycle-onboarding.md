# Phase 6 — Lifecycle and Onboarding

Implements blueprint §121 Phase 6: RMS integration, preboarding, onboarding, background
verification, document collection, joining, probation and confirmation. Domains:
`App\Domain\Onboarding`, `App\Domain\Documents`, `App\Domain\Bgv`, `App\Domain\Integration`.

## RMS hand-over and the integration API (§87, §89)

- `routes/api.php` under `/api/v1`, authenticated by tenant API keys (`X-Api-Key: <prefix>.<secret>`).
  Keys are issued from Integrations → API keys with scopes (`rms.write`, `rms.read`, `bgv.write`);
  only a SHA-256 hash of the secret is stored and the plaintext is shown once. `AuthenticateApiKey`
  binds the key's tenant, checks scopes, stamps the audit source as `api:<key name>`.
- `POST /api/v1/pre-employees` → `CreatePreEmployeeAction`: person + employee (`source = rms`,
  `external_reference`, `expected_joining_date`, offer acceptance) + first position resolved from
  codes (company, location, department, designation, level, grade, employment type) + line manager
  by employee code, then lifecycle pre-employee → preboarding. Idempotent on the offer reference.
  `GET /api/v1/pre-employees/{reference}` returns status and onboarding progress.

## Onboarding (§21)

- `onboarding_templates` carry rule-engine conditions and a priority, like policies;
  `onboarding_template_items` define phase (preboarding, day one, first week, 30/60/90 from
  `config('humiq.onboarding.phases')`), type (task, document, form, acknowledgement), owner
  (employee, manager, buddy, HRBP, role, user), due offset and whether mandatory.
- `Onboarding::start()` picks the best template, creates `onboarding_plans` +
  `onboarding_tasks` with due dates from the joining (or expected joining) date and resolved
  owners, writes the timeline and notifies owners. `complete()` / `skip()` enforce ownership or
  `onboarding.manage`, keep the plan's progress, and complete the plan when nothing mandatory is
  open (timeline, `onboarding.completed` event).
- `AutoStartOnboarding` starts a plan when an employee enters preboarding or joins. HR can also
  start one from the Employee 360; the inbox has an "Onboarding tasks" tab.

### IT access items (2026-12)

- Item type `it_access` ("IT access"): the systems to set up are ticked on the item (`onboarding_template_items.it_systems`,
  from Setup → Workforce → IT access `onboarding.it_access.systems`, one per line). Without a role or user owner the item goes
  to the IT role (`onboarding.it_access.role`, default `asset-admin`); due relative to joining like every item.
- Each task keeps one row per system (`onboarding_tasks.it_access`: system, given_by, given_at).
  `Onboarding::recordItAccess()` (owner or `onboarding.manage`, locked) records systems as given, audits each on the plan
  ("IT access: E-mail" pending → given) and completes the task when none is left; "Done" is not offered and no note is kept.
  Never a user name, password or other credential. Inbox action "Access given". Support: `Onboarding\Support\ItAccess`.
- Migration `2027_02_28_100002`. Tests: `tests/Feature/Onboarding/OnboardingItAccessTest.php`.

## Documents (§39, §83)

- `document_types` (seeded per tenant from config: PAN, Aadhaar, passport, address proof, degree,
  relieving letter, payslips, bank proof, offer, BGV consent) and `employee_documents` metadata.
- Files go to the private `humiq.documents.disk` under `tenants/{id}/employees/{id}/…`; the
  path is never exposed and is excluded from audit diffs. Re-uploading a type bumps the version
  and archives the previous one.
- Downloads: authenticated request → policy → `URL::temporarySignedRoute` (10 minutes) →
  `DocumentDownloadController`. Sensitive categories (identity, tax, statutory, medical) log a
  VIEW audit event on download.
- Verification (verify / reject with note) writes the timeline; `documents.expiring` reminders
  come from the daily sweep.

### Restricted document types and retention (documents governance, 2026-12-14)

Closes capability matrix row G ("no category-level access restriction", "no retention schedule for live employees'
documents").

- **Level: the document type**, not the category. Every other document rule already lives on the type (employee may
  view / upload, mandatory, expiry alert, applicability) and every document points to one; a category is only the
  type's grouping label (an option list). A whole category is restricted from the Document types list by filtering on
  it and using the bulk **Access** action.
- **Restricted** (`document_types.access_restricted`, `access_role_ids`, at least one of the organisation's roles):
  a reader (`document.view`, within their access scope) sees the type's documents only while holding one of the roles.
  Nobody else does — not other HR readers, not the Tenant Super Admin (`*` grants no role), not a platform operator, not
  an API key. The employee follows **Employee can view** (on by default), as for every type.
- **Enforced in the query and the policy.** `RestrictedDocumentScope` (global scope on `EmployeeDocument`, the
  `GoalVisibilityScope` pattern) narrows every query of a signed-in person or a job running as one (`ScreenAccess::as`):
  the Employee 360 folder (restricted types are not even listed) and Documents list, card counts, My HR / My profile,
  command search, reports, both "Download all" zips, the People Control Centre count; an API-key request never reads
  them. `EmployeeDocumentPolicy` (`view`, `update`, `verify`, `delete`, `legalHold`) refuses them one by one; the
  download route looks the document up past the scope and refuses (403) and audits an attempt
  (`DOCUMENT_ACCESS_DENIED`, purpose and employee in the metadata), and `Documents::bundle` leaves such a document out
  with the same audit. `DocumentAccess` holds the rule and its per-request answers.
- **System work sees everything.** Console and queue work without a signed-in person, `AccessScope::withoutScoping` and
  business rules lift the scope by name: version numbers and superseding (`Documents::store`, `share`), the joining gate
  (`DocumentRules::currentTypeIds`, `JoiningReadiness`), revoking a letter and unpublishing a share.
- **Retention** per type (`retention_basis` expiry | superseded | upload, `retention_months` 1–1200, `retention_action`
  archive | delete_file; "after a newer version" only deletes the file, the older version being archived already).
  No rule = keep forever, as before. `humiq:documents:retention` runs daily at 03:35 (suspended organisations included,
  like the retention purge) and acts only where **Setup → Core HR → Apply document retention rules daily**
  (`documents.retention.enabled`, default off); `--dry-run` lists the documents due and changes nothing. The Document
  types list's **Retention** action shows counts per type, never names. Each document is re-read under a row lock and
  gets one audit event (`DOCUMENT_RETENTION_ARCHIVED` / `DOCUMENT_FILE_DELETED`, the rule as the reason) inside one
  `BULK_OPERATION` per organisation run.
- **Deleting a file never deletes the record**: the row (title, type, dates, SHA-256, uploader, verifier) is archived
  and stamped `file_deleted_at`, its audit trail stays, and nothing serves it again (download 404, left out of zips).
- **Legal holds.** A document on hold (`legal_hold_at` / `_by` / `_reason`; `document.legal_hold`, with a reason;
  `DOCUMENT_LEGAL_HOLD_PLACED` / `_RELEASED`) is never archived or deleted by retention and cannot be deleted by hand.
  Before each file deletion the organisation's own SaaS.9 legal holds on the `documents` category are re-read under the
  exit lock (`LegalHolds::heldUnderLock`), which stops the run's deletions (invariant 91).
- Leavers' documents follow the same type rules; the platform's tenant-level retention (SaaS.9 offboarding) is unchanged.

## Background verification (§22)

`bgv_cases` (provider, external reference, consent timestamp/document, status, overall result)
with `bgv_checks` per type (identity, address, education, employment, reference, criminal,
document). `Bgv::initiate()` demands consent and blocks a second open case; `recordCheck()`
progresses the case and, once every check is closed, sets the overall result to the worst
individual one, writes the timeline and fires `bgv.completed`. Providers are adapters in
`config('humiq.bgv.providers')` (manual in-house for now); vendors post results to
`POST /api/v1/bgv/cases/{reference}/checks` with a `bgv.write` key.

## Joining, probation, confirmation

- "Mark as joined" on the Employee 360 stamps the joining date and moves pre-employee /
  preboarding → joined → probation.
- `humiq:lifecycle:reminders` (daily 06:00) emits `employee.joining_due`,
  `employee.probation_ending`, `employee.probation_overdue` and `document.expiring` as
  `EmployeeReminderDue` / `DocumentExpiring` events. Windows are tenant settings
  (`employee.joining.reminder_days`, `employee.probation.reminder_days`,
  `documents.expiry.reminder_days`). Notification rules and workflow triggers react; the seeded
  "Probation confirmation" workflow is the manual path, and a workflow on
  `employee.probation_ending` automates it.
- The dashboard's People Control Centre widget shows joiners this week, probations ending and
  overdue, overdue onboarding tasks, open verifications, documents to verify and pending approvals.

### Fixed-term contracts (2026-12)

- A direct contract (`employee_contracts` without an agency) is the fixed-term contract; its end date is the contract end.
  **Extend contract** (contracts list; `ContractExtensions`, permission `employee.contract_extend`, HR manager and HR admin)
  takes a new end date after the current one, a reason and optionally a `contract` letter template. Each extension is a
  `contract_extensions` row (`CEX-000001`; effective_from = previous end + 1, effective_to = new end), audited, on the
  timeline, and never deleted; once extended, the end date changes only through extensions.
- Setting `employee.contract.extension_requires_approval` (off): the extension waits; a workflow on
  `employee.contract_extension_requested` decides it, else the Approval Center (kind `contract_extension`; never the
  requester or the employee). One open extension per contract (`open_key`). A letter is drafted through `PolicyLetters`.
- `humiq:contracts:expiry-alerts` (daily 06:30) alerts HR in scope with `employee.contract_extend` and the line manager
  (in-app + e-mail) `employee.contract.expiry_alert_days` (30; 0 = off) before a contract ends, once per contract and end
  date; renewed contracts and leavers are skipped; event `employee.contract_expiring` (workflow trigger). Nobody is exited
  automatically. Migration `2027_02_28_100001`. Tests: `tests/Feature/Employment/ContractExtensionsTest.php`.

## Permissions

`onboarding.{view,manage,act}`, `document.{view,upload,verify,delete,types}`, `bgv.{view,manage}`,
`api_key.manage`. Employees get `onboarding.act`; managers `onboarding.view/act`.

## Not in this phase

- Employee self-service preboarding (the candidate filling their own data) waits for the
  employee portal (Phase 12); today HR captures on their behalf and the checklist tracks it.
- Real BGV vendor drivers and e-signature (§22, §40) arrive with the Integration Hub.
- Virus scanning of uploads (§82) is an infrastructure task on the storage disk.

## Tests

`tests/Feature/{Api,Onboarding,Documents,Bgv,Lifecycle}` and
`tests/Feature/Admin/OnboardingPagesRenderTest.php`: key auth and scopes, pre-employee creation
and idempotency, code validation, tenant isolation, revocation; template selection, task
generation, ownership, progress, auto-start, cancel; private storage, versioning, verification,
signed downloads and sensitive access audit, expiry sweep, deletion; BGV consent, aggregation,
vendor callback, close; reminder events feeding rules and workflows; page renders, inbox
completion, mark-joined and key issuance.
