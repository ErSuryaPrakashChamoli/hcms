# HumIQ — capability matrix

Status: 2026-12-17 (acceptance closure; integration readiness closure; launch closure). Evidence = test files in `tests/`; the full-suite result for these files is in HUMIQ_TEST_REPORT.md.

For the owner and the release reviewer. It replaces `docs/hcm-programme/03-capability-matrix.md` (written before the
2026-12-14 build) as the capability record of the go-live set.

## Status definitions

- **Complete and verified**: working code and at least one test file that exercises the behaviour (not a page loading).
- **Implemented but not fully verified**: the code exists and reads correctly; tests are thin or missing for the core behaviour.
- **Partially implemented**: present, with a named gap.
- **Not implemented**: absent.
- **Blocked by an external dependency**: needs a paid or external provider, or the separate RMS repository.
- **Requires authorised production action**: built and tested; only an owner or production step is missing.

Method: a review of the code and the tests on `feature/dec_14_feature`, updated after the go-live fixes, the
acceptance closure and the launch closure. Every evidence file then ran in the full suite on the final code (commit
`db76ea56`: 4,183 passed, 0 failed, 0 skipped; HUMIQ_TEST_REPORT.md §2), and the evidence check found every cited test file run and passed
(launch closure report, section C). The same check passed on the pushed `8682cefb` on 2026-12-19: 4,225 tests, 288 rows, no problem (section K). A page-render test (`tests/Feature/Admin/*PagesRenderTest.php`) never counts as evidence.
Rows marked *(requirement)* are the sentences under a scope list, not its bullets. Code names are classes under
`app/`; tests are paths from the repository root.

## Summary

288 rows: the 271 scope bullets and 17 *(requirement)* rows. Nothing in scope is absent. Counted after the acceptance
closure (2026-12-16): two of the eight rows that were not complete are now complete and verified (section "The eight
rows"); the other six are complete in code and wait on a product decision, a paid provider or an owner action.

| Module | Complete and verified | Implemented but not fully verified | Partially implemented | Not implemented | Blocked by an external dependency | Requires authorised production action | Rows |
|---|---|---|---|---|---|---|---|
| A. Platform Administration | 10 | 0 | 1 | 0 | 0 | 0 | 11 |
| B. Organisation Management | 14 | 0 | 0 | 0 | 0 | 0 | 14 |
| C. Employee Lifecycle | 20 | 0 | 0 | 0 | 0 | 0 | 20 |
| D. Preboarding and Onboarding | 17 | 0 | 0 | 0 | 0 | 0 | 17 |
| E. Attendance Management | 18 | 0 | 0 | 0 | 0 | 0 | 18 |
| F. Leave Management | 19 | 0 | 0 | 0 | 0 | 0 | 19 |
| G. Payroll and Compensation | 21 | 0 | 1 | 0 | 0 | 3 | 25 |
| H. Employee Documents and Letters | 18 | 0 | 0 | 0 | 0 | 0 | 18 |
| I. Performance Management | 13 | 0 | 0 | 0 | 0 | 0 | 13 |
| J. Learning and Development | 9 | 0 | 0 | 0 | 0 | 0 | 9 |
| K. Career, Talent and Succession | 9 | 0 | 0 | 0 | 0 | 0 | 9 |
| L. Employee and Manager Self-Service | 17 | 0 | 0 | 0 | 0 | 0 | 17 |
| M. Employee Services and Grievances | 13 | 0 | 0 | 0 | 0 | 0 | 13 |
| N. Asset Management | 9 | 0 | 0 | 0 | 0 | 0 | 9 |
| O. Exit and Alumni Management | 16 | 0 | 0 | 0 | 0 | 0 | 16 |
| Product-wide: Configuration | 14 | 0 | 0 | 0 | 0 | 0 | 14 |
| Product-wide: Role-based access control | 12 | 0 | 0 | 0 | 0 | 0 | 12 |
| Product-wide: Auditability | 8 | 0 | 0 | 0 | 0 | 0 | 8 |
| Product-wide: Notifications | 12 | 0 | 0 | 0 | 1 | 0 | 13 |
| Product-wide: Reporting and analytics | 13 | 0 | 0 | 0 | 0 | 0 | 13 |
| **Total** | **282** | **0** | **2** | **0** | **1** | **3** | **288** |

## A. Platform Administration

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Platform administration | Complete and verified | `TenantResource`, `PlatformOperationsPage`, `PlatformTenantAccess` · `tests/Feature/Security/PlatformOperatorAccessTest.php`, `tests/Feature/Operations/PlatformOperationsPagesTest.php`, `tests/Feature/Admin/AdminPanelAccessTest.php` | Entering a tenant needs a reason, is time-boxed and audited on both chains. API `/api/v1` deprecation headers: `tests/Feature/Api/ApiDeprecationTest.php` |
| Tenant registration and provisioning | Complete and verified | `SignupProvisioning`, `ProvisionTenantAction` · `tests/Feature/Signup/SignupProvisioningTest.php`, `tests/Feature/Platform/ProvisionTenantTest.php`, `tests/Feature/Operations/TenantProvisioningIntegrityTest.php` | Idempotent; rolls back on failure |
| Tenant configuration | Complete and verified | `SettingsRepository`, `TenantSetting`, Setup centre · `tests/Feature/Platform/ProvisionTenantTest.php`, `tests/Feature/Platform/SettingsMemoTest.php`, `tests/Feature/HroneParity/SetupCentreTest.php` | Tenant values over platform defaults in `config/humiq.php`; every change audited |
| Subscription and plan readiness | Partially implemented | `PlanCatalog`, `CommercialSubscriptions`, `Entitlements` · `tests/Feature/Subscriptions/SubscriptionLifecycleTest.php`, `tests/Feature/Entitlements/PlanAssignmentTest.php`, `tests/Feature/Entitlements/ShadowModeTest.php`, `tests/Feature/Billing/RazorpayTest.php` | Plans are never enforced: `Decision::enforced()` returns false (`app/Domain/Entitlements/Support/Decision.php:57`, SaaS.3, by design). Razorpay runs in test mode only |
| Tenant isolation | Complete and verified | `BelongsToTenant`, `TenantContext` · `tests/Feature/Tenancy/TenantIsolationTest.php`, `tests/Feature/Tenancy/CrossTenantAccessTest.php`, `tests/Feature/Platform/TenantIsolationHardeningTest.php` | Fails closed without a tenant |
| Tenant-level feature configuration | Complete and verified | `FeatureFlags`, `TenantFeature` · `tests/Feature/Platform/ProvisionTenantTest.php`, `tests/Feature/Experience/Ux18PerformanceTest.php` | — |
| Platform-level settings | Complete and verified | platform defaults in `config/humiq.php`, `PlatformRegionsPage`, `PlatformTaxSetupPage`, `PlatformRetentionPoliciesPage`, `PlatformHolidayLibraryPage` · `tests/Feature/Platform/ProvisionTenantTest.php`, `tests/Feature/Offboarding/RetentionAndLegalHoldTest.php`, `tests/Feature/Attendance/HolidayLibraryTest.php` | Platform retention policies need a second operator |
| User and role management | Complete and verified | `UserInvitations`, `RoleGrants`, `RoleMembers` · `tests/Feature/Security/IdentityLifecycleTest.php`, `tests/Feature/Identity/RoleGrantsTest.php`, `tests/Feature/HroneParity/BulkManagerInvitesTest.php` | Users are invited; administrators never set passwords |
| Permission management | Complete and verified | `PermissionRegistry`, `humiq:sync-permissions` · `tests/Feature/Identity/PermissionTest.php`, `tests/Feature/Identity/SystemRoleTopUpTest.php`, `tests/Feature/Identity/AccessScopeTest.php` | Keys declared in `config/humiq.php` |
| Audit logging | Complete and verified | `AuditRecorder`, `AuditAnchors`, `AnchorAuditChains` · `tests/Feature/Audit/AuditTrailTest.php`, `tests/Feature/Audit/KeyedAuditChainTest.php`, `tests/Feature/Audit/AuditHardeningTest.php` | Append-only, keyed (HMAC) chain, heads anchored daily outside the database (D22) |
| System health and operational monitoring | Complete and verified | `PlatformErrors`, `FailedJobs`, `HealthController`, `BackupDatabase` · `tests/Feature/Operations/ErrorTrackingTest.php`, `tests/Feature/Operations/FailedJobsScreenTest.php`, `tests/Feature/Platform/OperationsHardeningTest.php`, `tests/Feature/Operations/DatabaseBackupTest.php`, `tests/Feature/Operations/ScheduledCommandsSweepTest.php` | Heartbeats for worker and scheduler. Nightly backup off unless `HUMIQ_BACKUP_SCHEDULED=true` (D25); restore rehearsal on the production host not done |

## B. Organisation Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Legal entities | Complete and verified | `LegalEntities`, `LegalEntity` · `tests/Feature/Compliance/LegalStructureTest.php` | Many legal entities and establishments per company |
| Organisations | Complete and verified | `OrganisationTree`, `Company` · `tests/Feature/Organisation/OrganisationTreeTest.php`, `tests/Feature/Admin/AdminPanelAccessTest.php` | The company sits at the root of the tree |
| Business units | Complete and verified | `BusinessUnit`, `OrganisationTree` · `tests/Feature/Organisation/OrganisationTreeTest.php`, `tests/Feature/HroneParity/DataImport/CoreImportsTest.php` | — |
| Departments | Complete and verified | `DepartmentHierarchy` · `tests/Feature/HroneParity/CoreHrSetupTest.php`, `tests/Feature/Configuration/Applicability/SharedConfigurationTest.php` | Sub-departments; cycles refused |
| Locations | Complete and verified | `LocationHierarchy`, `Location` · `tests/Feature/HroneParity/DataImport/CoreImportsTest.php`, `tests/Feature/Compliance/LocationBasedApplicabilityTest.php`, `tests/Feature/Organisation/CompanyLocaleTest.php` | — |
| Branches | Complete and verified | `Location` (branch, sub branch) · `tests/Feature/HroneParity/DataImport/CoreImportsTest.php`, `tests/Feature/Imports/NamesFirstMastersTest.php` | A branch is a location; sub branches nest, loops refused |
| Cost centres | Complete and verified | `CostCentre` · `tests/Feature/MasterRelationships/EmploymentRequirementsTest.php`, `tests/Feature/HroneParity/DataImport/CoreImportsTest.php` | Can be required on hire |
| Designations | Complete and verified | `Designation`, `DesignationDefaults` · `tests/Feature/Organisation/PeopleSetupTest.php`, `tests/Feature/MasterRelationships/DesignationCompanyDefaultsTest.php` | Effective-dated; linked to level, grade, job family |
| Job positions | Complete and verified | `Positions`, `PositionSeats` · `tests/Feature/Workforce/PositionFoundationTest.php` | Seats, FTE, second-person approval |
| Reporting hierarchy | Complete and verified | `ChangeManagerAction`, `PositionHierarchy` · `tests/Feature/Employment/PositionAndReportingTest.php`, `tests/Feature/Employment/EmploymentFoundationTest.php` | Loops blocked; dotted and functional lines kept |
| Organisation charts | Complete and verified | `OrganisationMap` page · `tests/Feature/Experience/Ux15OrgMapTest.php`, `tests/Feature/Security/BrowserCallableMethodsTest.php` | Limited to the viewer's scope |
| Position management | Complete and verified | `Positions`, `PositionOccupancy`, `WorkforcePlans` · `tests/Feature/Workforce/PositionFoundationTest.php`, `tests/Feature/Workforce/WorkforcePlanningTest.php` | Freeze, abolish, history from effective dates |
| Organisation-level approval policies | Complete and verified | company-limited `Workflows`, policy applicability · `tests/Feature/Workflow/CompanyScopedWorkflowTest.php`, `tests/Feature/Configuration/Applicability/SharedConfigurationTest.php` | — |
| Support organisation-specific configurations *(requirement)* | Complete and verified | `EntityApplicability`, company overrides · `tests/Feature/Configuration/Applicability/OverridesTest.php`, `tests/Feature/Configuration/Applicability/BackdatedApplicabilityTest.php` | Field-level overrides per company, effective-dated |

## C. Employee Lifecycle

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Employee intake | Complete and verified | `HireEmployeeAction`, `EmployeeImports`, `RecruitmentHandOvers`, `JoiningReadiness` · `tests/Feature/Employment/HireEmployeeTest.php`, `tests/Feature/Employment/EmployeeImportTest.php`, `tests/Feature/Intake/RecruitmentFormalHandOverTest.php` | Manual, bulk, API and RMS share one joining rule. RMS does not send `candidate.handed_over` yet (L1, RMS repository) |
| Pre-hire records | Complete and verified | `CreatePreEmployeeAction`, `UpcomingJoiners` · `tests/Feature/Api/PreEmployeeApiTest.php`, `tests/Feature/HroneParity/UpcomingJoinersTest.php`, `tests/Feature/Integration/RecruitmentHandOverTest.php` | A pre-hire is the employee row in a pre-joining state (D1) |
| Employee profiles | Complete and verified | `Employee360`, `EmployeeProfileDetails` · `tests/Feature/Experience/EmployeeProfileViewTest.php`, `tests/Feature/Employment/EmploymentFoundationTest.php` | — |
| Employee identifiers | Complete and verified | `EmployeeCodeGenerator`, `ChangeStatutoryIdentityAction` · `tests/Feature/Employment/EmployeeCodeSeriesTest.php`, `tests/Feature/Employment/SensitiveDataTest.php`, `tests/Feature/Documents/GovernmentIdsTest.php` | Encrypted at rest, masked in audit |
| Employment contracts | Complete and verified | `EmployeeContracts`, `ContractExtensions`, `ContractExpiryAlerts` · `tests/Feature/Employment/ContractExtensionsTest.php` | — |
| Employment history | Complete and verified | `AssignPositionAction`, `EmployeePosition` · `tests/Feature/Employment/PositionAndReportingTest.php`, `tests/Feature/Employment/EmploymentFoundationTest.php` | Effective-dated; overlaps refused |
| Employee status management | Complete and verified | `LifecycleEngine` · `tests/Feature/Lifecycle/LifecycleEngineTest.php`, `tests/Feature/Employment/EmploymentFoundationTest.php` | State graph in `config/humiq.php`; direct writes blocked |
| Probation | Complete and verified | `ConfirmationReviews`, confirmation policy · `tests/Feature/HroneParity/WorkforcePoliciesTest.php`, `tests/Feature/Lifecycle/RemindersTest.php`, `tests/Feature/Intake/JoiningReadinessTest.php` | — |
| Confirmation | Complete and verified | `ConfirmationReviews` · `tests/Feature/HroneParity/WorkforcePoliciesTest.php`, `tests/Feature/HroneParity/WorkforceBulkActionsTest.php` | Confirm, extend, terminate |
| Transfers | Complete and verified | `TransferRequests`, `TransferEmployeeAction` · `tests/Feature/HroneParity/WorkforceProcessesTest.php`, `tests/Feature/Employment/EmploymentChangeRequestsTest.php`, `tests/Feature/HroneParity/TransferAllowancesTest.php` | Another person approves |
| Promotions | Complete and verified | `EmploymentChanges`, `PromoteEmployeeAction` · `tests/Feature/Employment/EmploymentChangeRequestsTest.php`, `tests/Feature/Employment/EmploymentFoundationTest.php` | Sent as a request, never applied at once |
| Department changes | Complete and verified | `AssignPositionAction` · `tests/Feature/Employment/EmploymentFoundationTest.php`, `tests/Feature/Employment/PositionAndReportingTest.php` | — |
| Designation changes | Complete and verified | `PromoteEmployeeAction`, `AssignPositionAction` · `tests/Feature/Employment/EmploymentFoundationTest.php`, `tests/Feature/Experience/EmployeeProfileViewTest.php` | — |
| Reporting manager changes | Complete and verified | `ChangeManagerAction`, `EmploymentChanges` · `tests/Feature/Employment/PositionAndReportingTest.php`, `tests/Feature/Employment/EmploymentChangeRequestsTest.php` | A manager's request goes through approval |
| Employment extensions | Complete and verified | `ContractExtensions`, `ConfirmationReviews` · `tests/Feature/Employment/ContractExtensionsTest.php`, `tests/Feature/HroneParity/WorkforcePoliciesTest.php` | Fixed-term contracts and probation; approval optional |
| Employee lifecycle history | Complete and verified | `Timeline`, `LifecycleEngine` · `tests/Feature/Lifecycle/LifecycleEngineTest.php`, `tests/Feature/Employment/HireEmployeeTest.php`, `tests/Feature/Platform/IntelligenceTest.php` | — |
| Rejoining | Complete and verified | `RehireEmployeeAction`, `ReturningEmployees` · `tests/Feature/Employment/EmploymentFoundationTest.php`, `tests/Feature/HroneParity/EmployeeSearchProfileTest.php`, `tests/Feature/HroneParity/HireWizardDepthTest.php` | Same employee master; history kept |
| Employee separation | Complete and verified | `Exits` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/HroneParity/SeparationDeskTest.php` | Detail in section O |
| Alumni records | Complete and verified | `Alumni` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/Alumni/AlumniFeedbackTest.php` | — |
| Historical records remain available *(requirement)* | Complete and verified | `HasEffectiveDates` · `tests/Feature/Support/EffectiveDatingTest.php`, `tests/Feature/Workforce/WorkforcePlanningTest.php`, `tests/Feature/Architecture/PerformanceInvariantsTest.php` | — |

## D. Preboarding and Onboarding

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Upcoming joiner management | Complete and verified | `UpcomingJoiners` · `tests/Feature/HroneParity/UpcomingJoinersTest.php` | Date change, not joining, documents zip |
| Preboarding access | Complete and verified | `MyJoining`, `humiq.preboarding.permissions` · `tests/Feature/Intake/PreboardingAccessTest.php` | Limited by default (D21) |
| Employee self-service onboarding | Complete and verified | `MyJoining`, `Onboarding` · `tests/Feature/Intake/PreboardingAccessTest.php`, `tests/Feature/Onboarding/OnboardingTest.php` | — |
| Personal information collection | Complete and verified | `ProfileChanges`, onboarding item `profile_section` · `tests/Feature/HroneParity/ProfileSelfEditTest.php`, `tests/Feature/HroneParity/OnboardingInductionTasksTest.php`, `tests/Feature/Intake/JoiningReadinessTest.php`, `tests/Feature/Intake/PreJoinerProfileJourneyTest.php`, `tests/Feature/Intake/PreboardingAccessTest.php` | Self-edit is off until Setup opens a section. A pre-joiner edits the opened sections (at once or through approval), never another record, pay or payroll; done hands-on too (launch closure 2026-12-17, journey 2), which found and fixed the invitation giving no role and the menu listing closed areas |
| Document collection | Complete and verified | `DocumentRules`, onboarding item `document` · `tests/Feature/HroneParity/DocumentRulesTest.php`, `tests/Feature/Intake/JoiningReadinessTest.php` | — |
| Document verification | Complete and verified | `Documents::review` · `tests/Feature/Documents/DocumentsTest.php`, `tests/Feature/HroneParity/DocumentRulesTest.php` | The uploader cannot verify; RMS "verified" is never trusted (D8) |
| Background verification readiness | Complete and verified | `Bgv` · `tests/Feature/Bgv/BgvTest.php`, `tests/Feature/Bgv/BgvCallbackSecurityTest.php` | Consent, checks, signed vendor callback; no vendor connected |
| Joining checklists | Complete and verified | `Onboarding` · `tests/Feature/Onboarding/OnboardingTest.php`, `tests/Feature/HroneParity/OnboardingInductionTasksTest.php` | — |
| Mandatory tasks | Complete and verified | `JoiningReadiness` · `tests/Feature/Intake/JoiningReadinessTest.php`, `tests/Feature/Onboarding/OnboardingTest.php` | Optional and later items never hold the joining |
| Asset allocation preparation | Complete and verified | `AssetRequests`, `AssetEntitlements` · `tests/Feature/HroneParity/AssetRequestsTest.php` | Off by default |
| IT provisioning requests | Complete and verified | onboarding item `it_access` · `tests/Feature/Onboarding/OnboardingItAccessTest.php` | Recorded per system; no credentials; no IT ticketing link |
| Departmental onboarding tasks | Complete and verified | onboarding owner types (role, user, manager, HRBP) · `tests/Feature/Onboarding/OnboardingTest.php`, `tests/Feature/Onboarding/OnboardingItAccessTest.php` | A department acts through a role owner |
| Manager assignments | Complete and verified | `HireEmployeeAction`, `UpcomingJoiners` · `tests/Feature/Onboarding/OnboardingTest.php`, `tests/Feature/HroneParity/UpcomingJoinersTest.php` | Manager-owned items go to the joiner's manager |
| HR approvals | Complete and verified | `Documents::review`, joining-approval workflow · `tests/Feature/Intake/JoiningReadinessTest.php`, `tests/Feature/Documents/DocumentsTest.php` | — |
| Joining approval | Complete and verified | `JoiningReadiness`, `WorkflowEngine` · `tests/Feature/Intake/JoiningApprovalStartTest.php`, `tests/Feature/Intake/JoiningReadinessTest.php` | Starts by itself only when set (D24) |
| Employee activation | Complete and verified | `ConfirmJoiningAction`, `UserInvitations` · `tests/Feature/Intake/JoiningReadinessTest.php`, `tests/Feature/Lifecycle/RemindersTest.php`, `tests/Feature/Security/IdentityLifecycleTest.php` | Every way into employment passes the joining guard |
| Controlled access for upcoming employees *(requirement)* | Complete and verified | `humiq.preboarding.permissions` · `tests/Feature/Intake/PreboardingAccessTest.php` | Own profile, documents, tasks only |

## E. Attendance Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Attendance policies | Complete and verified | time-office policy, `AttendanceProcessor` · `tests/Feature/HroneParity/AttendancePolicyParityTest.php`, `tests/Feature/HroneParity/TimeOfficeConfigurationTest.php` | — |
| Shifts | Complete and verified | `ShiftResolver`, `ShiftRoster` · `tests/Feature/Attendance/ShiftAndHolidayResolutionTest.php`, `tests/Feature/Attendance/AttendanceEngineTest.php`, `tests/Feature/HroneParity/ShiftMasterTest.php` | No split shifts (after go-live) |
| Rotations | Complete and verified | `ScheduleAssignments`, `RosterGrid` · `tests/Feature/Attendance/ShiftAndHolidayResolutionTest.php`, `tests/Feature/HroneParity/RosterBoardTest.php` | — |
| Weekly offs | Complete and verified | `ShiftResolver` · `tests/Feature/HroneParity/AttendancePolicyParityTest.php`, `tests/Feature/HroneParity/RosterBoardTest.php` | — |
| Holidays | Complete and verified | `HolidayResolver`, `HolidayLibrary` · `tests/Feature/Attendance/HalfDayHolidayTest.php`, `tests/Feature/Attendance/HolidayLibraryTest.php`, `tests/Feature/HroneParity/HolidayCalendarParityTest.php` | Half-day holidays on by default (D20) |
| Attendance marking | Complete and verified | `AttendanceProcessor` · `tests/Feature/Attendance/AttendanceProcessingTest.php` | — |
| Check-in and check-out | Complete and verified | `CheckInGuard`, `PunchIngestion` · `tests/Feature/HroneParity/CheckInPolicyTest.php`, `tests/Feature/Attendance/PunchIngestionTest.php` | Devices push only; no pull mode |
| Attendance correction | Complete and verified | `PunchCorrections`, `AttendanceOverrides` · `tests/Feature/HroneParity/PunchManagementTest.php`, `tests/Feature/HroneParity/TimeOfficeTest.php` | After the lock only as an arrear, when allowed |
| Regularisation | Complete and verified | `Regularisations` · `tests/Feature/Attendance/AttendanceProcessingTest.php`, `tests/Feature/Attendance/AttendanceWorkflowTest.php`, `tests/Feature/Attendance/MyAttendanceTest.php` | — |
| Late arrival | Complete and verified | `AttendanceProcessor`, `LatePenalties` · `tests/Feature/Attendance/AttendanceProcessingTest.php`, `tests/Feature/HroneParity/TimeOfficeTest.php` | Grace and penalties |
| Early departure | Complete and verified | `AttendanceProcessor` · `tests/Feature/Attendance/AttendanceProcessingTest.php` | — |
| Overtime | Complete and verified | `AttendanceProcessor`, `TimeOfficeRequests` · `tests/Feature/Attendance/AttendanceWorkflowTest.php`, `tests/Feature/HroneParity/TimeOfficeTest.php`, `tests/Feature/Payroll/PayrollFoundationTest.php` | Paid only through a configured component |
| Half-day attendance | Complete and verified | `AttendanceProcessor` · `tests/Feature/Attendance/AttendanceProcessingTest.php`, `tests/Feature/HroneParity/AttendanceHalfDayStatusTest.php` | — |
| Work-from-home attendance | Complete and verified | `TimeOfficeRequests` · `tests/Feature/Attendance/AttendanceWorkflowTest.php` | WFH, on duty, field duty |
| Location-based policies where configured | Complete and verified | `CheckInGuard`, `GeoLocations` · `tests/Feature/HroneParity/CheckInPolicyTest.php` | IP, geo polygon, Wi-Fi, photo, face |
| Attendance approval | Complete and verified | `Regularisations`, `WorkflowEngine` · `tests/Feature/Attendance/AttendanceWorkflowTest.php`, `tests/Feature/HroneParity/WorkflowCoverageTest.php` | — |
| Attendance reports | Complete and verified | `AttendanceMonthlyDataset`, `PaidDaysRegister`, `TeamAttendanceRegister` · `tests/Feature/Analytics/ReportLibraryTest.php`, `tests/Feature/HroneParity/PaidDaysTest.php`, `tests/Feature/Attendance/TeamAttendanceRegisterTest.php` | — |
| Payroll integration | Complete and verified | `AttendanceOutput`, `AttendanceMonthCloses` · `tests/Feature/Attendance/AttendanceEngineTest.php`, `tests/Feature/Payroll/PayrollFoundationTest.php`, `tests/Feature/HroneParity/AttendanceMonthDeskTest.php` | Loss of pay only through the attendance and leave contracts |

## F. Leave Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Leave types | Complete and verified | `LeaveType` · `tests/Feature/Leave/LeaveAccrualTest.php`, `tests/Feature/HroneParity/LeaveTypeRulesTest.php` | Default types seeded per tenant |
| Leave policies | Complete and verified | `LeaveEligibility`, `Leaves` · `tests/Feature/Leave/LeaveRequestTest.php`, `tests/Feature/Leave/LeaveFoundationTest.php`, `tests/Feature/HroneParity/LeaveTypeRulesTest.php` | — |
| Leave balances | Complete and verified | `LeaveBalances` · `tests/Feature/Leave/LeaveFoundationTest.php`, `tests/Feature/Leave/LeaveCreditActionTest.php` | Append-only ledger |
| Leave accrual | Complete and verified | `LeaveAccrual` · `tests/Feature/Leave/LeaveAccrualTest.php`, `tests/Feature/Leave/LeaveFoundationTest.php` | Pro-rated; never credited twice |
| Leave allocation | Complete and verified | `LeaveAdjustments`, Credit leave · `tests/Feature/Leave/LeaveCreditActionTest.php`, `tests/Feature/Leave/LeaveAccrualTest.php` | — |
| Leave applications | Complete and verified | `Leaves` · `tests/Feature/Leave/LeaveRequestTest.php`, `tests/Feature/HroneParity/LeaveFormsTest.php` | — |
| Leave approvals | Complete and verified | `Leaves`, `ApprovalCenter` · `tests/Feature/Leave/LeaveRequestTest.php`, `tests/Feature/HroneParity/UnifiedInboxTest.php` | Self-approval blocked by policy |
| Multi-level approval | Complete and verified | `WorkflowEngine` (sequential, parallel, majority) · `tests/Feature/Workflow/WorkflowEngineTest.php`, `tests/Feature/Leave/LeaveRequestTest.php` | Needs a leave workflow; the default is one approver |
| Leave encashment | Complete and verified | `LeaveEncashmentBatches` · `tests/Feature/HroneParity/LeaveEncashmentBatchTest.php`, `tests/Feature/Leave/LeaveRequestTest.php` | Hourly types cannot be encashed (D36) |
| Leave carry-forward | Complete and verified | `LeaveYearEnd` · `tests/Feature/Leave/LeaveAccrualTest.php`, `tests/Feature/HroneParity/LeaveCarryForwardScreenTest.php` | — |
| Half-day leave | Complete and verified | `LeaveDayCounter` · `tests/Feature/Leave/LeaveRequestTest.php`, `tests/Feature/Payroll/PayrollRunTest.php` | — |
| Hourly leave where configured | Complete and verified | `Leaves::hourlyDay` · `tests/Feature/Leave/HourlyLeaveTest.php` | Quarter hours inside the shift (D36–D40) |
| Holiday and weekly-off handling | Complete and verified | `LeaveDayCounter`, `AttendanceLeaveDayResolver` · `tests/Feature/Leave/LeaveRequestTest.php`, `tests/Feature/Attendance/HalfDayHolidayTest.php` | — |
| Leave regularisation | Complete and verified | back-dated leave rules in `Leaves` · `tests/Feature/HroneParity/LeaveTypeRulesTest.php`, `tests/Feature/Attendance/MyAttendanceTest.php`, `tests/Feature/Leave/LeaveRequestTest.php` | Done as back-dated leave on the day (per-role limits) that re-marks attendance; no separate request type |
| Leave cancellation | Complete and verified | `Leaves` · `tests/Feature/Leave/LeaveFoundationTest.php`, `tests/Feature/Leave/LeaveRequestTest.php` | Compensating entries; cancellation review |
| Leave history | Complete and verified | leave ledger · `tests/Feature/Leave/LeaveFoundationTest.php`, `tests/Feature/HroneParity/TimeOfficeImportsTest.php` | Earlier leave can be imported |
| Leave reports | Complete and verified | `LeaveDataset`, `LeaveLedgerDataset`, `LeaveRegister` · `tests/Feature/HroneParity/TimeOfficeDeskTest.php`, `tests/Feature/Analytics/ReportLibraryTest.php`, `tests/Feature/Compliance/ComplianceReportsTest.php` | — |
| Payroll impact | Complete and verified | `LeaveOutput` · `tests/Feature/Leave/LeaveFoundationTest.php`, `tests/Feature/Payroll/PayrollFoundationTest.php`, `tests/Feature/Leave/HourlyLeaveTest.php` | — |
| Leave calculations accurate and configurable *(requirement)* | Complete and verified | `LeaveDayCounter`, `LeaveAccrual` · `tests/Feature/Leave/LeaveFoundationTest.php`, `tests/Feature/HroneParity/LeaveTypeRulesTest.php` | — |

## G. Payroll and Compensation

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Salary structures | Complete and verified | `StructureBuilder`, `CompensationStructures` · `tests/Feature/Compensation/SalaryStructureBuilderTest.php`, `tests/Feature/Compensation/CompensationStructuresAndRangesTest.php`, `tests/Feature/Compensation/NamedEmployeeStructuresTest.php` | Versioned; another person approves |
| Salary components | Complete and verified | `SalaryComponent`, `FormulaEngine` · `tests/Feature/Payroll/FormulaEngineTest.php`, `tests/Feature/HroneParity/PayComponentFlagsTest.php`, `tests/Feature/Payroll/WholeRupeesTest.php` | — |
| Earnings | Complete and verified | `PayrollCalculator` · `tests/Feature/Payroll/PayrollRunTest.php`, `tests/Feature/Payroll/GrossInsideCtcTest.php` | — |
| Deductions | Complete and verified | `PayrollCalculator`, `PayrollAdjustment` · `tests/Feature/Payroll/StatutoryTest.php`, `tests/Feature/Payroll/PayrollFoundationTest.php`, `tests/Feature/HroneParity/LoansTest.php` | Statutory part: see the last rows |
| Employee compensation | Complete and verified | `SalaryAssignments`, `CompensationLedger` · `tests/Feature/Compensation/CurrentSalaryTest.php`, `tests/Feature/Compensation/CompensationOwnershipTest.php` | — |
| Compensation revisions | Complete and verified | `SalaryRevisions`, `CompensationChanges` · `tests/Feature/Compensation/CurrentSalaryTest.php`, `tests/Feature/Compensation/SalaryUploadTest.php`, `tests/Feature/Compensation/TwoPersonPayApprovalTest.php` | Mid-month revision split into dated segments |
| Payroll periods | Partially implemented | `PayCycle`, `PayrollPeriod` · `tests/Feature/Payroll/PayCycleTest.php` | Monthly only (D27): no weekly or fortnightly periods. A monthly cycle may start on any day (e.g. 25th to 24th) |
| Payroll processing | Complete and verified | `PayrollRuns`, `PayrollCalculator` · `tests/Feature/Payroll/PayrollRunTest.php`, `tests/Feature/Payroll/PayrollGuidedRunTest.php` | Queued, tenant-bound job |
| Attendance integration | Complete and verified | `AttendancePaidDayBasis` · `tests/Feature/Payroll/PayrollRunTest.php`, `tests/Feature/Payroll/PayCycleTest.php`, `tests/Feature/Payroll/PayrollFoundationTest.php` | The run waits for the attendance month |
| Leave integration | Complete and verified | `LeaveOutput` · `tests/Feature/Payroll/PayrollRunTest.php`, `tests/Feature/Leave/HourlyLeaveTest.php`, `tests/Feature/HroneParity/PayrollInputsTest.php` | — |
| Arrears | Complete and verified | `SalaryArrears`, `AttendanceArrears` · `tests/Feature/Compensation/SalaryArrearsTest.php`, `tests/Feature/HroneParity/AttendanceMonthDeskTest.php` | — |
| Bonuses | Requires authorised production action | `BonusRuns` · `tests/Feature/HroneParity/BonusProcessingTest.php` | Statutory bonus is calculated only under a verified BONUS rule version; second-administrator verification pending (M14). Ex gratia works now |
| Incentives | Complete and verified | `VariablePay`, `VariablePayPlans` · `tests/Feature/HroneParity/PayrollInputsTest.php`, `tests/Feature/HroneParity/LoanClaimVariableCompletionTest.php` | — |
| Reimbursements | Complete and verified | `ReimbursementClaims` · `tests/Feature/HroneParity/ReimbursementClaimsTest.php`, `tests/Feature/HroneParity/LoanClaimVariableCompletionTest.php` | — |
| Loans and advances | Complete and verified | `Loans`, `ExpenseAdvances` · `tests/Feature/HroneParity/LoansTest.php`, `tests/Feature/HroneParity/AdvanceDeskTest.php` | — |
| Full and final settlement | Complete and verified | `FinalSettlements`, `SettlementStatements`, `GratuityEntitlements` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/Exit/FnfStatementTest.php`, `tests/Feature/Exit/GratuityEntitlementTest.php` | Gratuity line only from a rule version in force |
| Payslip generation | Complete and verified | `Payslips`, `PayslipPdf`, `PayslipPublishing` · `tests/Feature/Payroll/PayslipDesignsTest.php`, `tests/Feature/Payroll/PayrollRunTest.php` | — |
| Payroll approvals | Complete and verified | `PayrollRuns` (preparer is not approver) · `tests/Feature/Payroll/PayrollRunTest.php`, `tests/Feature/Payroll/PayrollFoundationTest.php` | — |
| Payroll locking | Complete and verified | `PayrollRun` guards, `PayrollMonthReopen` · `tests/Feature/Payroll/PayrollFinalisationIntegrityTest.php`, `tests/Feature/Payroll/PayrollGuidedRunTest.php` | Only the latest unpaid month reopens |
| Payment reconciliation | Complete and verified | `PayrollPayments` · `tests/Feature/Payroll/PaymentReconciliationTest.php` | Per employee (D41–D47); nothing is sent to a bank |
| Payroll reports | Complete and verified | `PayrollDataset`, `JournalVoucher`, `BankFile` · `tests/Feature/HroneParity/PayrollDeskReadinessTest.php`, `tests/Feature/HroneParity/DataImport/Di1DecisionsTest.php`, `tests/Feature/HroneParity/PayrollPerformanceDatasetsTest.php` | — |
| Statutory deductions and compliance configuration | Requires authorised production action | `ComplianceRules`, India rule packs · `tests/Feature/Payroll/StatutoryTest.php`, `tests/Feature/Payroll/StatutorySafetyTest.php`, `tests/Feature/Compliance/RuleVerificationTest.php`, `tests/Feature/Compliance/ProductionGateTest.php` | India packs await verification by a second platform administrator (M14). With `payroll.enforce_verified_rules` on (default) a run that uses an unverified rule cannot be finalised |
| India statutory rules configurable and validated *(requirement)* | Requires authorised production action | `RuleVerifications`, `ComplianceRules` · `tests/Feature/Compliance/RuleVerificationTest.php`, `tests/Feature/Compliance/RuleChangesOnScreenTest.php`, `tests/Feature/Compliance/StatutoryStateWiseTest.php` | Verification needs official evidence and a different administrator; that step is the owner's |
| Do not hardcode uncertain statutory values *(requirement)* | Complete and verified | rule packs as versioned data · `tests/Feature/Payroll/StatutorySafetyTest.php`, `tests/Feature/Compliance/ComplianceReportCalculationTest.php` | Unconfirmed parameters block verification |
| Effective dates and history of payroll rules *(requirement)* | Complete and verified | `ComplianceRules`, structure versions · `tests/Feature/Payroll/StatutoryTest.php`, `tests/Feature/Compliance/StatutoryProfileHistoryTest.php`, `tests/Feature/Compensation/CompensationStructuresAndRangesTest.php` | — |

## H. Employee Documents and Letters

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Employee document management | Complete and verified | `Documents` · `tests/Feature/Documents/DocumentsTest.php`, `tests/Feature/Experience/Employee360FoldersTest.php` | — |
| Document categories | Complete and verified | document types grouped by category · `tests/Feature/Documents/GovernmentIdsTest.php` | A category is the type's grouping label |
| Document versions | Complete and verified | `Documents::store` · `tests/Feature/Documents/DocumentsTest.php`, `tests/Feature/Documents/RestrictedDocumentTypesTest.php` | Earlier version archived |
| Secure uploads | Complete and verified | `FileSafety`, private disk, signed links · `tests/Feature/Security/FileSafetyTest.php`, `tests/Feature/Security/UploadPathTamperingTest.php`, `tests/Feature/Documents/OwnDocumentAccessTest.php` | SHA-256 on every file |
| Document verification | Complete and verified | `Documents::review` · `tests/Feature/Documents/DocumentsTest.php`, `tests/Feature/HroneParity/DocumentRulesTest.php` | Uploader cannot verify |
| Document expiry tracking | Complete and verified | `Documents::expiringWithin`, `DocumentRules` · `tests/Feature/Documents/DocumentsTest.php`, `tests/Feature/HroneParity/DocumentRulesTest.php`, `tests/Feature/HroneParity/PersonDataAdditionsTest.php` | — |
| Document access restrictions | Complete and verified | `DocumentAccess`, `RestrictedDocumentScope`, `DocumentAccess::notificationFilter` · `tests/Feature/Documents/RestrictedDocumentTypesTest.php`, `tests/Feature/Documents/OwnDocumentAccessTest.php` | Lists, 360, search, zips, API, downloads and (since D49) notifications follow the type's roles |
| Retention policies | Complete and verified | `DocumentRetention`, `ApplyDocumentRetention` · `tests/Feature/Documents/DocumentRetentionTest.php`, `tests/Feature/Offboarding/RetentionAndLegalHoldTest.php` | Daily run off by default; legal hold per document |
| Employment letters | Complete and verified | `Letters`, `LetterContext`, `LetterSigning` · `tests/Feature/Letters/LetterStudioTest.php`, `tests/Feature/Exit/ExitTest.php`, `tests/Feature/Letters/ESign/LetterSigningTest.php`, `tests/Feature/Letters/ESign/ExternalSigningDriverTest.php` | E-signature: organisation signers then the employee, in order; typed name and consent; tamper check before each signature; signed copy with an evidence certificate; decline, cancel, expiry (D54). External providers through the REST adapter, not yet run against a live provider (K6) |
| Offer and appointment-related documents where applicable | Complete and verified | `Letters` (offer, appointment types) · `tests/Feature/Letters/LetterStudioTest.php`, `tests/Feature/Experience/Employee360FoldersTest.php`, `tests/Feature/Letters/AppointmentLetterJourneyTest.php` | Offers are made in RMS. The default Appointment letter is generated, rendered, approved by someone else, issued, filed and audited; done hands-on too (launch closure 2026-12-17, journey 3), which found and fixed Approve being offered to the requester |
| Confirmation letters | Complete and verified | `ConfirmationReviews` (`letter_on_confirm`), `PolicyLetters` · `tests/Feature/Lifecycle/ConfirmationLetterTest.php` | Confirming drafts exactly one letter (not issued); waits for approval when the template asks; none without a named letter or policy |
| Promotion letters | Complete and verified | `DraftChangeLetters`, `PolicyLetters` · `tests/Feature/Employment/EmploymentChangeRequestsTest.php` | Drafted, never issued; off by default |
| Transfer letters | Complete and verified | `TransferRequests` (`letter_on_request_approval`, `letter_on_effect`) · `tests/Feature/HroneParity/LetterRegistersTest.php` | — |
| Salary revision letters | Complete and verified | `DraftChangeLetters`, `LetterSalaryChecks` · `tests/Feature/Employment/EmploymentChangeRequestsTest.php`, `tests/Feature/HroneParity/LetterRegistersTest.php` | Off by default |
| Experience letters | Complete and verified | `Letters` · `tests/Feature/Exit/ExitTest.php` | Requester cannot approve |
| Relieving letters | Complete and verified | `Letters`, `Alumni` · `tests/Feature/Exit/ExitTest.php` | — |
| Other configurable HR letters | Complete and verified | `LetterTemplate`, `LetterSchedules` · `tests/Feature/Letters/LetterStudioTest.php`, `tests/Feature/HroneParity/LetterRegistersTest.php` | Template version is a counter; earlier text only in the audit trail |
| Configurable templates and approval workflows *(requirement)* | Complete and verified | `LetterTemplate`, `LetterWorkflowBridge` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/HroneParity/WorkflowCoverageTest.php`, `tests/Feature/Letters/LetterStudioTest.php` | Issued letters are e-signed in HumIQ (D54) |

## I. Performance Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Performance cycles | Complete and verified | `Appraisals`, `PerformanceTemplates` · `tests/Feature/Performance/PerformanceFoundationTest.php`, `tests/Feature/Performance/AppraisalTest.php` | — |
| Goal setting | Complete and verified | `Goals`, `GoalSheets` · `tests/Feature/Performance/GoalsTest.php`, `tests/Feature/HroneParity/GoalSheetPolicyTest.php` | — |
| KPIs | Complete and verified | `KpiRatings` · `tests/Feature/HroneParity/RatingScalesAndKpiFormulasTest.php`, `tests/Feature/HroneParity/GoalSheetReviewsTest.php` | Reverse KPIs |
| OKRs where appropriate | Complete and verified | `Goals` (key results, cascade) · `tests/Feature/Performance/GoalsTest.php`, `tests/Feature/HroneParity/CompanyGoalsTest.php` | — |
| Manager evaluations | Complete and verified | `Appraisals` · `tests/Feature/Performance/AppraisalTest.php`, `tests/Feature/HroneParity/GoalSheetReviewsTest.php` | — |
| Employee self-assessments | Complete and verified | `Appraisals` · `tests/Feature/Performance/AppraisalTest.php`, `tests/Feature/HroneParity/PerformanceSettingsTest.php` | — |
| Review workflows | Complete and verified | appraisal stages, `PerformanceWindows` · `tests/Feature/Performance/PerformanceFoundationTest.php`, `tests/Feature/HroneParity/GoalSheetReviewsTest.php`, `tests/Feature/HroneParity/PerformanceCyclesTasksTest.php` | — |
| Feedback | Complete and verified | `Feedback`, `FeedbackRounds` · `tests/Feature/Performance/ContinuousPerformanceTest.php`, `tests/Feature/HroneParity/Feedback360Test.php` | — |
| Ratings | Complete and verified | `KpiRatings`, `PerformanceDistribution` · `tests/Feature/HroneParity/RatingScalesAndKpiFormulasTest.php`, `tests/Feature/Performance/AppraisalTest.php` | — |
| Calibration | Complete and verified | `Calibrations`, `NineBox` · `tests/Feature/Performance/CalibrationAndPipTest.php`, `tests/Feature/HroneParity/PerformanceNormalisationTest.php`, `tests/Feature/HroneParity/CalibrationAidsTest.php` | — |
| Performance improvement plans | Complete and verified | `ImprovementPlans` · `tests/Feature/Performance/CalibrationAndPipTest.php`, `tests/Feature/HroneParity/PipPolicyTest.php` | — |
| Review history | Complete and verified | locked appraisals, calibration history · `tests/Feature/Performance/ReviewHistoryTest.php`, `tests/Feature/Performance/CalibrationAndPipTest.php` | Final ratings of closed cycles kept per person and read back newest first |
| Performance reports | Complete and verified | `PerformanceAnalytics`, appraisal datasets · `tests/Feature/HroneParity/PayrollPerformanceDatasetsTest.php`, `tests/Feature/Performance/PerformanceApiTest.php`, `tests/Feature/HroneParity/CalibrationAidsTest.php` | Small groups suppressed |

## J. Learning and Development

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Training programmes | Complete and verified | `Programs`, `Catalogue` · `tests/Feature/Learning/CatalogueAndEnrolmentTest.php`, `tests/Feature/Learning/LearningTest.php` | — |
| Learning paths | Complete and verified | `LearningPaths` · `tests/Feature/Learning/CatalogueAndEnrolmentTest.php`, `tests/Feature/Learning/LearningTest.php` | — |
| Training assignments | Complete and verified | `Learning` (rule and recurring) · `tests/Feature/Learning/LearningTest.php`, `tests/Feature/Learning/CatalogueAndEnrolmentTest.php` | — |
| Learning completion | Complete and verified | `Completions` · `tests/Feature/Learning/LearningTest.php`, `tests/Feature/Learning/CatalogueAndEnrolmentTest.php` | — |
| Assessments | Complete and verified | `Assessments` · `tests/Feature/Learning/LearningTest.php` | — |
| Certifications | Complete and verified | `Certificates` · `tests/Feature/Learning/LearningTest.php`, `tests/Feature/Learning/SkillsAndDevelopmentTest.php`, `tests/Feature/Learning/LearningAutomationTest.php`, `tests/Feature/Learning/ExternalCertificatesTest.php` | External certificates recorded, verified, revoked (a revoked one cannot be verified), audited, kept inside the organisation; done hands-on too (launch closure 2026-12-17, journey 1), which found and fixed a certificate number longer than production's column (now 100) |
| Skill development | Complete and verified | `SkillAssessments`, `SkillProfiles` · `tests/Feature/Learning/SkillsAndDevelopmentTest.php` | — |
| Learning records | Complete and verified | `Completions` · `tests/Feature/Learning/CatalogueAndEnrolmentTest.php`, `tests/Feature/Learning/LearningSecurityAndApiTest.php` | Immutable; corrected by a new record |
| Training reports | Complete and verified | `LearningAnalytics` · `tests/Feature/Learning/LearningSecurityAndApiTest.php`, `tests/Feature/Learning/LearningScaleTest.php` | — |

## K. Career, Talent and Succession

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Skill matrix | Complete and verified | `SkillMatrix` · `tests/Feature/Career/SkillMatrixTest.php` | Export needs `skills.export` |
| Competency management | Complete and verified | `Competency`, `CareerArchitecture` · `tests/Feature/Performance/PerformanceFoundationTest.php`, `tests/Feature/Career/CareerFoundationTest.php`, `tests/Feature/HroneParity/RatingScalesAndKpiFormulasTest.php` | — |
| Career paths | Complete and verified | `CareerArchitecture` · `tests/Feature/Career/CareerFoundationTest.php` | — |
| Internal job postings | Complete and verified | `InternalOpenings`, `InternalOpeningEligibility` · `tests/Feature/Career/InternalMobilityTest.php` | — |
| Talent identification | Complete and verified | `TalentPools`, `TalentAssessments`, `NineBox` · `tests/Feature/Talent/TalentFoundationTest.php`, `tests/Feature/HroneParity/CalibrationAidsTest.php` | No automatic score, by design |
| Succession planning | Complete and verified | `SuccessionPlans`, `CriticalPositions` · `tests/Feature/Succession/SuccessionFoundationTest.php` | — |
| Development plans | Complete and verified | `DevelopmentPlans` · `tests/Feature/Learning/SkillsAndDevelopmentTest.php`, `tests/Feature/Succession/SuccessionFoundationTest.php` | — |
| Internal mobility | Complete and verified | `InternalApplications`, `CareerMovements` · `tests/Feature/Career/InternalMobilityTest.php`, `tests/Feature/Career/CareerFoundationTest.php` | A selection becomes a transfer request. No matching or recommendations (after go-live) |
| Promotion readiness | Complete and verified | `Readiness`, `RoleGaps` · `tests/Feature/Succession/SuccessionFoundationTest.php`, `tests/Feature/Career/CareerFoundationTest.php` | Readiness labels and gap facts; never a promotability score, by design |

## L. Employee Self-Service and Manager Self-Service

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Employee dashboard | Complete and verified | `HomeComposer`, `HomeBlocks` · `tests/Feature/Experience/Ux15HomeTest.php`, `tests/Feature/Experience/Ux16RoleJourneysTest.php` | — |
| Employee profile updates | Complete and verified | `ProfileChanges` · `tests/Feature/HroneParity/ProfileSelfEditTest.php` | Off by default; sections opened in Setup |
| Leave applications | Complete and verified | `Leaves` · `tests/Feature/Leave/LeaveRequestTest.php`, `tests/Feature/Experience/Ux16RoleJourneysTest.php` | — |
| Attendance requests | Complete and verified | `Regularisations`, `TimeOfficeRequests` · `tests/Feature/Attendance/MyAttendanceTest.php`, `tests/Feature/HroneParity/TimeOfficeTest.php` | — |
| Document access | Complete and verified | `MyProfile`, signed downloads · `tests/Feature/Documents/OwnDocumentAccessTest.php`, `tests/Feature/HroneParity/MyProfileTest.php` | — |
| Payslips | Complete and verified | `MyPayslips`, `MyPay` · `tests/Feature/HroneParity/MyPayPagesTest.php`, `tests/Feature/Payroll/PayrollGuidedRunTest.php` | Published payslips only |
| Letters | Complete and verified | `Employee360Folders` · `tests/Feature/Experience/Employee360FoldersTest.php`, `tests/Feature/Exit/ExitTest.php` | Issued letters only |
| Employee requests | Complete and verified | `RequestRegistry`, `ServiceRequests` · `tests/Feature/HroneParity/RequestRegistryTest.php`, `tests/Feature/ServiceDesk/ServiceRequestsTest.php` | — |
| Grievances | Complete and verified | `Grievances` · `tests/Feature/ServiceDesk/KnowledgeAndGrievanceTest.php`, `tests/Feature/ServiceDesk/GrievanceHistoryTest.php` | — |
| Feedback | Complete and verified | `Feedback`, engagement surveys · `tests/Feature/Performance/ContinuousPerformanceTest.php`, `tests/Feature/Engagement/FeedbackCampaignWorkflowTest.php` | — |
| Manager team dashboard | Complete and verified | `MyTeam`, `HomeComposer` · `tests/Feature/Experience/Ux15HomeTest.php`, `tests/Feature/Experience/Ux16RoleExperienceTest.php`, `tests/Feature/Experience/Ux17MobileTest.php` | Own reports only |
| Team attendance | Complete and verified | `TeamAttendanceRegister` · `tests/Feature/Attendance/TeamAttendanceRegisterTest.php`, `tests/Feature/HroneParity/PunchManagementTest.php` | Monthly register; download needs the export right |
| Team leave | Complete and verified | `TeamAway`, `TeamCalendar` · `tests/Feature/HroneParity/LeaveFormsTest.php`, `tests/Feature/Experience/Ux15HomeTest.php` | — |
| Team approvals | Complete and verified | `ApprovalCenter` · `tests/Feature/HroneParity/UnifiedInboxTest.php`, `tests/Feature/Experience/Ux15ApprovalAuthorizationTest.php` | — |
| Employee development | Complete and verified | `TeamLearning`, `DevelopmentPlans` · `tests/Feature/Learning/CatalogueAndEnrolmentTest.php`, `tests/Feature/Learning/LearningSecurityAndApiTest.php` | Managers assign inside their scope |
| Manager recommendations | Complete and verified | `EmploymentChanges`, `VariablePayPlans` · `tests/Feature/Employment/EmploymentChangeRequestsTest.php`, `tests/Feature/HroneParity/LoanClaimVariableCompletionTest.php` | A recommendation becomes a request someone else decides |
| Promotion and transfer requests | Complete and verified | `EmploymentChanges`, `TransferRequests` · `tests/Feature/Employment/EmploymentChangeRequestsTest.php` | — |

## M. Employee Services and Grievance Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Employee service catalogue | Complete and verified | `ServiceCatalogue` · `tests/Feature/ServiceDesk/ServiceRequestsTest.php`, `tests/Feature/HroneParity/HelpdeskPolicyTest.php` | Versioned services |
| Service requests | Complete and verified | `ServiceRequests`, `RequestLifecycle` · `tests/Feature/ServiceDesk/ServiceRequestsTest.php`, `tests/Feature/ServiceDesk/DomainHandOffTest.php` | — |
| Request categories | Complete and verified | `TicketCategory`, `ResolverRules` · `tests/Feature/HroneParity/ResolverRulesTest.php`, `tests/Feature/HroneParity/HelpdeskPolicyTest.php` | — |
| Assignment | Complete and verified | `CaseAssignment`, `ResolverRules` · `tests/Feature/HroneParity/ResolverRulesTest.php`, `tests/Feature/ServiceDesk/ServiceDeskSecurityTest.php` | Never out of scope |
| SLA management | Complete and verified | `SlaClock`, `SlaCalendars` · `tests/Feature/ServiceDesk/SlaAndProcessorTest.php` | Business hours, holidays, pause |
| Escalations | Complete and verified | `ServiceDeskProcessor`, `GrievanceEscalations` · `tests/Feature/ServiceDesk/SlaAndProcessorTest.php`, `tests/Feature/ServiceDesk/GrievanceEscalationTest.php` | Level by level |
| Grievances | Complete and verified | `Grievances` · `tests/Feature/ServiceDesk/KnowledgeAndGrievanceTest.php`, `tests/Feature/ServiceDesk/GrievanceHistoryTest.php` | Full transition history |
| Confidential cases | Complete and verified | `CaseAccess` · `tests/Feature/ServiceDesk/ServiceDeskSecurityTest.php`, `tests/Feature/Experience/ServiceDeskTest.php` | — |
| Case ownership | Complete and verified | `CaseAssignment` · `tests/Feature/ServiceDesk/ServiceRequestsTest.php`, `tests/Feature/ServiceDesk/GrievanceHistoryTest.php` | — |
| Resolution workflows | Complete and verified | `RequestLifecycle`, `DomainActionExecutor` · `tests/Feature/Experience/ServiceDeskTest.php`, `tests/Feature/ServiceDesk/DomainHandOffTest.php` | — |
| Employee feedback | Complete and verified | request rating, engagement campaigns · `tests/Feature/Experience/ServiceDeskTest.php`, `tests/Feature/Engagement/FeedbackCampaignWorkflowTest.php` | — |
| Service analytics | Complete and verified | `ServiceDeskAnalytics` · `tests/Feature/ServiceDesk/ServiceAnalyticsSlaTest.php` | Confidential cases left out |
| Strict access to confidential cases *(requirement)* | Complete and verified | `CaseAccess` · `tests/Feature/ServiceDesk/ServiceDeskSecurityTest.php`, `tests/Feature/ServiceDesk/GrievanceHistoryTest.php`, `tests/Feature/ServiceDesk/GrievanceEscalationTest.php` | Every read audited; an anonymous complainant is never named |

## N. Asset Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Asset categories | Complete and verified | `AssetCategory`, sub types · `tests/Feature/Assets/AssetsTest.php`, `tests/Feature/HroneParity/AssetTaxonomyTest.php` | — |
| Asset inventory | Complete and verified | `Assets`, `AssetReach` · `tests/Feature/Assets/AssetsTest.php`, `tests/Feature/HroneParity/AssetTaxonomyTest.php`, `tests/Feature/Assets/AssetAccessScopeTest.php` | The register follows the reader's company, location and department limits on every screen (D52 revised) |
| Asset assignment | Complete and verified | `Assets`, `AssetRequests` · `tests/Feature/Assets/AssetsTest.php`, `tests/Feature/HroneParity/AssetRequestsTest.php` | The employee acknowledges |
| Asset returns | Complete and verified | `Assets` · `tests/Feature/Assets/AssetsTest.php`, `tests/Feature/HroneParity/AssetExitReturnsTest.php` | — |
| Asset condition | Complete and verified | `Asset` condition · `tests/Feature/Assets/AssetsTest.php` | — |
| Asset history | Complete and verified | asset movements · `tests/Feature/Assets/AssetsTest.php` | — |
| Employee asset liability | Complete and verified | `AssetLiabilities` · `tests/Feature/Assets/AssetLiabilityTest.php` | Loss and damage charges, waiver |
| Recovery during separation | Complete and verified | `AssetLiabilities`, `FinalSettlements` · `tests/Feature/Assets/AssetLiabilityTest.php`, `tests/Feature/Exit/ExitTest.php` | An open charge holds the exit |
| Asset reports | Complete and verified | `AssetsDataset` · `tests/Feature/Analytics/AssetReportsTest.php`, `tests/Feature/Assets/AssetAccessScopeTest.php` | Counts by status and category, assigned assets; the same reach as the register (D51, D52 revised); refused without the right |

## O. Exit and Alumni Management

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Resignation | Complete and verified | `Exits` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/HroneParity/SeparationDeskTest.php` | — |
| Resignation approvals | Complete and verified | `Exits`, `WorkflowEngine` · `tests/Feature/HroneParity/SeparationDeskTest.php`, `tests/Feature/HroneParity/WorkflowCoverageTest.php` | — |
| Notice period | Complete and verified | `Exits`, exit policy · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/HroneParity/WorkforcePoliciesTest.php`, `tests/Feature/HroneParity/SeparationDeskTest.php` | Shortfall recovered |
| Notice buyout | Complete and verified | `NoticeDecisions` · `tests/Feature/Exit/NoticeBuyoutTest.php` | Only when the exit policy allows it |
| Notice waiver | Complete and verified | `NoticeDecisions` · `tests/Feature/Exit/NoticeBuyoutTest.php` | Approval optional |
| Handover | Complete and verified | `ExitHandover` · `tests/Feature/HroneParity/SeparationDeskTest.php` | Roles held and reportees; a warning, not a block |
| Exit interviews | Complete and verified | `ExitInterviews` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/HroneParity/WorkforceFeedbackTest.php` | — |
| Asset clearance | Complete and verified | `AssetLiabilities`, exit returns · `tests/Feature/Assets/AssetLiabilityTest.php`, `tests/Feature/HroneParity/AssetExitReturnsTest.php`, `tests/Feature/Exit/ExitTest.php` | — |
| Departmental clearance | Complete and verified | `ExitClearance` stages · `tests/Feature/HroneParity/SeparationDeskTest.php`, `tests/Feature/HroneParity/WorkforceProcessesTest.php` | — |
| Financial clearance | Complete and verified | finance stage, `FinalSettlements` · `tests/Feature/HroneParity/ExpensePayrollTest.php`, `tests/Feature/HroneParity/LoansTest.php` | — |
| Full and final settlement | Complete and verified | `FinalSettlements`, `SettlementStatements` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/Exit/FnfStatementTest.php`, `tests/Feature/Exit/GratuityEntitlementTest.php` | Gratuity as in section G |
| Relieving letters | Complete and verified | `Letters`, `RelievingReview` · `tests/Feature/Exit/ExitTest.php`, `tests/Feature/HroneParity/SeparationDeskTest.php` | — |
| Experience letters | Complete and verified | `Letters` · `tests/Feature/Exit/ExitTest.php` | — |
| Employee exit analytics | Complete and verified | `WorkforceMetrics`, `ExitsDataset` · `tests/Feature/Analytics/ReportingTest.php` | Attrition rate, exit series |
| Alumni records | Complete and verified | `Alumni` · `tests/Feature/Exit/ExitTest.php` | Alumni requests end to end |
| Alumni feedback | Complete and verified | `AlumniFeedbacks`, `AlumniFeedbackAnalytics` · `tests/Feature/Alumni/AlumniFeedbackTest.php` | Off by default |

## Product-wide

### Configuration

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Policies | Complete and verified | `Policies`, `PolicyResolver` · `tests/Feature/Configuration/PolicyEngineTest.php`, `tests/Feature/HroneParity/PolicyWizardTest.php` | Effective-dated versions; impact preview |
| Workflows | Complete and verified | `WorkflowEngine`, `WorkflowDefinition` · `tests/Feature/Workflow/WorkflowEngineTest.php`, `tests/Feature/Workflow/TriggersTest.php`, `tests/Feature/HroneParity/WorkflowCoverageTest.php` | — |
| Approval levels | Complete and verified | approval modes, `ApproverResolver` · `tests/Feature/Workflow/WorkflowEngineTest.php`, `tests/Feature/Compensation/TwoPersonPayApprovalTest.php`, `tests/Feature/HroneParity/GoalSheetReviewsTest.php` | — |
| Designations | Complete and verified | `Designation` · `tests/Feature/Organisation/PeopleSetupTest.php`, `tests/Feature/MasterRelationships/MasterScreensTest.php` | — |
| Departments | Complete and verified | `DepartmentHierarchy` · `tests/Feature/HroneParity/CoreHrSetupTest.php`, `tests/Feature/Configuration/Applicability/SharedConfigurationTest.php` | — |
| Locations | Complete and verified | `LocationHierarchy` · `tests/Feature/HroneParity/DataImport/CoreImportsTest.php`, `tests/Feature/Organisation/CompanyLocaleTest.php` | — |
| Employee categories | Complete and verified | `EmployeeCategory` · `tests/Feature/Organisation/PeopleSetupTest.php`, `tests/Feature/MasterRelationships/MasterScreensTest.php` | A policy dimension (`PolicySetup::DIMENSIONS`) |
| Leave rules | Complete and verified | leave type and policy rules · `tests/Feature/HroneParity/LeaveTypeRulesTest.php`, `tests/Feature/Configuration/Applicability/OverridesTest.php` | Company overrides |
| Attendance rules | Complete and verified | time-office policy, check-in policy · `tests/Feature/HroneParity/AttendancePolicyParityTest.php`, `tests/Feature/HroneParity/TimeOfficeConfigurationTest.php`, `tests/Feature/HroneParity/CheckInPolicyTest.php` | — |
| Payroll structures | Complete and verified | `StructureBuilder` · `tests/Feature/Compensation/SalaryStructureBuilderTest.php`, `tests/Feature/Payroll/StructureFormulasTest.php` | — |
| Document requirements | Complete and verified | `DocumentRules`, employment requirements · `tests/Feature/HroneParity/DocumentRulesTest.php`, `tests/Feature/MasterRelationships/EmploymentRequirementsTest.php`, `tests/Feature/Intake/JoiningReadinessTest.php` | — |
| Service categories | Complete and verified | `TicketCategory`, `ServiceCatalogue` · `tests/Feature/HroneParity/HelpdeskPolicyTest.php`, `tests/Feature/ServiceDesk/GrievanceEscalationTest.php` | — |
| Notification preferences | Complete and verified | `NotificationSetup`, notification rules, `CommunicationPreferences` · `tests/Feature/Notifications/NotificationSetupPermissionsTest.php`, `tests/Feature/Notifications/NotificationEngineTest.php`, `tests/Feature/Engagement/CommunicationTest.php` | Admins choose event, audience, channel, template. Employees can opt out of optional announcements only |
| Avoid unnecessary hardcoding *(requirement)* | Complete and verified | `config/humiq.php`, Setup centre, versioned compliance rules · `tests/Feature/HroneParity/SetupCentreTest.php`, `tests/Feature/HroneParity/PayrollCompletionDefaultsTest.php`, `tests/Feature/Architecture/NoHardcodedStatutoryFiguresTest.php` | Statutory rates, ceilings and slabs are refused in payroll, tax, compliance and compensation code (D56) |

### Role-based access control

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Platform administrator | Complete and verified | platform operator, `PlatformTenantAccess` · `tests/Feature/Security/PlatformOperatorAccessTest.php`, `tests/Feature/Identity/PermissionTest.php`, `tests/Feature/Security/MultiFactorAuthenticationTest.php` | — |
| Tenant administrator | Complete and verified | Tenant Super Admin, Account Owner · `tests/Feature/Identity/RoleGrantsTest.php`, `tests/Feature/Admin/AdminPanelAccessTest.php` | — |
| HR administrator | Complete and verified | role `tenant-hr-admin` · `tests/Feature/Notifications/NotificationSetupPermissionsTest.php`, `tests/Feature/Identity/AccessScopeTest.php` | — |
| HR executive | Complete and verified | role `hr-executive` · `tests/Feature/Notifications/NotificationSetupPermissionsTest.php`, `tests/Feature/Onboarding/OnboardingTest.php` | — |
| Payroll administrator | Complete and verified | role `payroll-admin` · `tests/Feature/Payroll/PayrollFoundationTest.php`, `tests/Feature/Experience/Ux16RoleExperienceTest.php`, `tests/Feature/HroneParity/TimeOfficeDeskTest.php` | — |
| Finance | Complete and verified | built-in Finance role (D50) · `tests/Feature/Workflow/DepartmentHeadApproverTest.php`, `tests/Feature/Identity/RoleGrantsTest.php` | Salary payments, expense payments, exit finance clearance; no pay changes |
| Department head | Complete and verified | department Head field, approver type `department_head`, built-in Department Head role (D50) · `tests/Feature/Workflow/DepartmentHeadApproverTest.php` | Each holder gets an access scope of their department |
| Reporting manager | Complete and verified | role `manager`, relationship scope · `tests/Feature/Identity/AccessScopeTest.php`, `tests/Feature/Experience/Ux16RoleExperienceTest.php`, `tests/Feature/Compensation/CompensationAccessAndIntegrationTest.php` | Mentors never inherit access |
| Employee | Complete and verified | role `employee`, own records · `tests/Feature/Experience/Ux19SelfRecordTest.php`, `tests/Feature/HroneParity/MySpaceTest.php` | — |
| Auditor | Complete and verified | role `auditor` · `tests/Feature/ServiceDesk/ServiceDeskSecurityTest.php`, `tests/Feature/HroneParity/ExpenseMastersTest.php` | Reads, never works a queue |
| Other configurable roles | Complete and verified | `RoleGrants`, `PermissionRegistry` · `tests/Feature/Identity/RoleGrantsTest.php`, `tests/Feature/Identity/RoleFormGroupsTest.php`, `tests/Feature/Identity/SystemRoleTopUpTest.php` | Nobody grants more than they hold |
| Permission checks at the backend *(requirement)* | Complete and verified | policies, services, API scopes · `tests/Feature/Security/BrowserCallableMethodsTest.php`, `tests/Feature/Api/ApiSweepTest.php`, `tests/Feature/Identity/AccessScopeTest.php`, `tests/Feature/Notifications/NotificationSetupPermissionsTest.php` | — |

### Auditability

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Who performed the action | Complete and verified | `AuditRecorder` (actor, roles, on behalf of) · `tests/Feature/Audit/AuditTrailTest.php`, `tests/Feature/Security/PlatformOperatorAccessTest.php` | — |
| What changed | Complete and verified | field-level changes · `tests/Feature/Audit/AuditTrailTest.php` | — |
| Previous value | Complete and verified | `before` per field · `tests/Feature/Audit/AuditTrailTest.php` | — |
| New value | Complete and verified | `after` per field · `tests/Feature/Audit/AuditTrailTest.php` | — |
| When it happened | Complete and verified | `occurred_at` · `tests/Feature/Audit/AuditTrailTest.php`, `tests/Feature/Audit/KeyedAuditChainTest.php`, `tests/Feature/Audit/AuditTimesOnViewerClockTest.php` | Shown on the reader's clock with the zone, and the date filter uses the reader's days (launch closure 2026-12-17: it showed UTC without a zone). Other list screens: K18 |
| Which tenant and organisation were involved | Complete and verified | `tenant_id`, `AuditOrganisation` (company, department, location at the time, sealed in the hash) · `tests/Feature/Audit/AuditTrailTest.php`, `tests/Feature/Audit/AuditOrganisationSnapshotTest.php` | Events from before the release carry no organisation; their filter falls back to the unit's people now (D48 revised) |
| Relevant source or request reference | Complete and verified | `source`, `request_id`, `operation_id`, `approval_reference` · `tests/Feature/Audit/AuditTrailTest.php`, `tests/Feature/Audit/AuditHardeningTest.php` | — |
| Sensitive data protected in audit records *(requirement)* | Complete and verified | masking · `tests/Feature/Audit/AuditTrailTest.php`, `tests/Feature/Employment/SensitiveDataTest.php`, `tests/Feature/Talent/TalentSecurityAndApiTest.php` | — |

### Notifications

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| Approvals | Complete and verified | `NotificationEventBridge::onTaskAssigned`, `NotificationEngine` · `tests/Feature/Workflow/WorkflowEngineTest.php`, `tests/Feature/Employment/EmploymentChangeRequestsTest.php`, `tests/Feature/HroneParity/ApprovalCenterActionsTest.php` | Workflow tasks notify in-app by default; approvals outside a workflow wait in the Approval Center |
| Rejections | Complete and verified | change-request, exit and letter events · `tests/Feature/Employment/EmploymentChangeRequestsTest.php` | — |
| Pending tasks | Complete and verified | `EscalationEngine`, reminders · `tests/Feature/Workflow/EscalationTest.php`, `tests/Feature/Compensation/TwoPersonPayApprovalTest.php`, `tests/Feature/HroneParity/PerformanceDeskTest.php` | — |
| Employee onboarding | Complete and verified | `onboarding.task.assigned` · `tests/Feature/Onboarding/OnboardingTest.php`, `tests/Feature/Onboarding/OnboardingItAccessTest.php` | — |
| Leave | Complete and verified | `NotificationEventBridge::onLeave` (tenant rules) · `tests/Feature/Leave/LeaveNotificationRulesTest.php`, `tests/Feature/Leave/LeaveRequestTest.php` | Applied, approved and rejected rules reach their audience only, subject rendered; without a workflow or rule nothing is sent (by design) |
| Attendance | Complete and verified | `attendance.*` events · `tests/Feature/Attendance/AttendanceProcessingTest.php`, `tests/Feature/HroneParity/AttendanceMonthDeskTest.php`, `tests/Feature/HroneParity/DeviceAlertsTest.php` | — |
| Payroll | Complete and verified | `PayslipPublishing` · `tests/Feature/Payroll/PayrollRunTest.php`, `tests/Feature/Payroll/PayrollGuidedRunTest.php` | Told once, when payslips are published |
| Documents | Complete and verified | `DocumentShares`, `document.*` events · `tests/Feature/HroneParity/DocumentSharingTest.php`, `tests/Feature/Documents/EmployeeDocumentBulkUploadTest.php`, `tests/Feature/Documents/DocumentsTest.php` | Expiry reminders go through tenant rules; restricted-type gap in section H |
| Grievances | Complete and verified | `GrievanceEscalations` · `tests/Feature/ServiceDesk/GrievanceEscalationTest.php` | Reaches only people who may open the case |
| Escalations | Complete and verified | `EscalationEngine`, `ServiceDeskProcessor` · `tests/Feature/Workflow/EscalationTest.php`, `tests/Feature/ServiceDesk/SlaAndProcessorTest.php`, `tests/Feature/ServiceDesk/GrievanceEscalationTest.php` | — |
| Exit | Complete and verified | `NotificationEventBridge::onExit` · `tests/Feature/Exit/ExitTest.php` | In-app when no rule matches |
| Other important business events | Complete and verified | `NotificationEngine` · `tests/Feature/Notifications/NotificationEngineTest.php`, `tests/Feature/Employment/BirthdaysTest.php`, `tests/Feature/Employment/ContractExtensionsTest.php` | — |
| Channels through configurable providers *(requirement)* | Blocked by an external dependency | `Notifier`, `humiq.notifications.channels` · `tests/Feature/Notifications/NotificationEngineTest.php`, `tests/Feature/Operations/NotificationRecoveryTest.php` | In-app and e-mail work. SMS, WhatsApp and push have no provider and are recorded "not sent" (D15) |

### Reporting and analytics

| Capability | Status | Evidence (code · tests) | Gap / note |
|---|---|---|---|
| HR | Complete and verified | `ReportLibrary`, `ReportRunner`, `Dashboards` · `tests/Feature/Analytics/ReportLibraryTest.php`, `tests/Feature/Analytics/ReportingTest.php` | 100+ templates run over fixtures |
| Managers | Complete and verified | `HomeComposer`, `TeamAttendanceRegister` · `tests/Feature/Experience/Ux15HomeTest.php`, `tests/Feature/Attendance/TeamAttendanceRegisterTest.php`, `tests/Feature/Engagement/AnonymityMatrixTest.php` | — |
| Payroll | Complete and verified | `PayrollDataset`, `JournalVoucher` · `tests/Feature/HroneParity/PayrollPerformanceDatasetsTest.php`, `tests/Feature/HroneParity/PayrollDeskReadinessTest.php`, `tests/Feature/Compliance/ComplianceReportsTest.php` | — |
| Attendance | Complete and verified | `AttendanceMonthlyDataset` · `tests/Feature/Analytics/ReportLibraryTest.php`, `tests/Feature/HroneParity/PaidDaysTest.php` | — |
| Leave | Complete and verified | `LeaveDataset` · `tests/Feature/HroneParity/TimeOfficeDeskTest.php`, `tests/Feature/Analytics/ReportLibraryTest.php` | — |
| Employee lifecycle | Complete and verified | `WorkforceMetrics`, `LifecycleTransitionsDataset` · `tests/Feature/Analytics/ReportingTest.php`, `tests/Feature/Workforce/WorkforcePlanningTest.php`, `tests/Feature/HroneParity/UpcomingJoinersTest.php` | — |
| Recruitment handovers | Complete and verified | `RecruitmentHandOversDataset` · `tests/Feature/Intake/RecruitmentFormalHandOverTest.php` | No breakdown by hold reason (L7) |
| Employee services | Complete and verified | `ServiceDeskAnalytics` · `tests/Feature/ServiceDesk/ServiceAnalyticsSlaTest.php` | — |
| Assets | Complete and verified | `AssetsDataset` · `tests/Feature/Analytics/AssetReportsTest.php` | Figures and scope tested (D51) |
| Performance | Complete and verified | `PerformanceAnalytics` · `tests/Feature/HroneParity/PayrollPerformanceDatasetsTest.php`, `tests/Feature/HroneParity/CalibrationAidsTest.php`, `tests/Feature/Performance/PerformanceApiTest.php` | — |
| Attrition | Complete and verified | `WorkforceMetrics::attritionRate` · `tests/Feature/Analytics/ReportingTest.php` | — |
| Organisation analytics | Complete and verified | `WorkforceAnalytics`, `WorkforcePulse` · `tests/Feature/Workforce/WorkforceScaleTest.php`, `tests/Feature/HroneParity/CxoViewsTest.php`, `tests/Feature/Workforce/WorkforcePlanningTest.php` | Small groups suppressed |
| Actual business data and permissions *(requirement)* | Complete and verified | `DatasetRegistry`, `ReportExports` · `tests/Feature/Analytics/ReportingTest.php`, `tests/Feature/Tenancy/CrossTenantAccessTest.php`, `tests/Feature/Enterprise/ReadApiReportAccessTest.php` | Export checked in the service (D16) |

## The eight rows (reconciliation, 2026-12-16)

On 2026-12-15 the matrix counted 280 rows complete and verified; these eight were not. Row IDs are the module letter (or
PW and the product-wide group) and the row's position in its table.

| ID | Row | Status on 2026-12-15 | Status now | What it is | Business impact | Acceptance criteria | Blocks full product acceptance? |
|---|---|---|---|---|---|---|---|
| A-04 | Subscription and plan readiness | Partially implemented | Partially implemented (by design) | Plans, entitlements and subscriptions are recorded; limits are observed in shadow mode, not enforced (`Decision::enforced()` is false, SaaS.3). Razorpay runs in test mode | An organisation is never blocked at a plan limit and cannot be charged online | The owner switches enforcement on per capability and connects a live payment account; then a plan limit refuses the action and a live payment renews a subscription | **No** for running HumIQ for customers under contracts billed by invoice. **Yes** only for self-service online billing |
| G-07 | Payroll periods | Partially implemented | Partially implemented (D27) | Monthly pay cycles, starting on any day of the month | Weekly or fortnightly paid staff (daily-rated contract labour) cannot be paid in HumIQ | A weekly or fortnightly cycle produces runs, payslips and statutory returns for its periods | **No** for the target market (monthly salaried staff). **Yes** for a customer who pays weekly: build with that customer |
| G-12 | Bonuses | Requires authorised production action | Requires authorised production action (M14) | Statutory bonus calculated from the BONUS rule; ex gratia works today | Statutory bonus waits until the rule is verified | A second platform administrator verifies the BONUS rule version with official evidence; a bonus run then calculates and finalises | **No** for the release. **Yes** for the first statutory bonus payout |
| G-22 | Statutory deductions and compliance configuration | Requires authorised production action | Requires authorised production action (M14) | PF, ESI, PT, LWF, TDS and gratuity rule packs in force, unverified | With `payroll.enforce_verified_rules` on (default) a payroll run that uses an unverified rule cannot be finalised | The owner and a compliance reviewer verify each India rule version (Compliance rules → Verify); a run then finalises | **No** for the release. **Yes** before the first India payroll is finalised |
| G-23 | India statutory rules configurable and validated *(requirement)* | Requires authorised production action | Requires authorised production action (M14) | The same verification, as the requirement sentence | As G-22 | As G-22 | As G-22 |
| PW-CFG-14 | Avoid unnecessary hardcoding *(requirement)* | Implemented but not fully verified | **Complete and verified** | Statutory figures live in versioned compliance rules and configuration; an architecture test refuses them in calculation code (D56) | — | `NoHardcodedStatutoryFiguresTest` passes over 100+ payroll, tax, compliance and compensation files | No |
| PW-AUD-06 | Which tenant and organisation were involved | Partially implemented | **Complete and verified** | Each audit event stores the company, department and location at the time, sealed in its hash (D48 revised) | — | `AuditOrganisationSnapshotTest`: the organisation is recorded, tamper-evident, filterable after a transfer; older events still verify | No |
| PW-NTF-13 | Channels through configurable providers *(requirement)* | Blocked by an external dependency | Blocked by an external dependency (D15) | In-app and e-mail deliver; SMS, WhatsApp and push have no provider and are recorded "Not sent" (reason: no provider) | People receive notices in the app and by e-mail only | The owner contracts a provider; its adapter delivers and records sent / failed per message | **No**: in-app and e-mail cover every notice |

Summary: **none of the eight prevents the release.** Three (G-12, G-22, G-23) must be done by the owner before the first
India statutory payroll is finalised, and HumIQ enforces that itself. A-04, G-07 and PW-NTF-13 limit specific customer
types and need a product decision or a paid provider.

Outside the counted rows: letters e-signature is built (see H); signing through an external provider needs a provider
account. RecruitmentEdge's side of contract 1.1: see HUMIQ_INTEGRATION_STATUS.md. Production migrations and the release
itself (M15) are the owner's.

## Complete rows with a limit worth knowing

- Off by default until an organisation switches them on: profile self-edit, asset requests at joining, automatic start
  of the joining approval, daily document retention, promotion and revision letter drafts, alumni feedback, nightly
  backup.
- Not built, recorded for after go-live: split shifts, pull-mode attendance devices, matching people to internal
  openings, Aadhaar eSign / digital-certificate signing through a contracted provider (K6).
- Untested parts of complete rows: none left. The three named at the integration closure (external learning
  certificates, a pre-joiner editing their own profile, the default Appointment letter) have tests and were done by
  hand in the browser at the launch closure (HUMIQ_LAUNCH_CLOSURE_REPORT.md §A).
