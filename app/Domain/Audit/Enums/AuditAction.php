<?php

namespace App\Domain\Audit\Enums;

enum AuditAction: string
{
    // Data
    case Create = 'CREATE';
    case Update = 'UPDATE';
    case Delete = 'DELETE';
    case Restore = 'RESTORE';
    case Import = 'IMPORT';
    case Export = 'EXPORT';
    case View = 'VIEW';
    case Download = 'DOWNLOAD';
    case Archive = 'ARCHIVE';
    case Assign = 'ASSIGN';
    case StatusChange = 'STATUS_CHANGE';
    case BulkOperation = 'BULK_OPERATION';

    // Workflow
    case Submitted = 'SUBMITTED';
    case Approved = 'APPROVED';
    case Rejected = 'REJECTED';
    case Cancelled = 'CANCELLED';
    case Escalated = 'ESCALATED';
    case Delegated = 'DELEGATED';
    // Phase 11: the review, scheduling, effective-date and correction steps of a controlled change.
    case Reviewed = 'REVIEWED';
    case Scheduled = 'SCHEDULED';
    case Effected = 'EFFECTED';
    case Corrected = 'CORRECTED';

    // Security
    case Login = 'LOGIN';
    case Logout = 'LOGOUT';
    case LoginFailed = 'LOGIN_FAILED';
    case PasswordChanged = 'PASSWORD_CHANGED';
    case MfaChanged = 'MFA_CHANGED';
    case RoleChanged = 'ROLE_CHANGED';
    case PermissionChanged = 'PERMISSION_CHANGED';

    // Platform / configuration
    case TenantProvisioned = 'TENANT_PROVISIONED';
    case TenantSuspended = 'TENANT_SUSPENDED';
    case TenantReactivated = 'TENANT_REACTIVATED';
    // 2026-12-02: the demo organisation emptied and built again (humiq:demo:reset), on the platform chain.
    case DemoOrganisationReset = 'DEMO_ORGANISATION_RESET';
    case FeatureChanged = 'FEATURE_CHANGED';
    case SettingChanged = 'SETTING_CHANGED';
    case PolicyCreated = 'POLICY_CREATED';
    case PolicyUpdated = 'POLICY_UPDATED';
    case PolicyPublished = 'POLICY_PUBLISHED';
    case PolicyRetired = 'POLICY_RETIRED';
    // Configuration cloning (docs/architecture/configuration-cloning.md): one CLONE event per clone attempt, with its manifest.
    case Clone = 'CLONE';
    // Configuration applicability (docs/architecture/configuration-applicability.md): the companies a configuration record
    // applies to changed; a company's own value of a shared field was set or ended.
    case ApplicabilityChanged = 'APPLICABILITY_CHANGED';
    case OverrideSet = 'OVERRIDE_SET';
    case OverrideEnded = 'OVERRIDE_ENDED';
    case WorkflowChanged = 'WORKFLOW_CHANGED';
    case ShiftChanged = 'SHIFT_CHANGED';

    // Attendance (Phase 2)
    case PunchReceived = 'PUNCH_RECEIVED';
    case PunchImported = 'PUNCH_IMPORTED';
    case PunchReprocessed = 'PUNCH_REPROCESSED';
    case AttendanceCalculated = 'ATTENDANCE_CALCULATED';
    case AttendanceAdjusted = 'ATTENDANCE_ADJUSTED';
    case RegularisationRequested = 'REGULARISATION_REQUESTED';
    case RegularisationApproved = 'REGULARISATION_APPROVED';
    case RegularisationRejected = 'REGULARISATION_REJECTED';
    case ShiftAssigned = 'SHIFT_ASSIGNED';
    case ScheduleAssigned = 'SCHEDULE_ASSIGNED';
    case OvertimeApproved = 'OVERTIME_APPROVED';
    case OvertimeRejected = 'OVERTIME_REJECTED';

    // Leave (Phase 3)
    case LeaveRequested = 'LEAVE_REQUESTED';
    case LeaveApproved = 'LEAVE_APPROVED';
    case LeaveRejected = 'LEAVE_REJECTED';
    case LeaveCancelRequested = 'LEAVE_CANCEL_REQUESTED';
    case LeaveCancelled = 'LEAVE_CANCELLED';
    case LeaveBalanceAdjusted = 'LEAVE_BALANCE_ADJUSTED';
    case LeaveAccrued = 'LEAVE_ACCRUED';
    case LeaveExpired = 'LEAVE_EXPIRED';
    case LeaveCarriedForward = 'LEAVE_CARRIED_FORWARD';
    case FormChanged = 'FORM_CHANGED';

    // Compliance (Phase 5)
    case StatutoryRuleCreated = 'STATUTORY_RULE_CREATED';
    case StatutoryRuleReviewed = 'STATUTORY_RULE_REVIEWED';
    case StatutoryRuleVerified = 'STATUTORY_RULE_VERIFIED';
    case StatutoryRuleRejected = 'STATUTORY_RULE_REJECTED';
    case StatutoryRuleSuperseded = 'STATUTORY_RULE_SUPERSEDED';
    // Owner, 2026-11-29: a proposed version put in force from its date (Compliance rules → Manage → Put in force).
    case StatutoryRulePutInForce = 'STATUTORY_RULE_PUT_IN_FORCE';
    // Owner, 2026-11-29: a state starting or stopping PT / LWF from a date (Compliance → State PT & LWF).
    case StatutoryStateLevyChanged = 'STATUTORY_STATE_LEVY_CHANGED';
    case StatutoryRegistrationCreated = 'STATUTORY_REGISTRATION_CREATED';
    case StatutoryRegistrationUpdated = 'STATUTORY_REGISTRATION_UPDATED';
    case StatutoryOutputCreated = 'STATUTORY_OUTPUT_CREATED';
    case StatutoryOutputValidated = 'STATUTORY_OUTPUT_VALIDATED';
    case StatutoryOutputApproved = 'STATUTORY_OUTPUT_APPROVED';
    case StatutoryOutputExported = 'STATUTORY_OUTPUT_EXPORTED';
    case StatutoryOutputSubmitted = 'STATUTORY_OUTPUT_SUBMITTED';
    case StatutoryOutputAcknowledged = 'STATUTORY_OUTPUT_ACKNOWLEDGED';
    case StatutoryOutputRevised = 'STATUTORY_OUTPUT_REVISED';
    case StatutoryOutputReconciled = 'STATUTORY_OUTPUT_RECONCILED';
    case StatutoryOutputCancelled = 'STATUTORY_OUTPUT_CANCELLED';
    case StatutoryOutputAccessed = 'STATUTORY_OUTPUT_ACCESSED';
    case EstablishmentAssigned = 'ESTABLISHMENT_ASSIGNED';

    // Statutory readiness (Phase 6)
    case StatutoryRuleEvidenceAttached = 'STATUTORY_RULE_EVIDENCE_ATTACHED';
    case StatutoryRuleNoticeRecorded = 'STATUTORY_RULE_NOTICE_RECORDED';
    case StatutoryRuleNoticeResolved = 'STATUTORY_RULE_NOTICE_RESOLVED';
    case ExportLayoutSubmitted = 'EXPORT_LAYOUT_SUBMITTED';
    case ExportLayoutVerified = 'EXPORT_LAYOUT_VERIFIED';
    case ExportLayoutRejected = 'EXPORT_LAYOUT_REJECTED';
    case LegalEntityVerified = 'LEGAL_ENTITY_VERIFIED';
    case EstablishmentVerified = 'ESTABLISHMENT_VERIFIED';
    case RegistrationVerified = 'REGISTRATION_VERIFIED';
    case VerificationSubmitted = 'VERIFICATION_SUBMITTED';
    case StatutoryPortalValidationRecorded = 'STATUTORY_PORTAL_VALIDATION_RECORDED';
    case ParallelRunImported = 'PARALLEL_RUN_IMPORTED';
    case ParallelDifferenceReviewed = 'PARALLEL_DIFFERENCE_REVIEWED';
    case ParallelRunReconciled = 'PARALLEL_RUN_RECONCILED';

    // Payroll
    case PayrollStarted = 'PAYROLL_STARTED';
    case PayrollCalculated = 'PAYROLL_CALCULATED';
    case PayrollApproved = 'PAYROLL_APPROVED';
    case PayrollFinalized = 'PAYROLL_FINALIZED';
    case PayrollReopened = 'PAYROLL_REOPENED';
    case PayslipGenerated = 'PAYSLIP_GENERATED';
    // Streamline S2: payslips reach employees in their own step after payroll closes.
    case PayslipsPublished = 'PAYSLIPS_PUBLISHED';
    case PayrollAdjusted = 'PAYROLL_ADJUSTED';
    case PayrollAdjustmentApproved = 'PAYROLL_ADJUSTMENT_APPROVED';
    case PayslipAccessed = 'PAYSLIP_ACCESSED';

    // Lifecycle
    case Joined = 'JOINED';
    case Confirmed = 'CONFIRMED';
    case Promoted = 'PROMOTED';
    case Transferred = 'TRANSFERRED';
    case SalaryChanged = 'SALARY_CHANGED';
    case ManagerChanged = 'MANAGER_CHANGED';
    case ExitInitiated = 'EXIT_INITIATED';
    case ExitCompleted = 'EXIT_COMPLETED';
    case AlumniCreated = 'ALUMNI_CREATED';

    // Phase 12: HR service delivery (requests / cases, knowledge, policy acknowledgement).
    case RequestCreated = 'REQUEST_CREATED';
    case RequestSubmitted = 'REQUEST_SUBMITTED';
    case RequestAssigned = 'REQUEST_ASSIGNED';
    case RequestReassigned = 'REQUEST_REASSIGNED';
    case RequestStatusChanged = 'REQUEST_STATUS_CHANGED';
    case RequestEscalated = 'REQUEST_ESCALATED';
    case RequestResolved = 'REQUEST_RESOLVED';
    case RequestClosed = 'REQUEST_CLOSED';
    case RequestCancelled = 'REQUEST_CANCELLED';
    case CommentCreated = 'COMMENT_CREATED';
    case AttachmentUploaded = 'ATTACHMENT_UPLOADED';
    case AttachmentDownloaded = 'ATTACHMENT_DOWNLOADED';
    case ConfidentialCaseViewed = 'CONFIDENTIAL_CASE_VIEWED';
    case KnowledgePublished = 'KNOWLEDGE_PUBLISHED';
    case PolicyAcknowledged = 'POLICY_ACKNOWLEDGED';

    // Phase 13: engagement and communication. Anonymous survey responses and anonymous feedback are
    // recorded without any actor, IP, user agent or request id (AuditRecorder::record(anonymous: true)).
    case SurveyCreated = 'SURVEY_CREATED';
    case SurveyVersionCreated = 'SURVEY_VERSION_CREATED';
    case SurveyApproved = 'SURVEY_APPROVED';
    case SurveyPublished = 'SURVEY_PUBLISHED';
    case SurveyOpened = 'SURVEY_OPENED';
    case SurveyClosed = 'SURVEY_CLOSED';
    case SurveyArchived = 'SURVEY_ARCHIVED';
    case SurveyInvitationSent = 'SURVEY_INVITATION_SENT';
    case SurveyResponseSubmitted = 'SURVEY_RESPONSE_SUBMITTED';
    case ConfidentialResponseIdentified = 'CONFIDENTIAL_RESPONSE_IDENTIFIED';
    // HROne setup parity HP-9f: a mood check-in (anonymous unless identified; never the mood, reasons or comment).
    case MoodCheckInSubmitted = 'MOOD_CHECKIN_SUBMITTED';
    case FeedbackSubmitted = 'FEEDBACK_SUBMITTED';
    case CampaignCreated = 'CAMPAIGN_CREATED';
    case CampaignApproved = 'CAMPAIGN_APPROVED';
    case CampaignPublished = 'CAMPAIGN_PUBLISHED';
    case CampaignScheduled = 'CAMPAIGN_SCHEDULED';
    case CampaignCancelled = 'CAMPAIGN_CANCELLED';
    case AnnouncementCreated = 'ANNOUNCEMENT_CREATED';
    case AnnouncementApproved = 'ANNOUNCEMENT_APPROVED';
    case AnnouncementPublished = 'ANNOUNCEMENT_PUBLISHED';
    case AnnouncementAcknowledged = 'ANNOUNCEMENT_ACKNOWLEDGED';
    case AudienceCreated = 'AUDIENCE_CREATED';
    case AudienceUsed = 'AUDIENCE_USED';
    case CommunicationPreferenceChanged = 'COMMUNICATION_PREFERENCE_CHANGED';
    // Phase 14: Integration Hub (inbound events, references, signing) and outbound webhook dead letters.
    // Phase 14: an AI request left HumIQ for an external provider (counts only; never content).
    case AiExternalRequest = 'AI_EXTERNAL_REQUEST';
    // Production readiness closure: an outbound request to a tenant-configured destination was refused by the SSRF guard.
    case OutboundDestinationBlocked = 'OUTBOUND_DESTINATION_BLOCKED';
    case IntegrationSecretRotated = 'INTEGRATION_SECRET_ROTATED';
    case IntegrationSignatureRejected = 'INTEGRATION_SIGNATURE_REJECTED';
    case IntegrationEventReceived = 'INTEGRATION_EVENT_RECEIVED';
    case IntegrationEventProcessed = 'INTEGRATION_EVENT_PROCESSED';
    case IntegrationEventFailed = 'INTEGRATION_EVENT_FAILED';
    case IntegrationEventDeadLettered = 'INTEGRATION_EVENT_DEAD_LETTERED';
    case IntegrationEventReprocessed = 'INTEGRATION_EVENT_REPROCESSED';
    // RMS integration: an event parked for a person's answer, the answer given, and a parked event closed without action.
    case IntegrationEventParked = 'INTEGRATION_EVENT_PARKED';
    case IntegrationEventAnswered = 'INTEGRATION_EVENT_ANSWERED';
    case IntegrationEventDismissed = 'INTEGRATION_EVENT_DISMISSED';
    // RMS integration: a recruitment system connected (system, key, endpoint) and its settings changed.
    case RecruitmentConnectionCreated = 'RECRUITMENT_CONNECTION_CREATED';
    case RecruitmentHandOverLinked = 'RECRUITMENT_HAND_OVER_LINKED';
    case ExternalReferenceLinked = 'EXTERNAL_REFERENCE_LINKED';
    case ExternalReferenceRetired = 'EXTERNAL_REFERENCE_RETIRED';
    case WebhookDeadLettered = 'WEBHOOK_DEAD_LETTERED';
    case WebhookReplayed = 'WEBHOOK_REPLAYED';
    // HROne parity SV-26: a dead letter marked as seen (it leaves the endpoint's failure count); an API key replaced by a
    // new one with the same name and scopes (the old key is revoked in the same step).
    case WebhookAcknowledged = 'WEBHOOK_ACKNOWLEDGED';
    case ApiKeyRegenerated = 'API_KEY_REGENERATED';
    // SaaS.2: identity lifecycle and platform operator governance. No event ever carries a token, code or secret.
    case InvitationIssued = 'INVITATION_ISSUED';
    case InvitationAccepted = 'INVITATION_ACCEPTED';
    case InvitationRevoked = 'INVITATION_REVOKED';
    case PasswordResetRequested = 'PASSWORD_RESET_REQUESTED';
    // Owner decision 2026-10-31: a generated temporary password (e-mailed or shown once); never the password itself.
    case TemporaryPasswordIssued = 'TEMPORARY_PASSWORD_ISSUED';
    case EmailVerified = 'EMAIL_VERIFIED';
    case SessionsRevoked = 'SESSIONS_REVOKED';
    case PlatformAccessStarted = 'PLATFORM_ACCESS_STARTED';
    case PlatformAccessEnded = 'PLATFORM_ACCESS_ENDED';
    case SigningSecretRotated = 'SIGNING_SECRET_ROTATED';
    // SaaS.3: commercial entitlement configuration (never individual entitlement checks, which are observability).
    case EntitlementConfigured = 'ENTITLEMENT_CONFIGURED';
    case EntitlementSet = 'ENTITLEMENT_SET';
    case EntitlementEnded = 'ENTITLEMENT_ENDED';
    case EntitlementOverrideGranted = 'ENTITLEMENT_OVERRIDE_GRANTED';
    case EntitlementOverrideRevoked = 'ENTITLEMENT_OVERRIDE_REVOKED';
    // SaaS.4: the commercial plan catalogue (platform chain) and tenant plan assignments (tenant and platform chains).
    case PlanCreated = 'PLAN_CREATED';
    case PlanUpdated = 'PLAN_UPDATED';
    case PlanVersionDrafted = 'PLAN_VERSION_DRAFTED';
    case PlanVersionEdited = 'PLAN_VERSION_EDITED';
    case PlanVersionPublished = 'PLAN_VERSION_PUBLISHED';
    case PlanVersionRetired = 'PLAN_VERSION_RETIRED';
    case PlanAssigned = 'PLAN_ASSIGNED';
    case PlanAssignmentEnded = 'PLAN_ASSIGNMENT_ENDED';
    // SaaS.6: the commercial subscription lifecycle (tenant and platform chains; module "subscriptions").
    case TrialStarted = 'TRIAL_STARTED';
    case TrialExtended = 'TRIAL_EXTENDED';
    case TrialConverted = 'TRIAL_CONVERTED';
    case SubscriptionActivated = 'SUBSCRIPTION_ACTIVATED';
    case SubscriptionRenewed = 'SUBSCRIPTION_RENEWED';
    case GraceEntered = 'GRACE_ENTERED';
    case GraceExtended = 'GRACE_EXTENDED';
    case SubscriptionReactivated = 'SUBSCRIPTION_REACTIVATED';
    case SubscriptionExpired = 'SUBSCRIPTION_EXPIRED';
    case SubscriptionCancelled = 'SUBSCRIPTION_CANCELLED';
    case SubscriptionPlanChanged = 'SUBSCRIPTION_PLAN_CHANGED';
    // SaaS.7: billing, tax and payments (platform chain; tenant records also on the tenant chain).
    case BillingMarketCreated = 'BILLING_MARKET_CREATED';
    case BillingMarketUpdated = 'BILLING_MARKET_UPDATED';
    case PriceCreated = 'PRICE_CREATED';
    case PriceVersionDrafted = 'PRICE_VERSION_DRAFTED';
    case PriceVersionPublished = 'PRICE_VERSION_PUBLISHED';
    case PriceVersionRetired = 'PRICE_VERSION_RETIRED';
    case SupplierProfileRecorded = 'SUPPLIER_PROFILE_RECORDED';
    case SupplierProfileProposed = 'SUPPLIER_PROFILE_PROPOSED';
    case InvoiceSeriesCreated = 'INVOICE_SERIES_CREATED';
    case InvoiceSeriesClosed = 'INVOICE_SERIES_CLOSED';
    case TaxRuleDrafted = 'TAX_RULE_DRAFTED';
    case TaxRuleSubmitted = 'TAX_RULE_SUBMITTED';
    case TaxRuleVerified = 'TAX_RULE_VERIFIED';
    case TaxRuleRetired = 'TAX_RULE_RETIRED';
    case TaxRuleRejected = 'TAX_RULE_REJECTED';
    case BillingProfileRecorded = 'BILLING_PROFILE_RECORDED';
    case BillingTermsSet = 'BILLING_TERMS_SET';
    case InvoiceDrafted = 'INVOICE_DRAFTED';
    case InvoiceIssued = 'INVOICE_ISSUED';
    case InvoiceDiscarded = 'INVOICE_DISCARDED';
    case InvoicePaid = 'INVOICE_PAID';
    case PaymentInitiated = 'PAYMENT_INITIATED';
    case PaymentRecorded = 'PAYMENT_RECORDED';
    case PaymentPending = 'PAYMENT_PENDING';
    case PaymentSucceeded = 'PAYMENT_SUCCEEDED';
    case PaymentFailed = 'PAYMENT_FAILED';
    case PaymentCancelled = 'PAYMENT_CANCELLED';
    case PaymentReconciliationException = 'PAYMENT_RECONCILIATION_EXCEPTION';
    case PaymentExceptionResolved = 'PAYMENT_EXCEPTION_RESOLVED';
    // SaaS.7 completion: billing periods, notices, maker-checker, credit notes, refunds, TDS, write-offs, settlement.
    case BillingPeriodCalculated = 'BILLING_PERIOD_CALCULATED';
    case BillingPeriodRedrafted = 'BILLING_PERIOD_REDRAFTED';
    case PriceNoticeRecorded = 'PRICE_NOTICE_RECORDED';
    case PriceNoticeApplied = 'PRICE_NOTICE_APPLIED';
    case ApprovalRequested = 'FINANCIAL_APPROVAL_REQUESTED';
    case ApprovalApproved = 'FINANCIAL_APPROVAL_APPROVED';
    case ApprovalRejected = 'FINANCIAL_APPROVAL_REJECTED';
    case ApprovalWithdrawn = 'FINANCIAL_APPROVAL_WITHDRAWN';
    case CreditNoteIssued = 'CREDIT_NOTE_ISSUED';
    case InvoiceCredited = 'INVOICE_CREDITED';
    case InvoiceWrittenOff = 'INVOICE_WRITTEN_OFF';
    case InvoicePartiallyPaid = 'INVOICE_PARTIALLY_PAID';
    case TdsClaimRecorded = 'TDS_CLAIM_RECORDED';
    case TdsClaimCertified = 'TDS_CLAIM_CERTIFIED';
    case RefundStarted = 'REFUND_STARTED';
    case RefundSucceeded = 'REFUND_SUCCEEDED';
    case RefundFailed = 'REFUND_FAILED';
    case PaymentSettlementRecorded = 'PAYMENT_SETTLEMENT_RECORDED';
    // SaaS.7 configuration: negotiated prices, policies and statutory parameters, the statutory dataset.
    case NegotiatedPriceCreated = 'NEGOTIATED_PRICE_CREATED';
    case NegotiatedPriceVersionDrafted = 'NEGOTIATED_PRICE_VERSION_DRAFTED';
    case NegotiatedPriceVersionPublished = 'NEGOTIATED_PRICE_VERSION_PUBLISHED';
    case NegotiatedPriceVersionRetired = 'NEGOTIATED_PRICE_VERSION_RETIRED';
    case ConfigurationProposed = 'CONFIGURATION_PROPOSED';
    case ConfigurationApproved = 'CONFIGURATION_APPROVED';
    case StatutoryDatasetLoaded = 'STATUTORY_DATASET_LOADED';
    case StatutoryDatasetActivated = 'STATUTORY_DATASET_ACTIVATED';
    // SaaS.8: platform operations and tenant lifecycle (both chains unless noted).
    case TenantProfileChanged = 'TENANT_PROFILE_CHANGED';
    case InvitationFailed = 'INVITATION_FAILED';
    case DeferredWorkReleased = 'DEFERRED_WORK_RELEASED';
    case NotificationResent = 'NOTIFICATION_RESENT'; // tenant chain
    // HROne parity WO-2: HR e-mailed an employee from the Employee 360 or a register (subject and recipients; never the body).
    case EmployeeEmailed = 'EMPLOYEE_EMAILED';
    // HROne parity WO-13: an issued letter withdrawn from the employee (kept), replaced by a newer letter, e-mailed (recipients'
    // kinds and the number of copies; never the body).
    case LetterRevoked = 'LETTER_REVOKED';
    case LetterSuperseded = 'LETTER_SUPERSEDED';
    case LetterEmailed = 'LETTER_EMAILED';
    // HROne parity WO-14: a bulk share of ready-made documents ran (counts, never the files), and a shared document was
    // unpublished (hidden from the employee, kept).
    case DocumentsShared = 'DOCUMENTS_SHARED';
    case DocumentUnpublished = 'DOCUMENT_UNPUBLISHED';
    // Documents governance: someone outside a restricted document type's roles tried to open one of its documents; a legal
    // hold placed on / released from one document; retention archived a document or deleted its file (the record stays).
    case DocumentAccessDenied = 'DOCUMENT_ACCESS_DENIED';
    case DocumentLegalHoldPlaced = 'DOCUMENT_LEGAL_HOLD_PLACED';
    case DocumentLegalHoldReleased = 'DOCUMENT_LEGAL_HOLD_RELEASED';
    case DocumentRetentionArchived = 'DOCUMENT_RETENTION_ARCHIVED';
    case DocumentFileDeleted = 'DOCUMENT_FILE_DELETED';
    // SaaS.9: data export, offboarding, legal holds, retention and deletion (platform chain; tenant chain while it exists).
    case OffboardingRequested = 'OFFBOARDING_REQUESTED';
    case OffboardingCancelled = 'OFFBOARDING_CANCELLED';
    case TenantClosed = 'TENANT_CLOSED';
    case TenantReopened = 'TENANT_REOPENED';
    case OffboardingCompleted = 'OFFBOARDING_COMPLETED';
    case ExportRequested = 'EXPORT_REQUESTED';
    case ExportStarted = 'EXPORT_STARTED';
    case ExportCompleted = 'EXPORT_COMPLETED';
    case ExportFailed = 'EXPORT_FAILED';
    case ExportRetried = 'EXPORT_RETRIED';
    case ExportDownloaded = 'EXPORT_DOWNLOADED';
    case ExportPassphraseRevealed = 'EXPORT_PASSPHRASE_REVEALED';
    case ExportDelivered = 'EXPORT_DELIVERED';
    case ExportWaived = 'EXPORT_WAIVED';
    case ExportExpired = 'EXPORT_EXPIRED';
    case LegalHoldPlaced = 'LEGAL_HOLD_PLACED';
    case LegalHoldReleaseRequested = 'LEGAL_HOLD_RELEASE_REQUESTED';
    case LegalHoldReleased = 'LEGAL_HOLD_RELEASED';
    case LegalHoldReleaseDeclined = 'LEGAL_HOLD_RELEASE_DECLINED';
    case RetentionPolicyProposed = 'RETENTION_POLICY_PROPOSED';
    case RetentionPolicyApproved = 'RETENTION_POLICY_APPROVED';
    case RetentionPolicyRejected = 'RETENTION_POLICY_REJECTED';
    case RetentionPolicyWithdrawn = 'RETENTION_POLICY_WITHDRAWN';
    case RetentionTermProposed = 'RETENTION_TERM_PROPOSED';
    case RetentionTermApproved = 'RETENTION_TERM_APPROVED';
    case RetentionTermRejected = 'RETENTION_TERM_REJECTED';
    case RetentionTermWithdrawn = 'RETENTION_TERM_WITHDRAWN';
    case RetentionEvaluated = 'RETENTION_EVALUATED';
    case DeletionPlanned = 'DELETION_PLANNED';
    case DeletionApproved = 'DELETION_APPROVED';
    case DeletionRejected = 'DELETION_REJECTED';
    case DeletionCancelled = 'DELETION_CANCELLED';
    case DeletionStarted = 'DELETION_STARTED';
    case DeletionCompleted = 'DELETION_COMPLETED';
    case DeletionFailed = 'DELETION_FAILED';
    case DeletionRetried = 'DELETION_RETRIED';
    case DeletionCertified = 'DELETION_CERTIFIED';
    case ExternalDeletionConfirmed = 'EXTERNAL_DELETION_CONFIRMED';
    // SaaS.12: a restored database predates a certified deletion (deletion register): contained, to be re-applied.
    case DeletionReapplicationRequired = 'DELETION_REAPPLICATION_REQUIRED';
    // SaaS.10: self-service signup (platform chain; the application reference, never the applicant's e-mail or name).
    case SignupStarted = 'SIGNUP_STARTED';
    case SignupEmailVerified = 'SIGNUP_EMAIL_VERIFIED';
    case SignupSubmitted = 'SIGNUP_SUBMITTED';
    case SignupApproved = 'SIGNUP_APPROVED';
    case SignupRejected = 'SIGNUP_REJECTED';
    case SignupCancelled = 'SIGNUP_CANCELLED';
    case SignupExpired = 'SIGNUP_EXPIRED';
    case SignupProvisioningStarted = 'SIGNUP_PROVISIONING_STARTED';
    case SignupProvisioned = 'SIGNUP_PROVISIONED';
    case SignupProvisioningFailed = 'SIGNUP_PROVISIONING_FAILED';
    case SignupManualReview = 'SIGNUP_MANUAL_REVIEW';
    case SignupActivated = 'SIGNUP_ACTIVATED';
    case SignupEmailSent = 'SIGNUP_EMAIL_SENT';
    case SignupEmailFailed = 'SIGNUP_EMAIL_FAILED';
    case SignupActivationResent = 'SIGNUP_ACTIVATION_RESENT';
    // HROne setup parity (TO-8): an attendance device or sync server stopped sending punches and was reported.
    case AttendanceDeviceAlerted = 'ATTENDANCE_DEVICE_ALERTED';
    // HROne parity RQ-2: a requester reminded the approvers of their request / informed colleagues of it (ids, never text).
    case RequestReminderSent = 'REQUEST_REMINDER_SENT';
    case RequestIntimated = 'REQUEST_INTIMATED';
    // HROne parity RQ-8: a system-generated workflow task closed as not relevant (with the reason), and brought back.
    case TaskNotRelevant = 'TASK_NOT_RELEVANT';
    case TaskRestored = 'TASK_RESTORED';
    // Operability: a platform operator retried or forgot failed queue jobs (counts, job names, queues, ids; never the
    // payload), or marked a recorded error resolved (platform chain).
    case FailedJobsRetried = 'FAILED_JOBS_RETRIED';
    case FailedJobsForgotten = 'FAILED_JOBS_FORGOTTEN';
    case PlatformErrorResolved = 'PLATFORM_ERROR_RESOLVED';
    // Messages: an administrator looked up a colleague's conversations / opened one, with the reason (never what was written).
    case ConversationsReviewed = 'CONVERSATIONS_REVIEWED';
    case ConversationReviewed = 'CONVERSATION_REVIEWED';

    public function label(): string
    {
        return ucwords(strtolower(str_replace('_', ' ', $this->value)));
    }
}
