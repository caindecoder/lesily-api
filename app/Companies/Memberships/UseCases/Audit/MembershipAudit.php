<?php

namespace App\Companies\Memberships\UseCases\Audit;

use App\Models\User;
use App\Companies\Entities\CompanyUser;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Values\FieldChanges;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Foundation\AuditTrail\UseCases\Audit\AuditTrailWriter;
use App\Foundation\AuditTrail\UseCases\Queries\MemberRoleCode;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * The audit rows about a member, written inside the caller's transaction.
 */
class MembershipAudit
{
    public function __construct(
        protected readonly MemberRoleCode $memberRoleCode,
        protected readonly AuditTrailWriter $auditTrailWriter,
    ) {}

    public function roleChanged(RoleChange $roleChange, User $actor, RequestOrigin $requestOrigin): void
    {
        $companyUser = $roleChange->companyUser->refresh();

        $this->auditTrailWriter->write([
            ...$this->rowOf($companyUser, $roleChange->causeAggregateUuid),
            ...$this->auditTrailWriter->actorAndOrigin($actor, $roleChange->actorRoleCode ?? $this->memberRoleCode->of($actor, $companyUser->company_id), $requestOrigin),
            'metadata' => [
                'membership_id' => $companyUser->getKey(),
                'changes' => ['role' => ['from' => $roleChange->fromRoleCode, 'to' => $companyUser->role()->sole()->code]],
            ],
        ], AuditAction::RoleChanged, 'warning');
    }

    public function removed(CompanyUser $companyUser, User $actor, RequestOrigin $requestOrigin): void
    {
        $this->auditTrailWriter->write([
            ...$this->rowOf($companyUser, $companyUser->getKey()),
            ...$this->auditTrailWriter->actorAndOrigin($actor, $this->memberRoleCode->of($actor, $companyUser->company_id), $requestOrigin),
            'metadata' => [
                'membership_id' => $companyUser->getKey(),
                'role_code' => $companyUser->role()->sole()->code,
            ],
        ], AuditAction::MemberRemoved, 'warning');
    }

    public function emergencyContactSet(CompanyUser $companyUser, FieldChanges $fieldChanges, RequestOrigin $requestOrigin): void
    {
        if ($fieldChanges->isEmpty()) {
            return;
        }

        $owner = $companyUser->user()->sole();

        $this->auditTrailWriter->write([
            ...$this->rowOf($companyUser, $owner->getKey()),
            ...$this->auditTrailWriter->actorAndOrigin($owner, $this->memberRoleCode->of($owner, $companyUser->company_id), $requestOrigin),
            'metadata' => [
                'membership_id' => $companyUser->getKey(),
                'changes' => $fieldChanges->toArray(),
            ],
        ], AuditAction::EmergencyContactUpdated, 'info');
    }

    /** @return array<string, mixed> */
    protected function rowOf(CompanyUser $companyUser, string $causeAggregateUuid): array
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $causeAggregateUuid)
            ->latest('id')
            ->firstOrFail();
        $member = $companyUser->user()->sole();

        return [
            'company_id' => $companyUser->company_id,
            'stored_event_id' => $eloquentStoredEvent->getKey(),
            'event_class' => class_basename($eloquentStoredEvent->event_class),
            'subject_type' => AuditSubjectType::User,
            'subject_id' => $member->getKey(),
            'subject_label' => $member->name,
        ];
    }
}
