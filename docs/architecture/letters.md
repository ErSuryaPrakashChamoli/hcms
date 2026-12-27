# Letters — templates, variables, Word files and signatories

For: engineers changing how HumIQ builds letters. Extends the letter factory of Phase 13 (`phase-13-exit-alumni.md`). Built 2026-10-22.

## What a client can do

- **Write a template in HumIQ**: rich-text editor (headings, alignment, tables, lists) with a **{ } variable picker**. Variables show as chips; `{{ variable }}` typed as text works too.
- **Upload their own Word letter** (.docx): their letterhead, logo, fonts and layout, with `{{ variables }}` typed in Word. Every letter is a filled copy of that file and is issued as a .docx.
- **Salary annexure**: `{{ salary.annexure }}` on a line of its own prints a table of every component, monthly and yearly, with gross salary, employer contributions and CTC. Each component also has its own variables (`{{ salary.basic.monthly }}`, `{{ salary.basic.annual }}`, `{{ salary.basic.name }}`) for a client's own table.
- **Signing authorities** (Letters → Signing authorities): name, designation, company and a signature image. `{{ signatory.signature }}` prints the image; `{{ signatory.name }}` and `{{ signatory.designation }}` print the text.
- **Variables** button beside **New letter template**: every variable with its meaning and an example (search, click to copy), downloadable as a page or a CSV, plus a **sample Word template**.
- **Preview** on each template: the template filled in for one employee, without generating a letter. Approvers can download the **draft** of a letter before it is issued.

## Where things are

| Piece | Purpose |
|---|---|
| `Letters\Support\LetterVariables` | The catalogue: fixed groups (`GROUPS`), plus the tenant's salary components and employee custom fields. The guide, the editor's picker (`mergeTags()`), the template check (`usedIn()`, `extras()`) and the tests read it. |
| `Letters\Services\LetterContext` | Fills every catalogue path for one employee. `snapshot()` is what a `Letter` keeps in `context`. |
| `Letters\Support\HtmlLetter` | Renders a written template. |
| `Letters\Support\DocxLetter` | Checks (`problem`), reads (`text`, `variables`) and fills (`render`) a Word template; builds the `sample()`. |
| `Letters\Support\SalaryAnnexure`, `SignatureImage` | The two block values (a table, an image). They print as plain text where a block cannot go, such as a subject line. |
| `Letters\Models\LetterSignatory` | One default per tenant (saving a default clears the others). `signatureImage()` reads the private file and accepts only PNG and JPEG. |
| `Letters\Services\Letters` | `generate(…, signatory)`, `preview`, `check`, `draft`, `download` / `file` (returns content, name and MIME type), `issue`. |
| Filament | `LetterTemplateResource` (form, Preview, Word file download, `save()`), `LetterSignatoryResource`, `LetterVariablesUi` (guide, CSV, sample), views in `resources/views/filament/letters/`. |

## Schema (`2026_11_05_100001_letter_studio`)

- `letter_signatories` (tenant-owned, audited).
- `letter_templates`: `format` (`html` | `docx`), `file_disk`, `file_path`, `file_name`, `letter_signatory_id`. The migration converts every existing markdown body to HTML (`Str::markdown`), without a version bump.
- `letters`: `format` (`markdown` for letters generated before this change, `html`, `docx`), `file_disk`, `file_path` (the filled .docx), `letter_signatory_id`.
- Files live under `tenants/{id}/letters/{templates|signatures|issued}` on the documents disk. `DataInventory` lists the table, the three file columns and the prefix, so export and deletion cover them.

## Rules

- **Salary comes from the read contract.** `LetterContext` calls `CompensationOutput::forPayroll(employee, day, day)`. The day is the letter date, or the exit date for a leaver. The breakup is `StructureFormulas::preview` with the employee's fixed amounts, parameters and formula attributes, for a full 30-day month. It is an annexure, not a payslip: statutory deductions are left out, and employer PF is the payroll estimate used for balancing to CTC, shown only when the structure balances on `pf_employer`. CTC is always the approved CTC. Amounts print as `number_format(x, 2)`. Words use Indian numbering for INR and `NumberFormatter` spell-out otherwise.
- **Values are escaped.** In a written template the author's HTML is sanitised first (`Str::sanitizeHtml`), then values are inserted with `e()`. Only `SalaryAnnexure` and `SignatureImage` are inserted as HTML, and a block alone in a paragraph replaces that paragraph. In Word files values are XML-escaped.
- **Word run-joining.** Word splits typed text over runs, for spell-check or formatting. `joinRuns` joins a `{{ … }}` only when the tags between its characters are run-level. A variable broken up by a link, field, table, drawing or text box is refused at upload, and the error names it. Every part written is checked to be well-formed XML, so a file Word cannot open is never stored. The table and picture XML declare their own namespaces, so headers and footers can hold them as well as the body. Uploads are refused when they are not a .docx, contain macros (`vbaProject.bin`), or open to more than 30 MB.
- **Sensitive identifiers.** Aadhaar and bank account numbers are offered only masked (last four digits). PAN, UAN, PF and ESIC numbers print in full, because salary and employment certificates carry them.
- **What a letter keeps.** `context` holds only the variables the template used (as printed; dates as `Y-m-d`; the annexure as rows), plus `company` and `letter`. It never holds the signature image or variables the template did not use.
- **Audit.** Generate, approve, reject and issue as before. `preview` records a `VIEW` on the template, once per user, template and employee in ten minutes. `draft` records a `VIEW` on the letter. `download` records a `DOWNLOAD`.
- **Signatures are private.** They are never served by URL: the admin shows the current image inline from the server, and letters embed it as a data URI (HTML) or as a media part (Word).
- **Permissions.** No new keys. `letter.manage` manages templates and signatories; `letter.issue` generates, previews, approves, downloads drafts and issues.

## E-signature (built 2026-12-15)

An issued letter can be sent for e-signature from its page (**Send to employee**: signers in order, the employee too or not, expiry, Review).

| Piece | Purpose |
|---|---|
| `Letters\Contracts\LetterSignatureProvider` | The driver: `available`, `start` (request + ordered signers + the issued file), `refresh`, `cancel`, `callback` (signature checked first), `signedFile`. |
| `Letters\Services\LetterSignatureDrivers` | Picks the driver from `humiq.letters.esign.driver`: `humiq` (default, `HumiqSignatureDriver`), `rest` (`RestSignatureDriver`), `none` (`NoSignatureProvider`, off). A request keeps its own driver. |
| `Letters\Services\LetterSigning` | The rules, the same for every driver: start, sign, decline, cancel, expire, revoke hook, callbacks, signed-copy download. |
| `Letters\Services\SignedLetterPdf` | mPDF: the letter as issued, then the evidence certificate page. Pictures that are not data URIs and external styles are taken out first (no fetch, no server file read). |
| `Letters\Support\LetterSigningTaskSource` | My work / Task inbox: letters waiting for this person's signature now. |
| Filament | `LetterSigningActions` (send, Sign, cancel, check status, signed copy, status panel on the letter), `Pages\SignLetter` (`?signer=`, the signer's own step), My HR letters show the signing status and **Sign**. |
| Schedule | `humiq:letters:esign-expire`, hourly at :10. |
| Callback | `POST /webhooks/esign/{driver}` (outside the web and api groups, like billing webhooks; throttled). |

Schema (`2027_03_10_100001_create_letter_signing_tables`): `letter_signing_requests` (driver, provider reference, status, `document_sha256` at start, expiry, the signed copy's disk/path/`signed_sha256`, `signed_document_id`, certificate JSON, `open_letter_id` unique = one open request per letter) and `letter_signers` (position, kind `user` | `employee`, user/employee, name, e-mail, status, typed name, IP, browser, consent version and text, the hash signed, decline reason). Both in `DataInventory` (documents); the signed copy under `tenants/{id}/letters/signed`.

Rules:

- **Who.** Sending, cancelling and checking need `letter.issue` (no new key). Signers are active users of the tenant, then the employee through their own link (see "Sent to the employee"). Only the signer whose turn it is signs or declines, on their own step; anyone else, in this tenant or another, gets "not found". Signers outside the employee's access scope still reach the letter through their step (the scope is set aside after the identity check; tenancy always applies).
- **What is signed.** `document_sha256` is the SHA-256 of `Letters::file` (the bytes the employee's document was stored from); start refuses if the stored document's hash differs. Every signature recomputes it and a changed letter is refused (audited `signature_refused`).
- **A signature.** The signer's full name typed as recorded (case and spaces ignored) and the consent statement (`humiq.letters.esign.consent`, `consent_version`); the time, IP address and browser are kept.
- **The signed copy.** After the last signature: a new PDF (HumIQ e-sign) or the provider's PDF (external), stored under `letters/signed` and as a new employee document of the letter's type (`source` = `esign`, never superseding the issued document). Its SHA-256 is kept and checked on every download. The issued letter, its file and its document are never changed.
- **Closing.** Declined (with a reason), cancelled (reason; also when the letter is revoked or superseded), expired (hourly, or when someone tries to sign late). A revoked letter's signed copy is archived like its document.
- **Audit.** On the letter, with `metadata.esign`: started (`SUBMITTED`), signed (`APPROVED`), declined (`REJECTED`), cancelled (`CANCELLED`), expired and completed (`STATUS_CHANGE`), signature_refused (`REJECTED`), viewed, signer_download, signed_copy (`DOWNLOAD`); the request and signer rows record their own field changes. No new `AuditAction` cases.
- **HumIQ e-sign** is a simple electronic signature with consent and an evidence trail, not a certificate-based digital signature (no Aadhaar eSign or DSC).
- **The `rest` driver** is a generic REST adapter speaking HumIQ's own contract (see its docblock), inactive until `HUMIQ_ESIGN_REST_BASE_URL` (https), `HUMIQ_ESIGN_REST_API_TOKEN` and `HUMIQ_ESIGN_REST_WEBHOOK_SECRET` are set; calls go through `SafeHttp`; callbacks need `X-ESign-Timestamp` and `X-ESign-Signature: sha256=HMAC(timestamp.body)` within 300 s. It is tested only with `Http::fake` and is not verified against any live provider: a vendor (Leegality, Digio, …) needs a gateway that speaks this contract or its own adapter, tested in the vendor's sandbox.

## Sent to the employee (built 2026-12-27)

**Send to employee** on an approved or issued letter (its page, Employee 360 → Letters, or **Send to employees** on chosen letters) issues it when needed and e-mails the employee a link. It works for every letter type and for people without a sign-in.

| Piece | Purpose |
|---|---|
| `Letters\Services\LetterAcceptance` | The employee's side: the signed link, the consent text, code, accept, decline, the signature picture (decoded and drawn again, blank refused), the signed copy. |
| `Letters\Services\LetterCodes` | The one-time code: 6 digits, 10 minutes, 5 tries, 30 s between sends, 8 an hour. Only a keyed hash is stored; the code is mailed directly and never reaches the delivery log. |
| `Letters\Services\AppointmentAcceptance` | Appointment letters: `holding`, `refused`, `restore`, `unresolved`. |
| `Letters\Services\LetterAuthority` | The signing authority a letter is sent under: who is suggested, whether it can change, its copy on the request, what prints under the letter. |
| `EmployeeLetterController` | `/letters/for/{tenant}/{signer}/{part?}`: signed link, no session. Reads the letter, takes the answer, serves the password-protected copy. |
| `HoldForAppointmentLetter`, `HeldController` | Nothing else opens until the appointment letter is accepted (`/letters/accept-first`). |
| `LetterRefusalTaskSource`, `filament/letters/refusal-alert` | The red alert in the Task inbox and at the top of every page. |

Schema (`2027_03_26_100001_add_letter_acceptance`): `letter_signers` gets the address kind, the signature and the code's hash and times; `letter_signing_requests` gets `acceptance_required` and when access was withdrawn and given back, and by whom. Settings: `humiq.letters.acceptance`.

Rules:

- **Signing authority.** Whoever sends a letter chooses it (suggested: the last one used for this letter, the letter's own, then the default) or, with `letter.manage`, adds one there with name, designation and a signature if there is one. The request keeps its own copy (`2027_03_29_100001`), so later changes never reach a letter already sent. What the letter's text does not print is shown under it, on the employee's page and the signed copy, above the employee's signature. An authority named in the letter's text cannot be changed on sending: **Generate again** takes another.
- **Signing** needs the consent, the recorded full name, a drawn or typed signature and the code. There is no other way for an employee to sign, signed in or not. A letter the employee has signed is not sent to them again.
- **Declining** is offered only for `decline_types` (appointment). Every other type refuses it on the server.
- **The signed copy** is kept unprotected for HR. The employee's (e-mail, link, My HR, documents) is encrypted as it is served; the password is the payslip rule: the first four letters of the name, then the last four of the PAN, or of the employee code without a PAN. The e-mail explains the rule, never the password.
- **An appointment letter holds the workspace** from the moment it is the employee's turn until it is accepted. Expiry keeps the hold; cancelling the request or revoking the letter lifts it.
- **Not accepted:** the sign-in is suspended, every session ends, and everyone with `letter.issue` (and the sender) gets a RED ALERT in HumIQ and by e-mail.
- **Give access back** (`letter.issue`, with a reason) restores the earlier status and sends the letter again. When the letter was replaced, the new one is sent first. Turning the sign-in on any other way leaves the hold in place.

## Not built

- PDF output of letters themselves. A written letter is an HTML page (print to PDF from the browser) and a Word letter is a .docx; only the signed copy of an e-signed letter is a PDF (a Word letter's signed copy prints its text, not its layout).
- Per-template letterhead or logo for written templates (Word templates carry their own).
- Aadhaar eSign / DSC (certificate-based) signatures, and a vendor-specific e-sign adapter.
- Repeating sections in Word, such as one row per family member.
