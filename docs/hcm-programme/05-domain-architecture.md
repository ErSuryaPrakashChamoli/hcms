# 5. Domain architecture

## Modules and ownership

Each module in `app/Domain/{Module}` owns its tables, models, rules and events. Another module reads its data through
the owner's services or events, and changes it only through the owner's Actions.

| Group | Modules |
|---|---|
| Organisation and people | Organisation, People, Employment, Lifecycle, Onboarding, Offboarding, Exit, Alumni, Documents, Letters, Bgv |
| Time and pay | Attendance, Leave, Payroll, Compensation, Tax, Compliance, ComplianceReports, Claims, Expense, Loans, Payments |
| Talent | Performance, Feedback, Learning, Development, Skills, Career, Talent, Succession, Recognition, Engagement |
| Service and experience | ServiceDesk, Grievance, Knowledge, Communication, Notifications, Experience, Assets, Projects, Workforce |
| Platform | Identity, Configuration, Workflow, Audit, Integration, Enterprise (webhooks, API), Analytics, Ai, Platform, Signup, Subscriptions, Billing, Entitlements, Partners, Website, ProductFeedback |

## Employee intake in the domain

```
            Manual (Hire wizard)      Bulk (EmployeeImports)      API (POST /employees)      RMS (candidate.handed_over)
                    │                         │                           │                           │
                    └────────── HireEmployeeAction ───────────────────────┘                 RecruitmentHandOvers
                                        │                                                       │ (masters, matching,
                                        │                                                       │  parking, documents)
                                        │                                               CreatePreEmployeeAction
                                        ▼                                                       ▼
       Person + Employee (code series) · AssignPositionAction (requirements) · ChangeManagerAction · probation policy
                                        │
                 joining date in the future ─► pre_employee → preboarding  (the pre-hire case: not employed, no payroll)
                 joining date today / past ─► joined → probation  (direct hire, metadata hire = direct)
                                        │
                     ConfirmJoiningAction ─► JoiningReadiness (documents · verified · details · tasks · approval)
                                        │                        enforced again inside LifecycleEngine
                                        ▼
                                joined → probation  ─► EmploymentEvent employee.joined ─► webhooks
```

## Aggregates touched by intake

| Aggregate | Owner | Notes |
|---|---|---|
| `Person` | People | One person, possibly several employments over time (rehire) |
| `Employee` | Employment | `lifecycle_state`, `source`, `external_reference`, `expected_joining_date`, `joining_date`, `offer_accepted_at`, `probation_end_date` |
| `EmployeePosition`, reporting lines | Employment | Effective-dated |
| `EmployeeLifecycleTransition` | Lifecycle | History with metadata (`hire = direct`, `source = api`) |
| `OnboardingPlan` / `OnboardingTask` | Onboarding | Phases preboarding, day one, …; `is_mandatory` |
| `EmployeeDocument` | Documents | `status` pending / verified / rejected; `source`, `source_reference`, `sha256` |
| `WorkflowInstance` | Workflow | Joining approval runs (subject = the employee) |
| `RecruitmentHandOver` | Employment (integration-facing) | One per connection + application; RMS references, hand-over fields, document list |
| `InboundEvent`, `IntegrationSystem`, `IntegrationMapping`, `ExternalReference` | Integration | Inbox, connection, learnt mappings, references |
| `WebhookEndpoint`, `WebhookDelivery` | Enterprise | Outbox |

## Events

| Event | Raised by | Used by |
|---|---|---|
| `EmploymentEvent` `employee.created`, `employee.joining_date_changed` | Hire / pre-employee actions, `UpcomingJoiners` | Webhooks |
| Lifecycle transitions `employee.joined`, `employee.not_joined` | `LifecycleEngine` | Webhooks, `SyncRecruitmentHandOver` |
| `DocumentReviewed` (new) | `Documents::review` | `RequestRecruitmentDocumentCorrection` |
| Inbound outcome (new, interface `ReportsOutcome`) | `InboundEvents` | `RecruitmentEventHandler` → `RecruitmentAcknowledgements` |
