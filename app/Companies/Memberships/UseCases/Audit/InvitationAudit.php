<?php

namespace App\Companies\Memberships\UseCases\Audit;

use App\Models\User;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Memberships\Entities\Invitation;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Foundation\AuditTrail\UseCases\Audit\AuditTrailWriter;
use App\Foundation\AuditTrail\UseCases\Queries\MemberRoleCode;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * The audit rows of the invitation actions: each invitation's row inside the
 * caller's transaction; a bulk invite's batch row on its own, after its rows.
 */
class InvitationAudit
{
    public function __construct(
        protected readonly MemberRoleCode $memberRoleCode,
        protected readonly AuditTrailWriter $auditTrailWriter,
    ) {}

    public function invited(Invitation $invitation, User $actor, RequestOrigin $requestOrigin): void
    {
        $this->write($this->rowOf($invitation, $actor, $requestOrigin), AuditAction::UserInvited);
    }

    public function resent(Invitation $invitation, User $actor, RequestOrigin $requestOrigin): void
    {
        $this->write($this->rowOf($invitation, $actor, $requestOrigin), AuditAction::InvitationResent);
    }

    public function revoked(Invitation $invitation, User $actor, RequestOrigin $requestOrigin): void
    {
        $this->write($this->rowOf($invitation, $actor, $requestOrigin), AuditAction::InvitationRevoked);
    }

    public function accepted(Invitation $invitation, User $invitee, RequestOrigin $requestOrigin): void
    {
        $this->write($this->rowOf($invitation, $invitee, $requestOrigin), AuditAction::InvitationAccepted);
    }

    public function bulkInviteSent(BulkInviteSent $bulkInviteSent, User $actor, RequestOrigin $requestOrigin): void
    {
        $this->write([
            ...$this->actorAndOrigin($actor, $bulkInviteSent->company->getKey(), $requestOrigin),
            'company_id' => $bulkInviteSent->company->getKey(),
            'stored_event_id' => null,
            'event_class' => 'BulkInviteSent',
            'subject_type' => AuditSubjectType::Company,
            'subject_id' => $bulkInviteSent->company->getKey(),
            'subject_label' => null,
            'metadata' => ['count' => $bulkInviteSent->count],
        ], AuditAction::BulkInviteSent);
    }

    /** @return array<string, mixed> */
    protected function rowOf(Invitation $invitation, User $actor, RequestOrigin $requestOrigin): array
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $invitation->getKey())
            ->latest('id')
            ->firstOrFail();

        return [
            ...$this->actorAndOrigin($actor, $invitation->company_id, $requestOrigin),
            'company_id' => $invitation->company_id,
            'stored_event_id' => $eloquentStoredEvent->getKey(),
            'event_class' => class_basename($eloquentStoredEvent->event_class),
            'subject_type' => AuditSubjectType::Invitation,
            'subject_id' => $invitation->getKey(),
            'subject_label' => $invitation->email,
            'metadata' => ['role_code' => $invitation->role()->sole()->code],
        ];
    }

    /** @return array<string, mixed> */
    protected function actorAndOrigin(User $actor, string $companyId, RequestOrigin $requestOrigin): array
    {
        return $this->auditTrailWriter->actorAndOrigin($actor, $this->memberRoleCode->of($actor, $companyId), $requestOrigin);
    }

    /** @param array<string, mixed> $row */
    protected function write(array $row, AuditAction $auditAction): void
    {
        $this->auditTrailWriter->write($row, $auditAction, 'info');
    }
}
