# 10. Document transfer specification (RMS → HumIQ)

## Sender (RMS)

Each document in an event's `documents` list:

| Field | Required | Rule |
|---|---|---|
| `type` | yes | `offer_letter`, `resume`, `id_proof`, `photo_id`, `address_proof`, `education_certificate`, `experience_letter`, `relieving_letter`, `photo` (the candidate's photo, kept as their passport-size photograph and shown beside their name). Salary slips and bank documents are refused whatever the type says. |
| `file_name` | yes | Shown to HR (≤ 191 characters kept) |
| `url` | yes | HTTPS, a public address, signed and short-lived (a day is enough); no redirects |
| `sha256` | yes | Hex SHA-256 of the exact bytes served |
| `id` | no | RMS's document id (≤ 191); returned in `document.correction_requested` and the status endpoint |
| `mime_type`, `size_bytes` | no | Shown to HR; HumIQ checks the real bytes itself |
| `verified` | no | Whether RMS verified it: shown to HR, **never** HumIQ's verification |

## Receiver (HumIQ)

1. The event lists each document on the hand-over (`queued`, or `refused` with the reason); the same SHA-256 already
   listed is ignored (a re-sent offer does not duplicate files). Only a hand-over with a joiner fetches documents.
2. After the event's transaction commits, `TransferRecruitmentDocuments` (queue) fetches each queued document through
   `SafeHttp`: public addresses only (DNS pinned, private and link-local ranges refused), no redirects, size limit.
3. Checks: declared SHA-256 = SHA-256 of the bytes; `FileSafety` (extension allowlist and content sniffing).
4. `Documents::store` files it on the private documents disk as the employee's document of the mapped type, status
   **pending**, with `source = rms`, `source_reference` = RMS's id and the computed `sha256`. No notification, no public
   link, the link itself never stored outside the encrypted event payload (purged after the retention window).
5. A failure marks the entry `failed` with a safe message (the link is never shown); HR can retry while the link is
   valid, or upload by hand. A failed document never holds up the joiner.
6. HR verifies or rejects it in HumIQ (the uploader cannot verify). A rejection of an RMS document publishes
   `document.correction_requested` with RMS's id, type, file name, SHA-256 and HR's note.
7. With `employee.joining.require_verified_documents` on, a mandatory onboarding document must be verified in HumIQ
   before the joiner can join, whatever RMS said.

## Status

`GET …/handovers/{application_id}` lists each document's `transfer` (`queued`, `stored`, `failed`, `refused`),
`problem`, `humiq_status` (`pending`, `verified`, `rejected`) and HR's `correction` when rejected.
