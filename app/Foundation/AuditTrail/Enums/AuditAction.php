<?php

namespace App\Foundation\AuditTrail\Enums;

enum AuditAction: string
{
    case DsarRequested = 'dsar_requested';
    case DsarWithdrawn = 'dsar_withdrawn';
    case DsarDownloaded = 'dsar_downloaded';
    case DsarFulfilled = 'dsar_fulfilled';
    case DsarRejected = 'dsar_rejected';
    case DsarDownloadExpired = 'dsar_download_expired';
    case DsarDeadlineMissed = 'dsar_deadline_missed';
    case DsarAdminViewed = 'dsar_admin_viewed';
    case DsarQueueViewed = 'dsar_queue_viewed';
    case CaseOpened = 'case_opened';
    case CaseVerified = 'case_verified';
    case CaseExecuted = 'case_executed';
    case CaseRejected = 'case_rejected';
    case CaseViewed = 'case_viewed';
    case CaseQueueViewed = 'case_queue_viewed';
    case AdminReviewed = 'admin_reviewed';
    case BreachRecorded = 'breach_recorded';
    case BreachAdminViewed = 'breach_admin_viewed';
    case BreachQueueViewed = 'breach_queue_viewed';
    case BreachCompaniesNotified = 'breach_companies_notified';
    case BreachFilingRequested = 'breach_filing_requested';
    case BreachFiledWithRegulator = 'breach_filed_with_regulator';
    case BreachDeadlineMissed = 'breach_deadline_missed';
    case BreachAmended = 'breach_amended';
    case BreachCompanyAdded = 'breach_company_added';
    case BreachResolved = 'breach_resolved';
    case BreachMarkedFalseAlarm = 'breach_marked_false_alarm';
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case TwoFactorEnabled = 'two_factor_enabled';
    case TwoFactorDisabled = 'two_factor_disabled';
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    case UserInvited = 'user_invited';
    case BulkInviteSent = 'bulk_invite_sent';
    case InvitationResent = 'invitation_resent';
    case InvitationRevoked = 'invitation_revoked';
    case InvitationAccepted = 'invitation_accepted';
    case RoleChanged = 'role_changed';
    case MemberRemoved = 'member_removed';
    case UserRegistered = 'user_registered';
    case CompanyCreated = 'company_created';
    case ConsentRecorded = 'consent_recorded';
    case TrialExpired = 'trial_expired';
    case ProfileUpdated = 'profile_updated';
    case EmergencyContactUpdated = 'emergency_contact_updated';
    case CompanyDetailsUpdated = 'company_details_updated';
    case CompanySettingsUpdated = 'company_settings_updated';
    case CompanySettingReset = 'company_setting_reset';
    case DataProtectionOfficerSet = 'data_protection_officer_set';
    case DataProtectionOfficerRemoved = 'data_protection_officer_removed';
    case AuditLogsExported = 'audit_logs_exported';
    case AccessLogPurged = 'access_log_purged';
    case NotificationPreferencesChanged = 'notification_preferences_changed';
    case CompanyListViewed = 'company_list_viewed';
    case CompanyViewed = 'company_viewed';
    case EmergencyContactViewed = 'emergency_contact_viewed';
    case InvoiceListViewed = 'invoice_list_viewed';
    case AuditTrailViewed = 'audit_trail_viewed';

    /**
     * The actions the audit logs show beside the access log.
     *
     * @var list<AuditAction>
     */
    public const array SECURITY_ACTIONS = [
        self::PasswordChanged,
        self::PasswordReset,
        self::TwoFactorEnabled,
        self::TwoFactorDisabled,
        self::RecoveryCodesRegenerated,
        self::RoleChanged,
        self::MemberRemoved,
        self::DsarDownloaded,
        self::AuditLogsExported,
    ];
}
