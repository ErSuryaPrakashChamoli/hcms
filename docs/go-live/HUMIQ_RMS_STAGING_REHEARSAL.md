# HumIQ and RecruitmentEdge: staging rehearsal (category C)

For the owner and the operator who runs it.

**Status on 2026-12-16: not run.** The servers, host names and sign-ins it needs do not exist yet (section 1).

The same journey has passed locally (category B), with two systems on one machine, real HTTP and real queue workers. Its evidence is in `~/.cache/humiq-rms-live2/evidence`. This rehearsal repeats that journey on two separate staging servers, over real HTTPS.

HumIQ does not depend on this rehearsal. It works as an HCM product without RecruitmentEdge. Only the optional RecruitmentEdge connection waits for this rehearsal.

---

## 1. What is missing today

| # | Needed | Today | Who provides it |
|---|---|---|---|
| 1 | HumIQ staging server on a real HTTPS host name | `staging.humiq.one` does not resolve. No HumIQ staging server exists. | Owner / hosting |
| 2 | RecruitmentEdge staging server on a real HTTPS host name | Not confirmed. `staging.recruitmentedge.com` resolves to CloudFront, but nobody has confirmed it is our staging. Nothing was sent to it. | RecruitmentEdge owner |
| 3 | RecruitmentEdge code with contract 1.1 | Final commit `a4b9333` on `feature/dec_14_feature`: `0bec080` (after `92c55d0`, `3735b6d`, `dcadd96`, `b05ee80`, `77875ed` and `2b6b176`, which add the dependency security updates; pushed to `origin/feature/dec_14_feature` on 2026-12-17) plus a comment fixed for Pint (not pushed yet); `origin/main` (`7cbc668`) and `origin/production` (`17274e4`) do not have contract 1.1. | RecruitmentEdge owner: merge, deploy to staging |
| 4 | HumIQ code with the closure fixes | The fixes (a document fetched again through a re-sent hand-over, replay from a list) are in `1f58eb3e` and the final HumIQ commit named in `HUMIQ_RMS_INTEGRATION_ACCEPTANCE_REPORT.md`. Pushed: `origin/production` = `d07b4d45` (2026-12-17); the launch closure's final code `db76ea56` is not pushed yet. | Owner: push, then deploy to staging |
| 5 | Sign-ins on HumIQ staging | None. Needed: an admin who may manage integrations, an HR user, and a second user who approves joining. | Owner |
| 6 | Sign-ins on RecruitmentEdge staging | None. Needed: an admin with `integrations.manage`, and a user with `joining.confirm` and `offers.release` who can approve hand-overs. | RecruitmentEdge owner |
| 7 | Staging mail that never reaches real people | Not set up. | Both owners |
| 8 | Queue worker and scheduler on both servers | Not set up. | Operator |

Do not start until rows 1–8 are done.

---

## 2. Rules for the rehearsal

- Use fictional candidates only, never real people.
- Never point either staging server at a production server or a production database.
- The two systems share no database and no database credentials. They talk only over HTTPS.
- Keep credentials out of tickets, chat and screenshots. Show them only on the screen that issues them.
- Leave out the local-rehearsal settings on both servers:

| Server | Must not be set (or must be `false`) |
|---|---|
| HumIQ | `HUMIQ_OUTBOUND_ALLOW_HTTP`, `HUMIQ_OUTBOUND_ALLOWED_HOSTS` |
| RecruitmentEdge | `HUMIQ_ALLOW_PRIVATE_NETWORK` |

  Staging must prove the real guards: HTTPS only, public addresses only, no redirects.
- Set `APP_ENV=staging` on both servers. Never use `local`.

---

## 3. Set-up

### 3.1 Both servers

| Check | HumIQ | RecruitmentEdge |
|---|---|---|
| Valid TLS certificate on the host name | Yes | Yes |
| Port 443 reachable from the other server | Yes | Yes |
| Queue worker running | `php artisan queue:work` | `php artisan queue:work --queue=integrations,default` |
| Scheduler running every minute | `php artisan schedule:run` (runs `humiq:webhooks:deliver` and `humiq:integrations:process`) | `php artisan schedule:run` (runs `integrations:sweep` for each tenant) |
| Clocks in sync (NTP) | Yes | Yes |

Signed requests older than a few minutes are refused, so the clocks must agree.

### 3.2 HumIQ: create the connection

1. Sign in as the HumIQ admin.
2. Open **Integrations → Connect a recruitment system**.
3. Fill in each step:
   - **Connection**: name "RecruitmentEdge staging", connection code `rms`.
   - **Companies**: the companies it may hire into.
   - **Joiners**: "When the recruitment system hands the candidate over".
   - **Receiver**: leave it empty for now.
4. On **Review**, save. HumIQ shows the **integration code**, the **API key** and the **signing secret** once. Copy them straight into RecruitmentEdge (3.3).
5. Open **Integrations → Recruitment connection**.
6. Under the receiver, choose to set the webhook. HumIQ issues the **webhook secret** first and waits for the URL.
7. Copy the webhook secret into RecruitmentEdge (3.3).

### 3.3 RecruitmentEdge: enter HumIQ's values

1. Sign in as the RecruitmentEdge admin.
2. Open **Administration → HumIQ HRMS → Set up connection**.
3. Enter:
   - **HumIQ URL**: the HumIQ staging address, `https://…`;
   - **Integration code**;
   - **API key**;
   - **Signing secret**;
   - **Webhook secret**.
4. Keep the hand-over checks on:
   - joining confirmed;
   - joining documents submitted.
5. Choose the reason recorded when HumIQ reports "not joined".
6. Save, then **Switch on**.
7. Copy **Webhook URL to enter in HumIQ** from the page.

### 3.4 HumIQ: finish the receiver

1. Back on **Recruitment connection**, paste RecruitmentEdge's webhook URL as the receiver.
2. Check the subscriptions. All seven must be ticked:
   - `employee.created`
   - `employee.joined`
   - `employee.not_joined`
   - `employee.joining_date_changed`
   - `handover.on_hold`
   - `handover.rejected`
   - `document.correction_requested`
3. Map the organisation values RecruitmentEdge sends (company, location, department, designation). Leave one designation unmapped on purpose for step N5.

### 3.5 HumIQ: the joining gate

In **Setup → Workforce → Before joining**, set:

| Setting | Value |
|---|---|
| Mandatory onboarding documents must be verified before joining | On |
| Joining approval | A workflow whose approver is the second HumIQ user |
| Start joining approval | When HR requests it |

In the document types, make two of them mandatory for onboarding: **Signed offer letter** and one **identity proof**.

### 3.6 Test the connection

1. On RecruitmentEdge, press **Test connection**. It must say **HumIQ answered**.
2. On HumIQ, the Recruitment connection health must show **connected**.

---

## 4. The journey

Use four fictional candidates:

| Candidate | Path |
|---|---|
| A | The full journey |
| B | Unknown designation and the joining gate |
| C | Refused, then accepted |
| D | Expired document link |

After **every** row, write down what each system shows as the hand-over status. RecruitmentEdge shows it on the candidate page, and in the Hand-overs section of the HumIQ HRMS page. HumIQ shows it in Recruitment connection → Hand-overs, and on the Upcoming joiners page. The two must agree, as in the "Both show" column.

| # | Action (who, where) | Both show / expected |
|---|---|---|
| 1 | RecruitmentEdge admin: **Test connection** | RMS: "HumIQ answered". HumIQ health: connected. |
| 2 | RMS: release an offer to A; A accepts | RMS outbox: offer events Delivered. HumIQ: hand-over pending, waiting for the formal hand-over. |
| 3 | RMS approver: joining record → **Hand over to HumIQ** | RMS: "Sent to HumIQ", reference `HO-…`. |
| 4 | — | HumIQ: A is an upcoming joiner in **preboarding**, not active. RMS: "Upcoming joiner in HumIQ" after `employee.created`. |
| 5 | — | HumIQ fetched each document **once**. Check the RMS fetch count. |
| 6 | Compare SHA-256 | Same hash on the RMS transfer and the HumIQ document. |
| 7 | HumIQ HR: review A's documents (Upcoming joiners) | Documents **pending**. RMS's own "verified" flag is not trusted. |
| 8 | HumIQ HR: **reject** the identity proof, with a reason | HumIQ: document rejected. |
| 9 | — | RMS receives `document.correction_requested`: candidate document Rejected, with HumIQ's reason. |
| 10 | RMS: upload a corrected file; **Hand over** again | RMS times sent: 2. HumIQ stores the new file only. The rejected file is not sent again. Files already stored are not fetched again. |
| 11 | HumIQ HR: **verify** both documents | HumIQ: verified. |
| 12 | HumIQ HR: request joining approval; approver approves | HumIQ: approval approved. |
| 13 | HumIQ HR: open joining readiness | All requirements met. |
| 14 | HumIQ HR: **Confirm joining** | HumIQ: A joined, on probation or active. |
| 15 | — | RMS receives `employee.joined`: link joined, hand-over Joined. |
| 16 | Next day, or after RMS's read-back | RMS read-back from HumIQ = joined. No mismatch on either side. |

## 5. Negative cases

| # | Case | How to cause it on staging | Pass when |
|---|---|---|---|
| N1 | Same event delivered twice | Not possible from screens. Ask the RecruitmentEdge developer to send an already-delivered event again, with the same id and body. RMS does the same after a lost answer. | HumIQ answers 200 "replayed". No second event, no second employee. |
| N2 | Same event id, different body | Not possible from screens. Ask the RecruitmentEdge developer to send one signed test request | HumIQ answers 409 `idempotency_conflict`. Nothing changes. |
| N3 | Invalid signature | Send one request each way signed with a wrong secret (developer tool or curl) | 401 on both sides. HumIQ audit: signature rejected. Health shows the failure for 24 hours. |
| N4 | Expired document link | For the rehearsal only, set `HUMIQ_DOCUMENT_LINK_HOURS=1` on RMS. Stop HumIQ's queue worker only, keeping its web server and scheduler running. Hand D over and wait over an hour, then start the worker. Press **Fetch again** once. Afterwards set the link lifetime back to 24. | HumIQ shows the fetch failed with a clear message. Fetch again still fails: the link is still expired. Hand D over again from RMS: the fresh link is used and each file is stored once. |
| N5 | Unknown designation | B's position uses the unmapped designation | HumIQ: event "needs review". RMS: "On hold in HumIQ — waiting on HumIQ HR". HR maps it and reprocesses: B becomes an upcoming joiner. |
| N6 | Joining gate not met | HumIQ HR tries to confirm B's joining before verifying documents and before approval | Refused, with the unmet items listed. B stays preboarding. RMS gets no `employee.joined`. |
| N7 | `handover.rejected` | HumIQ admin removes C's company from the connection. RMS hands C over. | HumIQ: event failed. RMS: "Refused by HumIQ — RMS must act". Put the company back and hand over again: C becomes an upcoming joiner. |
| N8 | HumIQ unavailable, then back | `php artisan down` on HumIQ. In RMS, move B's joining date. Wait a few minutes, then `php artisan up`. | RMS retries (1, 2, 4 … minutes) and then delivers once. Both show the new date. |
| N9 | RMS dead letter and retry | For the rehearsal only, set `HUMIQ_MAX_ATTEMPTS=3` on RMS. Keep HumIQ down for about 5 minutes after moving C's date. Afterwards set it back to 10. | RMS shows the event **Failed**. After `up`, the admin presses **Retry**: delivered once, audited, the date applied once. |
| N10 | RMS unavailable, HumIQ dead letter and replay | `php artisan down` on RMS. In HumIQ, move B's and C's joining dates. Wait about 30 minutes: HumIQ tries 5 times (2, 4, 8, 16 minutes). | HumIQ: both deliveries dead-lettered, shown under **Webhook deliveries → Failed**. After `up` on RMS, replay both together (bulk replay). Each is delivered once and audited once. RMS applies each once. Dates match. |
| N11 | Retry or replay never duplicates | Check after N1, N8, N9 and N10 | One employee per candidate. One `employee.joined` for A only. Lifecycle states unchanged by any replay. |

## 6. Evidence to capture

Store it in one folder per run, named with the date and both release commits.

| What | Where from |
|---|---|
| Release commit of each server | `git rev-parse HEAD` on each server |
| Screenshots | For each row of sections 4 and 5: HumIQ Recruitment connection (health, events, hand-overs, webhook deliveries); HumIQ Upcoming joiners; RMS HumIQ HRMS page (event monitoring, hand-overs, outbox); the RMS candidate page |
| HTTP access logs, for the rehearsal window | HumIQ: `/api/v1/integrations/rms/*`. RMS: `/api/v1/hooks/humiq/*` and `/api/v1/humiq/documents/*`. Paths and status codes only. |
| Database extracts, read-only, no secrets | HumIQ: `inbound_events`, `recruitment_hand_overs`, `employees` (rehearsal rows), `employee_documents` (sha256, status), `webhook_deliveries`, `webhook_delivery_attempts`, integration audit events. RMS: `integration_outbox`, `integration_outbox_attempts`, `integration_document_transfers`, `humiq_handovers`, `inbound_webhook_events`, `humiq_employee_links`. |
| Worker and scheduler logs for the window | Both servers |
| Results table | Step, action, HumIQ state, RMS state, pass / fail. Copy the format of section 4. |

Before sharing the folder, search it for the API key, the signing secret and the webhook secret. None may appear.

## 7. Pass criteria

The rehearsal passes only when all of these hold:

1. Every row of section 4 and every case in section 5 passes, on two separate servers over HTTPS.
2. After every acknowledgement, both systems show the same hand-over status.
3. No candidate has more than one employee record. No lifecycle record changed through a retry or replay.
4. Every document HumIQ stored has the SHA-256 RecruitmentEdge sent. HumIQ verified each one itself.
5. Every retry, replay and reprocess is in the audit trail with the person who did it.
6. No secret appears in any log, screenshot or extract.
7. Each rehearsal-only setting (`HUMIQ_DOCUMENT_LINK_HOURS`, `HUMIQ_MAX_ATTEMPTS`, the unmapped designation, the removed company) is set back afterwards.

If anything fails: stop, keep the evidence, and log the defect against the system that showed it. Run the whole journey again after the fix.

## 8. After it passes

- Record the result, the release commits and the evidence folder in `HUMIQ_INTEGRATION_STATUS.md`.
- Switching the connection on in production needs the owner's written approval. That is a separate step.
