<?php

namespace App\Companies\Memberships\UseCases\Interactors;

use App\Models\User;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Memberships\Services\InvitationAllowance;
use App\Companies\Memberships\UseCases\Audit\BulkInviteSent;
use App\Companies\Memberships\UseCases\Audit\InvitationAudit;
use App\Companies\Memberships\Exceptions\AlreadyMemberException;
use App\Companies\Memberships\UseCases\Commands\InviteUserCommand;
use App\Companies\Memberships\UseCases\Results\BulkInviteRowResult;
use App\Companies\Memberships\UseCases\Commands\BulkInviteUsersCommand;
use App\Companies\Memberships\Exceptions\InvitationAllowanceExceededException;

/**
 * Bulk invite (UC-1-020): each row runs through the single invite (UC-1-018), each
 * committing with its own audit row; the batch row follows, counting the rows sent.
 */
class BulkInviteUsersInteractor
{
    public function __construct(
        private InvitationAllowance $invitationAllowance,
        private InviteUserInteractor $inviteUserInteractor,
        private InvitationAudit $invitationAudit,
    ) {}

    /**
     * @return list<BulkInviteRowResult>
     *
     * @throws InvitationAllowanceExceededException
     */
    public function execute(BulkInviteUsersCommand $bulkInviteUsersCommand, User $actor, RequestOrigin $requestOrigin): array
    {
        $this->invitationAllowance->spend($actor, count($bulkInviteUsersCommand->invitations));

        $invites = array_map(
            fn (array $row): InviteUserCommand => InviteUserCommand::from([...$row, 'company' => $bulkInviteUsersCommand->company]),
            $bulkInviteUsersCommand->invitations,
        );

        $results = array_map(fn (InviteUserCommand $inviteUserCommand): BulkInviteRowResult => $this->inviteRow($inviteUserCommand, $actor, $requestOrigin), $invites);

        $sent = count(array_filter($results, fn (BulkInviteRowResult $bulkInviteRowResult): bool => $bulkInviteRowResult->wasSent()));
        if ($sent > 0) {
            $this->invitationAudit->bulkInviteSent(new BulkInviteSent($bulkInviteUsersCommand->company, $sent), $actor, $requestOrigin);
        }

        return $results;
    }

    protected function inviteRow(InviteUserCommand $inviteUserCommand, User $actor, RequestOrigin $requestOrigin): BulkInviteRowResult
    {
        try {
            $this->inviteUserInteractor->invite($inviteUserCommand, $actor, $requestOrigin);
        } catch (AlreadyMemberException $alreadyMemberException) {
            return new BulkInviteRowResult($inviteUserCommand->email, $inviteUserCommand->roleCode, $alreadyMemberException->getMessage());
        }

        return new BulkInviteRowResult($inviteUserCommand->email, $inviteUserCommand->roleCode);
    }
}
