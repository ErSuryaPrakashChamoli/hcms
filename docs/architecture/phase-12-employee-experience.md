# Phase 12 — Employee Experience

Blueprint §48–§54, §57, §58, §121 Phase 12. Built 2026-09-27.

## What exists

**HR Service Desk (`App\Domain\ServiceDesk`)** — `TicketCategory` (SLA hours, first-response hours, default agent or agent role, escalation role, optional workflow key); `Ticket` (`TKT-YYYY-NNNNN`, priority-adjusted SLA clocks, `new → open → pending → resolved → closed`, satisfaction 1–5, linked knowledge article, linked workflow instance); `TicketComment` (internal notes hidden from the employee, optional attachment). `ServiceDesk` service: `open` (least-loaded agent in the role, workflow start by category), `assign`, `comment` (first-response stamp, employee replies reopen pending/resolved), `waitOnEmployee`, `resolve`, `close`, `reopen`, `tick` (escalate SLA breaches once to the escalation role; auto-close resolved tickets after `servicedesk.auto_close_days`). Seven starter categories per tenant.

**Grievances (`App\Domain\Grievance`)** — `GrievanceCategory` (confidential flag, anonymous allowed, handler role ids such as the Internal Committee, SLA days); `Grievance` (`GRV-YYYY-NNNNN`, optional anonymous complainant, severity, `submitted → under_review → investigating → action_taken → resolved → closed`, `withdrawn`, explicit `access_user_ids`); `GrievanceNote` (note / evidence / action / decision / employee message, employee-visible flag). `Grievances` service: `raise`, `canAccess` (assignee, granted users, handler-role holders, the named complainant; grievance managers only for non-confidential categories or categories with no handler roles yet), `recordAccess` (every case view is audited as sensitive), `assign`, `grantAccess` (audited `PERMISSION_CHANGED`), `addNote`, `setStatus`, `resolve`, `close`, `withdraw`, `overdue`. Seven starter categories.

**Knowledge base (`App\Domain\Knowledge`)** — `Article` (markdown body, category, tags, rule-engine audience, requires acknowledgement, mandatory reading, slug), `ArticleVersion` (snapshot per publish), `ArticleRead` (read and acknowledgement per version). `KnowledgeBase` service: `publish` (version bump + snapshot + notify audience when acknowledgement is required), `archive`, `visibleTo` (audience + search), `recordRead`, `acknowledge`, `pendingAcknowledgements`, `stats`.

**Communication centre (`App\Domain\Communication`)** — `Announcement` (type announcement / circular / newsletter / policy / instruction, audience rules, pinned, acknowledgement, publish and expiry times), `AnnouncementRead`. `Communications` service: `publish` (in-app notice to the audience when live), `feedFor`, `markRead`, `acknowledge`, `pendingAcknowledgements`, `stats`.

**Needs Attention (`App\Domain\Experience\Services\NeedsAttention`)** — one personalised list per person (§57). Employee: policies and announcements to acknowledge, overdue and due-soon learning, reviews to complete, tickets waiting on them or resolved, assets to acknowledge, workflow tasks, missing bank account, missing PAN, missing tax declaration. Manager: leave approvals, regularisations, manager reviews, workflow tasks, assigned tickets and grievance cases, one-on-ones to write up, team learning overdue.

**Events** — `ServiceDeskEvent` (`servicedesk.ticket.*`, `grievance.*`, `kb.article.published`, `communication.published`) carries recipient user ids; the notification bridge fires rules first and otherwise sends in-app. `servicedesk.ticket.created` and `grievance.raised` are also workflow trigger events.

**Automation** — `humiq:servicedesk:tick` hourly: ticket escalation and auto-close, overdue grievance reminders (once a day per case).

## Admin UI

- **Me** (the MY HUMIQ portal): **My Day** (greeting, check in / out, today's attendance, leave balances, latest payslip, counters, Needs Attention, quick actions Apply leave / Regularise / View payslip / Ask HR), **My Team** for anyone with current direct reports (headcount, present / on leave / absent, manager Needs Attention, team table), **My requests**, **My grievances**, **Knowledge base**, **Announcements** feed with read and acknowledge.
- **Service Desk**: Tickets (queue with filters for mine / past SLA; view page with reply, assign, wait, resolve, close & rate, reopen; conversation tab), Categories & SLAs.
- **Grievances**: Cases (only cases the viewer can access; view page audited; case file tab; add to case file, status, assign, grant access, resolve, close, withdraw), Categories & handlers.
- **Knowledge**: Articles (write, publish new version, archive; read / acknowledged counts). **Communication**: Announcements (compose, publish, archive; read / acknowledged counts).
- Employee 360 gains a **Requests** tab. Global search covers tickets, articles and assets in addition to employees. The People Control Centre shows open tickets past SLA and open grievances.

**Permissions** — `servicedesk.view|manage|request`, `grievance.view|manage|raise`, `kb.view|manage`, `communication.view|manage`. HR Admin template holds all; Manager and Employee gain `servicedesk.request`, `grievance.raise`, `kb.view`, `communication.view`.

## Conventions

- Grievance visibility is decided per case by `Grievances::canAccess`; the resource query filters by the allowed ids and never by a blanket permission. Anonymous cases have no `employee_id` and no actor in the audit trail.
- Article and announcement audiences reuse the rule engine (`EmployeeRuleContext`); an empty audience means everyone employed.
- Portal actions call the same domain services as the admin pages (§48 "same domain services, same rules, same audit").
- Tests: `tests/Feature/Experience/{ServiceDeskTest,KnowledgeAndCommunicationTest}.php`, `tests/Feature/Admin/ExperiencePagesRenderTest.php`.

## Known gaps / deferred

- No dedicated notification centre page; Filament's database-notification bell is the inbox.
- Newsletters are announcements of type newsletter; no email digest rendering yet.
- Article full-text search is `LIKE`-based; knowledge suggestions while typing a ticket are not built.
- Mobile remains "mobile-ready" through the responsive panel; no native app or portal API endpoints beyond `/api/v1`.

## Escalation levels, grievance history and SLA figures (HCM programme K, 2026-12-14)

**Escalation levels** (`ServiceDesk\Support\EscalationLadder`, shared). A grievance category (`grievance_categories.escalation_levels`,
plus an optional `first_response_hours`) or an SLA policy (`service_sla_policies.escalation_levels`) may name up to five
levels. Each level follows one overdue time — first response or resolution — and fires once, N hours after it, to the
case handler and / or the handler's line manager, named users, role holders and / or holders of a permission
(`EscalationRecipients`), on the chosen channels. A level fires only above the level already reached; the claim in
`service_desk_reminder_logs` makes it once-only across runs and workers. Runs on the hourly `humiq:service-desk:process`.

- Grievances (`Grievance\Services\GrievanceEscalations`): the first response is the first handler action (a handler
  note, a status change, resolving). Overdue resolution = after the end of `due_on`. The case records
  `escalation_level` / `escalated_at`; the history records who was told; `ESCALATED` audit with level, recipients and
  how many were left out. **Confidential categories tell only people who handle the case** (`Grievances::handles`):
  others a level names are left out. Messages (`EscalationNotices`, template key `grievance_escalated` when the tenant
  has one) carry the number, level, what is overdue and the due date — never subject, details, complainant or names.
- Requests: a policy with levels replaces the role / repeat / maximum escalation; recipients must be able to open the
  request (`CaseAccess::canView`); `REQUEST_ESCALATED` audit with level, recipients, left out (template key
  `servicedesk_ticket_escalated`).
- No levels = before: requests escalate to the policy's role; grievances remind their handler once a day past due.
- Tenant notification rules on `grievance.*` events: for a confidential case the rule's audience is filtered to people
  who may open it (escalations: handlers only), and `employee.*` is empty for confidential or anonymous cases
  (`NotificationEngine::fire($allowed)`, `NotificationEventBridge::grievanceGuard`).

**Grievance history** (`grievance_transitions`, append-only, `GrievanceTransition`): status, handler, access and
escalation changes with from, to, who (system / anonymous), when and the note. Shown as **Case history** on the case:
handlers see everything; the employee who raised a non-confidential case sees status changes and times only; nobody
else, and not the complainant of a confidential case (`Grievances::historyView` / `constrainHistory`). Handler actions
with a named actor (`assign`, `setStatus`, `resolve`, `close`) are refused for people who cannot update the case. An
anonymous case's creation is audited anonymously (no actor).

**Service analytics**: `breached` no longer counts an open request whose clock stopped before it fell due; `sla_met`
(resolved on or before due) added. Tests: `tests/Feature/ServiceDesk/{GrievanceEscalationTest,GrievanceHistoryTest,ServiceAnalyticsSlaTest}.php`.
