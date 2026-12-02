# HumIQ training library: accuracy register

**For:** reviewers who need to check that what the decks say is true, and maintainers who must update the decks when
the product changes. **Prepared:** 21 October 2026, application commit `72c96a73` (branch
`feature/oct_20_humiq_phase_1`), training database `hcm_training_showcase` (fictional data). **Updated:** 1 December
2026, after every screenshot was recaptured from the renamed product (HumIQ) on a freshly seeded disposable
`hcm_training_showcase` database; rows below were re-checked against the new pictures (fixed defects are marked FIXED).
**Updated:** 2 December 2026, after that day's application fixes: F44 and the document self-verify error re-captured
(rows C9, D3), and the Deck 4 / Deck 6 form pictures with stale callout boxes re-shot with numbered callouts.

Every material claim in the 12 decks is listed here with its evidence. Screenshot evidence refers to files in
`screenshots/` (details in `SCREENSHOT-INVENTORY.md`). "Code" means the claim was confirmed by reading the named file at
commit `72c96a73`. "Doc" means a repository document. No credential or secret value appears in this register.

**Status labels** (as used on every slide): VERIFIED IN RUNNING APPLICATION · IMPLEMENTED BUT NOT VERIFIED END-TO-END ·
AVAILABLE ONLY AFTER CONFIGURATION · DISABLED BY SAFETY OR COMMERCIAL GATES · INCOMPLETE · NOT IMPLEMENTED · UNABLE TO VERIFY.

## 1. Product status and scope

| # | Claim (as stated in the decks) | Status | Evidence | Decks |
|---|---|---|---|---|
| A1 | The release gate is NO-GO; 10 of 14 gates are blocked and 1 fails; re-verified 2 Dec 2026 | — (gate wording: BLOCKED) | Doc: `docs/saas/SaaS-Final-Release-Gate.md` (Decision; Gates table; Re-verification log) | All |
| A2 | HumIQ is not yet generally available | — | Doc: release gate; `docs/reports/implementation-status.md` release context | All |
| A3 | Public signup, live payments and tenant deletion are switched off | DISABLED BY SAFETY OR COMMERCIAL GATES | Screenshots `platform-admin/95-pl-10-signups`, `95-pl-19-payments`, `95-pl-24-offboarding`; Doc: release gate rows 9–11 | 4, 5, 8, 9, 10 |
| A4 | Commercial plans, subscriptions and entitlements run in shadow mode: nothing enforced or billed; no plan or price shipped | DISABLED BY SAFETY OR COMMERCIAL GATES | Screenshots `95-pl-11` to `95-pl-20`; Doc: `docs/architecture/saas-4-plans.md`, `saas-6-subscriptions.md` | 5, 9 |
| A5 | Statutory rules: 62 rule versions, none verified (11 in review, 51 draft); payroll finalisation blocked; jurisdictions without rules (USA, UK, EU) blocked | INCOMPLETE | Screenshots `hr-admin/60-stat-01`, `60-stat-02`, `60-pay-06`, `60-pay-09-validate-blocked`, `platform-admin/95-pl-23`; seed log "62 rule version(s) are not VERIFIED"; Doc: release gate row 5 | 3, 4, 5, 7, 9, 10, 11, 12 |
| A6 | The training screens come from a disposable database with fictional people; no application file or setting was changed for the training (the only switch turned on was employee import for Demo Group, by the operator with a reason) | — | Training work touches only `docs/presentations/`; README; `SCREENSHOT-INVENTORY.md` environment table | All |
| A7 | No native mobile app; responsive web only | NOT IMPLEMENTED | Doc: `docs/reports/feature-inventory.md` (Channels) | 1, 9, 10 |
| A8 | Contact details, prices, hosting region and service levels are not stated in the repository | UNABLE TO VERIFY | Doc: `docs/reports/documentation-gaps.md` §5 | 1, 9, 11 |

## 2. Workflows executed in the training environment

| # | Claim | Status | Evidence | Decks |
|---|---|---|---|---|
| B1 | Employee requests leave from Home in a six-step wizard with a Before → After preview and a Review step (21–22 Dec 2026 = 2 working days; CL 5 → 3) | VERIFIED IN RUNNING APPLICATION | `employee/10-leave-04-form-completed`, `10-leave-04b-review`, `10-leave-05-submitted`; script `tools/capture/10-leave-flow.mjs` | 1, 9, 11 |
| B2 | Earned leave is offered during probation but refused at Submit request: "Earned leave is not available during probation." | VERIFIED IN RUNNING APPLICATION | `employee/10-leave-03-policy-refusal` | 1, 7, 11 |
| B3 | Manager decides in the Approval Center with reason, team overlap and balance; reject needs a reason | VERIFIED IN RUNNING APPLICATION | `manager/10-leave-07` to `10-leave-12` | 1, 2, 9, 11 |
| B4 | Employee sees Approved / Reviewed by; balances and the append-only ledger update | VERIFIED IN RUNNING APPLICATION | `employee/10-leave-13` to `10-leave-15`; Code: `LeaveLedgerEntry` (append-only) | 1, 11 |
| B5 | Check-in from Home; missed-punch correction in a five-step wizard; manager approval reprocesses the day; HR manual punch and Process day ("21 employee(s) processed for 2026-11-26") | VERIFIED IN RUNNING APPLICATION | `employee/20-att-*`, `manager/20-att-*`, `hr-admin/20-att-*`; script `20-attendance-flow.mjs` | 1, 2, 3, 4, 7, 11 |
| B6 | The corrected day (Thu 26 Nov 2026) shows Present 09:05–18:10, 8:05 worked, with no exception | VERIFIED IN RUNNING APPLICATION | `employee/20-att-16-my-attendance` (second row; its recorded callout marks the first row, so the slides show no marker) | 1, 11 |
| B7 | Hire wizard (a page with up to 12 steps) refuses a definite duplicate person ("This person already exists…") and shows an Employee hired outcome page; onboarding starts automatically | VERIFIED IN RUNNING APPLICATION | `hr-admin/50-hire-01` to `50-hire-07`; `client-onboarding/90-onb-38` to `45` | 3, 4, 7, 11 |
| B8 | Change manager is a three-step guided change with Before → After and a reason; history is kept | VERIFIED IN RUNNING APPLICATION | `hr-admin/50-chg-05` to `08` | 3, 4 |
| B9 | Only employed people can be chosen as line managers; a hire can start in probation and be chosen at once | VERIFIED IN RUNNING APPLICATION | `client-onboarding/90-onb-43`, `90-onb-44-hire-with-manager` | 4 |
| B10 | Compensation change needs four different people; the reviewer is not offered Approve | VERIFIED IN RUNNING APPLICATION | `hr-admin/62-comp-*`, `security-compliance/62-comp-07` | 3, 8, 11 |
| B11 | (Removed 1 Dec 2026) Compensation cannot be proposed for an alumni employee: not recaptured, no longer shown | UNABLE TO VERIFY | — | — |
| B12 | Payroll: Recalculate is refused until the Run payroll steps before the run are finished; Validate refused ("5 employee(s) have blocking exceptions…") | VERIFIED IN RUNNING APPLICATION | `hr-admin/60-pay-03`, `60-pay-08`, `60-pay-09` | 3, 6, 7, 9, 10, 11 |
| B13 | Starter report run and CSV export; the export is recorded in Change history | VERIFIED IN RUNNING APPLICATION | `analytics/80-ins-06`, `80-ins-07`, `80-ins-10` | 8, 11, 12 |
| B14 | Ask HumIQ answers "What is our attrition?" with 8.5% and its source; the external language model is off by default | VERIFIED IN RUNNING APPLICATION | `analytics/80-ins-17-ask-humiq`; feature flag `ai.llm` off (`client-onboarding/90-onb-87`) | 9, 10, 12 |
| B15 | Platform operator provisions a tenant in a four-step wizard; the first administrator is invited and activates; a used invitation link is refused; a slug in use is refused on step 1 | VERIFIED IN RUNNING APPLICATION | `client-onboarding/90-onb-01` to `12`; script `90-onboarding-a/b` | 4, 5, 7, 11 |
| B16 | Creating a company also creates a primary legal entity and a principal establishment | VERIFIED IN RUNNING APPLICATION | Fork D observation during `90-onboarding-c-org`; lists `90-onb-19`, `90-onb-21` show two entries | 4 |
| B17 | Leave policy: saved as a draft ("None published"), entitlements set on the draft version, Publish draft with an effective date and reason | VERIFIED IN RUNNING APPLICATION (published state not captured: the 90-onb-72 capture shows a 404 page and is not used) | `client-onboarding/90-onb-68` to `71` | 4 |
| B18 | A statutory registration must belong to an establishment ("A EPF establishment code registration belongs to an establishment.") | VERIFIED IN RUNNING APPLICATION | `client-onboarding/90-onb-76a` | 4 |
| B19 | Audit chain verification: "Chain intact: 639 events verified" (Northwind) | VERIFIED IN RUNNING APPLICATION | `client-onboarding/90-onb-90-audit-verified` | 4, 8, 9, 11 |
| B20 | Operator suspends a tenant: users get the generic sign-in message; reactivation restores access; both audited with reasons | VERIFIED IN RUNNING APPLICATION | `platform-admin/95-pl-06` to `09`, `95-pl-37` | 5, 7, 8, 11 |
| B21 | Legal hold placed; release needs a second operator and stays pending with one operator | VERIFIED IN RUNNING APPLICATION (placement); AVAILABLE ONLY AFTER CONFIGURATION (release) | `platform-admin/95-pl-26`, `27`, `33`, `34` | 5, 8, 10 |
| B22 | Operators enter a tenant with a reason and a ticket; access ends after 60 minutes | VERIFIED IN RUNNING APPLICATION | `platform-admin/95-pl-35`, `95-pl-36` | 5, 6, 8 |
| B23 | Password reset: neutral answer, single-use link, other sessions ended | VERIFIED IN RUNNING APPLICATION | `support/99-sup-02` to `06`; Code: `app/Domain/Identity/Services/PasswordResets.php` | 7, 8, 11 |
| B24 | Markedge's internal workforce runs in an ordinary tenant; its HR cannot open the platform pages | VERIFIED IN RUNNING APPLICATION | `internal-operations/96-int-*` | 6, 8 |
| B25 | Letters: the requester cannot approve ("The person who requested a letter cannot approve it."); a second HR person approves and issues; the employee sees it in My letters | VERIFIED IN RUNNING APPLICATION | `security-compliance/52-let-04`, `hr-admin/52-let-06`, `employee/52-let-07` | 3, 8, 11 |
| B26 | HR queue: Take it, Reply, Resolve; the employee sees Resolved (My HR tickets opens with a status filter that hides Resolved) | VERIFIED IN RUNNING APPLICATION | `hr-admin/52-tkt-03` to `05`, `employee/52-tkt-06`, `07` | 3, 11 |
| B27 | Exit: clearance refuses the asset stage while assets are in custody; F&F calculated (net -31,008.76 after a 43-day notice shortfall recovery), approved and paid; exit completed; alumni profile | VERIFIED IN RUNNING APPLICATION | `hr-admin/70-exit-*` | 3, 9, 11 |
| B28 | Alumni portal: a former employee signs in and requests a document; HR verifies identity before issuing (first live verification) | VERIFIED IN RUNNING APPLICATION | `employee/70-alumni-01` to `03`, `hr-admin/70-alumni-04` | 3, 11 |
| B29 | A transfer effective the day the current position started is refused ("must start after the current one (2026-11-30)"); an earlier date is refused ("positions cannot overlap"); no transfer was completed in the capture | VERIFIED IN RUNNING APPLICATION | `hr-admin/50-chg-04-transfer-refused-same-day`, `50-chg-04b-transfer-done` (shows the second refusal despite its name) | 3 |
| B30 | Tenant HR Admin and HR Manager see different Employee 360 Profile areas (Statutory, Bank & payment and Government IDs only for the former) | VERIFIED IN RUNNING APPLICATION | `security-compliance/50-sec-01-360-profile-tenant-hr-admin`, `50-sec-02-360-profile-hr-manager` | 3, 8 |
| B31 | Employee self-service executed: HR request raised, goal check-in (55% → 70%), self review submitted, course started, policy and announcement acknowledged, feedback sent, investment declaration saved as a draft | VERIFIED IN RUNNING APPLICATION | `employee/30-self-*` | 1, 11 |
| B33 | Employee import works end to end once the operator switches it on: upload, inspect, map ("Mapping saved"), validate ("3 valid, 0 with errors, 0 to review"), approve, run ("Created 3, updated 0, skipped 0, failed 0") | VERIFIED IN RUNNING APPLICATION (after configuration) | `hr-admin/75-imp-01` to `75-imp-10`; `client-onboarding/90-onb-91` to `96` | 3, 4, 7, 8, 11 |
| B32 | Manager actions executed: one-on-one scheduled, feedback shared | VERIFIED IN RUNNING APPLICATION | `manager/40-team-13` to `16` | 2 |

## 3. Controls and safeguards

| # | Claim | Status | Evidence | Decks |
|---|---|---|---|---|
| C1 | Platform operators must enrol MFA (forced set-up) | VERIFIED IN RUNNING APPLICATION | `platform-admin/02-mfa-setup-required`; Code: `config/humiq.php` `platform_mfa_required` (default true), `EnforceAccountSecurity` | 5, 8 |
| C2 | Tenant MFA is Optional unless the security policy requires it | VERIFIED IN RUNNING APPLICATION | `security-compliance/85-sec-01-security-policy`; Code: `security.mfa_required` default false | 4, 8 |
| C3 | Sign-in failures use one generic message for every cause | VERIFIED IN RUNNING APPLICATION | `support/99-sup-01`, `99-sup-08`, `platform-admin/95-pl-08` | 5, 7, 8 |
| C4 | Tenant scoping fails closed; bypass only in allow-listed platform services (architecture tests) | IMPLEMENTED BUT NOT VERIFIED END-TO-END (code and tests; no independent review) | Code: `TenantScope`, `TenantContext`; `tests/Feature/Architecture/ArchitectureTest.php`; Doc: architecture contract §1 | 8, 10 |
| C5 | Access is layered: role, organisation scope, relationship scope, field protection | VERIFIED IN RUNNING APPLICATION (scope screens, refusals) | `security-compliance/85-acc-06b`, `85-acc-08-role-readonly-hr-admin`; Doc: architecture contract §6 | 2, 3, 8, 10 |
| C6 | Only a Tenant Super Admin edits role permissions; for a Tenant HR Admin the Roles list is read only and rows do not open (F5) | VERIFIED IN RUNNING APPLICATION | `security-compliance/85-acc-08-role-readonly-hr-admin`, `85-acc-09-role-permissions-edit` | 4, 7, 8 |
| C7 | Sensitive fields need *.sensitive.* permissions and are masked and encrypted | IMPLEMENTED BUT NOT VERIFIED END-TO-END (configuration and code; masking not shown with real identifiers) | Code: `config/humiq.php` `data_classification`; ArchitectureTest "masks every highly sensitive attribute" | 3, 8, 10 |
| C8 | Audit events are append-only and hash-chained; the event page has Who and where and Integrity sections (collapsed in the current captures) | VERIFIED IN RUNNING APPLICATION (chain verified: B19) | `security-compliance/80-ins-11`, `80-ins-11b`; Code: ImmutableBuilder / AuditRecorder | 8, 9, 10, 12 |
| C9 | The document uploader cannot verify the same document: Verify and Reject are switched off for the uploader, with the reason "You uploaded this document, so someone else verifies it." | VERIFIED IN RUNNING APPLICATION (re-captured 2 Dec 2026; the earlier server error is FIXED) | `security-compliance/50-doc-03-uploader-cannot-verify`; Code: `DocumentsRelationManager` (verify / reject disabled for the uploader), `Documents::review` | 3, 7, 8, 11 |
| C10 | Every queued job carries its tenant (TenantAwareJob) | IMPLEMENTED BUT NOT VERIFIED END-TO-END (architecture test; no worker runs locally) | `ArchitectureTest` "makes every queued job tenant-aware" | 10 |
| C11 | Workflow instances keep the version they started on | IMPLEMENTED BUT NOT VERIFIED END-TO-END | Doc: architecture contract §8; versions screen `client-onboarding/85-wf-03` | 4, 10 |
| C12 | Statutory rates are data, never PHP; payroll consumes attendance and leave outputs | IMPLEMENTED BUT NOT VERIFIED END-TO-END | `ArchitectureTest` "makes payroll consume attendance and leave outputs…" | 10 |
| C13 | No RecruitmentEdge / RMS dependency; recruitment hand-over only through the Integration Hub or POST /api/v1/pre-employees | IMPLEMENTED BUT NOT VERIFIED END-TO-END | `ArchitectureTest` "never acquires a hard RecruitmentEdge / RMS dependency"; Doc: `integration-contract.md` §5; `docs/api/openapi.json` | 10 |
| C14 | Tenant data export is encrypted and passphrase-protected | IMPLEMENTED BUT NOT VERIFIED END-TO-END (dialog only; generation not run) | `security-compliance/85-sec-07`, `platform-admin/95-pl-32`; Doc: `saas-9-offboarding.md` §5 | 5, 8, 10 |
| C15 | No retention policy is in force; nothing is deletable until Markedge decides (D-8) | AVAILABLE ONLY AFTER CONFIGURATION | `platform-admin/95-pl-28-retention-policies` | 5, 8 |
| C16 | Backup and DR proven locally only; target-environment DR not verified | UNABLE TO VERIFY | Doc: release gate row 7; `SaaS-11-Backup-and-DR-Test-Report.md` | 8, 11 |
| C17 | Rollback: restore the backup after an interrupted migration; never re-run blindly | — (runbook) | Doc: `SaaS-Final-Deployment-and-Rollback-Runbook.md` §5 | 11 |
| C18 | Accessibility: axe-core WCAG 2.0–2.2 A/AA re-runs at 0 violations; scripted keyboard review; Safari and Android Chrome untested | — (prior evidence) | Doc: `docs/ux/UX-18-Accessibility-Audit.md`; `implementation-status.md` 5.1 | 11 |

## 4. Known defects and limits shown in the decks

| # | Defect or limit | Status | Evidence | Decks |
|---|---|---|---|---|
| D1 | F25: employee import Map columns failed ("Undefined variable $svc") | FIXED (1 Dec 2026: mapping saves; the whole flow runs) | `hr-admin/75-imp-06-mapped` to `75-imp-10`; `client-onboarding/90-onb-93-import-mapped` to `96` | 3, 4, 7, 11 |
| D2 | F38: Leave requests › Apply on behalf server error | FIXED (1 Dec 2026: Apply on behalf opens the leave wizard, per the recapture log) | `hr-admin/55-lv-09` to `55-lv-12` | 3, 7, 11 |
| D3 | F44: report builder field lists (Filters, Group by, aggregation field, Chart axis and value, Sort by) were empty | FIXED (2 Dec 2026: on Leave requests they list the dataset's fields; grouped by Department with Sum of Days; filled, not saved) | `analytics/80-ins-08-report-builder-grouping` | 4, 7, 9, 11, 12 |
| D4 | F45: Executive role has no dataset permission; dashboards show "You cannot report on the … dataset." | AVAILABLE ONLY AFTER CONFIGURATION | `analytics/80-ins-20-dashboard-executive-f45` | 9, 12 |
| D5 | F26: History tabs raised a lazy-loading error outside production | NOT SEEN AGAIN (1 Dec 2026: payroll run History works; Users › Edit after Create user shows no error; the 360 Records view was replaced) | `hr-admin/60-pay-10-run-history`, `client-onboarding/90-onb-57` | 3 |
| D6 | F18: notification rules cannot be created or deleted from the screen | INCOMPLETE | `client-onboarding/90-onb-84-notification-rules` | 4, 7 |
| D7 | F17: Give feedback showed an error although the feedback was saved | NOT SEEN AGAIN (1 Dec 2026: "Thank you — your feedback was sent."; whether HR is notified was not checked) | `employee/30-self-45-give-feedback-error` | 1, 7, 11 |
| D8 | F8: FTE fields refused whole numbers | FIXED (1 Dec 2026: FTE 1.00 accepted) | `hr-admin/65-wf-03-position-created`; `client-onboarding/90-onb-37-positions` | 3, 4 |
| D9 | F13: employees could not submit a tax declaration | SUPERSEDED (1 Dec 2026: Declare investments is a 12-step page that submits from Review; submission itself not executed) | `employee/30-self-21`, `30-self-22`; `hr-admin/60-pay-17` | 1, 3 |
| D10 | F29: Change Centre covers only some edits; no self-approval guard | INCOMPLETE | Doc: documentation-gaps F29; `client-onboarding/90-onb-88` | 4, 8, 10 |
| D11 | F37: API key scopes not limited by the issuer's permissions | INCOMPLETE | `security-compliance/85-sec-03-api-key-form` note; Code: `ApiKeyResource.php:41` | 8, 10 |
| D12 | F39/F40: holiday type and half-day ignored; late-mark actions not applied | INCOMPLETE | Doc: documentation-gaps F39, F40 | 4, 7 |
| D13 | F12: payroll issue codes shown raw | UNABLE TO VERIFY (1 Dec 2026: the Employees tab no longer shows an Issues column; exceptions are explained in the Breakdown) | `hr-admin/60-pay-05`, `60-pay-06` | 3 |
| D14 | Document SoD refusal surfaces as HTTP 500 (first seen 21 Oct 2026) | INCOMPLETE (still present 1 Dec 2026) | `security-compliance/50-doc-03-uploader-cannot-verify` | 3, 7, 8, 11 |
| D15 | Employee 360 Records › Employment HTTP 500 | NOT APPLICABLE (1 Dec 2026: the Records view was replaced by Profile, Time and Activity; no error seen) | — | — |
| D16 | Onboarding template Checklist items lazy-loading error | UNABLE TO VERIFY (not recaptured; the template editor is now a wizard) | — | — |
| D17 | Leave Balances name search database error | FIXED (1 Dec 2026: searching "Zoya" lists her balances) | `hr-admin/55-lv-03-adjusted` | 3, 7 |
| D18 | Invitation e-mail sender: subject "You have been invited to Northwind Retail Pvt Ltd on HumIQ", signed HumIQ; production sender name and domain still to be set at hosting | AVAILABLE ONLY AFTER CONFIGURATION | `client-onboarding/90-onb-07-invitation-email` | 4 |
| D19 | Observation: no on-screen banner marks an operator's support session inside a tenant | UNABLE TO VERIFY (observation, not confirmed as a defect) | `platform-admin/95-pl-36-operator-in-tenant` | 5 |
| D20 | A manager opening a record outside their reach gets 404 "We could not find that" (not 403) | VERIFIED IN RUNNING APPLICATION | `manager/40-team-09-outside-team` | 2, 7, 8, 9 |
| D21 | Manager review: the button is offered before the stage opens; submit refused "The Manager review stage has not opened yet." Stages do not advance by date (F21) | AVAILABLE ONLY AFTER CONFIGURATION | `manager/40-team-24`, `40-team-25` | 2 |
| D22 | A goal check-in on the goal itself (when it has key results) records the value but does not change progress; progress comes from key results | VERIFIED IN RUNNING APPLICATION (observation) | `employee/30-self-25`, `30-self-26` | 1 |
| D23 | Earned leave is offered in the leave wizard during probation, then refused at Submit request | VERIFIED IN RUNNING APPLICATION (observation) | `employee/10-leave-03-policy-refusal` | 1, 7 |
| D24 | Employee self-review submitted; the employee sees only their own review row | VERIFIED IN RUNNING APPLICATION | `employee/30-self-29-self-review-submitted` | 1 |
| D25 | Managers see the Profile with Personal, Contact & addresses, Employment, Family & nominees, Education & experience and Other details (no Statutory, Bank & payment or Government IDs); the Rewards view is listed | VERIFIED IN RUNNING APPLICATION | `manager/40-team-07-member-profile`, `40-team-08-member-profile-contact` | 2, 8 |
| D26 | Full & final settlement: the same HR person calculated and approved it (no separation of duties enforced) | VERIFIED IN RUNNING APPLICATION (observation) | `hr-admin/70-exit-11-ff-settlement`; fork B capture log | 3, 8 |
| D27 | Onboarding tasks stay with the previous manager after a manager change | VERIFIED IN RUNNING APPLICATION (observation) | `manager/50-onb-06-manager-onboarding-tasks` (Amit Verma still holds Tanvi Joshi's tasks after her manager changed to Ravi Kumar) | 2, 3 |
| D28 | A resignation's requested last day (18 Dec 2026) is applied; the case records the notice shortfall (43 days) and recovers it in the full & final | VERIFIED IN RUNNING APPLICATION (observation) | `employee/70-exit-02-my-exit`, `hr-admin/70-exit-11-ff-calculated` | 3 |
| D29 | (Earlier observation) the alumnus's Home showed bank and PAN reminders | UNABLE TO VERIFY (not recaptured) | — | — |
| D30 | F26 on letter and payroll-run pages and on Users › Edit after Create user | NOT SEEN AGAIN (1 Dec 2026) | `hr-admin/52-let-05`, `52-let-06`, `60-pay-10-run-history`, `client-onboarding/90-onb-57` | 3 |

## 5. Claims deliberately not made

- No slide states a payslip, finalised payroll, statutory return, bank file or Form 16/130 output: none can exist while
  statutory rules are unverified.
- No slide shows MFA QR codes, recovery codes, API tokens, webhook secrets, data-export passphrases, invitation or reset
  links.
- No slide presents a conceptual diagram as a screenshot: diagrams carry "Conceptual diagram, not a screenshot".
- No slide claims an integration round trip (SSO, SCIM, API, webhooks, inbound events, devices) was executed: forms and
  lists only.
- No test case is marked Pass: the UAT workbook records reference observations and leaves Pass/Fail to the customer.

## 6. Maintenance

When a defect above is fixed or a gate changes, re-capture the affected screens, change the slide status, update this
register and `FEATURE-TO-PRESENTATION-MATRIX.md`, and rebuild (`tools/build/build-all.js`).
