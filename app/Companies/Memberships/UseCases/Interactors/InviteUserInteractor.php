<?php

namespace App\Companies\Memberships\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Mail;
use App\Companies\Entities\CompanyUser;
use App\Companies\Memberships\Entities\Invitation;
use App\Companies\Memberships\Mail\InvitationMail;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Memberships\Aggregates\UserMembership;
use App\Companies\Memberships\Services\InvitationAllowance;
use App\Companies\Memberships\UseCases\Audit\InvitationAudit;
use App\Companies\Memberships\Exceptions\AlreadyMemberException;
use App\Companies\Memberships\UseCases\Commands\InviteUserCommand;
use App\Companies\Memberships\UseCases\Commands\CreateInvitationCommand;
use App\Companies\Memberships\Exceptions\InvitationAllowanceExceededException;

/**
 * Invite a user to the company (UC-1-018): guard, mint the bearer token, record
 * UserInvited (tokenHash only — D3), and dispatch the accept-link email INLINE —
 * a reactor only sees the event, which deliberately lacks the plaintext
 * (ForgotPasswordInteractor precedent; R8).
 */
class InviteUserInteractor
{
    public function __construct(
        private InvitationAllowance $invitationAllowance,
        private InvitationAudit $invitationAudit,
    ) {}

    /**
     * @throws InvitationAllowanceExceededException
     */
    public function execute(InviteUserCommand $inviteUserCommand, User $actor, RequestOrigin $requestOrigin): Invitation
    {
        $this->invitationAllowance->spend($actor, 1);

        return $this->invite($inviteUserCommand, $actor, $requestOrigin);
    }

    /**
     * The invite itself, with no allowance spent — bulk invite spends its batch first.
     */
    public function invite(InviteUserCommand $inviteUserCommand, User $actor, RequestOrigin $requestOrigin): Invitation
    {
        $company = $inviteUserCommand->company;
        $userId = User::query()->where('email', $inviteUserCommand->email)->value('id');

        // A soft-deleted (removed) membership is NOT a member — its re-invite is
        // the D5b undelete-in-place path below, not an ALREADY_MEMBER rejection.
        if ($userId !== null && $company->users()->whereKey($userId)->wherePivotNull('deleted_at')->exists()) {
            throw new AlreadyMemberException;
        }

        // One live invitation per (company, email): a standing pending invite is
        // rejected the same way — rotating its token is Resend's job (UC-1-021).
        // (Live = unaccepted + not-revoked + unexpired; a revoked invitation is
        // terminal, so its email re-invites into a fresh row — R6 s111.)
        $hasLivePendingInvitation = Invitation::query()
            ->where('company_id', $company->getKey())
            ->where('email', $inviteUserCommand->email)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->exists();

        if ($hasLivePendingInvitation) {
            throw AlreadyMemberException::pendingInvitation();
        }

        // A removed member's re-invite resumes their membership stream (stable
        // UUID = the soft-deleted pivot's id — D5b); a fresh invite opens a new one.
        $membershipId = $this->removedMembershipId($company, $userId) ?? Str::uuid7()->toString();
        $plaintextToken = Str::random(40);

        $invitation = DB::transaction(function () use ($membershipId, $company, $inviteUserCommand, $actor, $plaintextToken, $requestOrigin): Invitation {
            UserMembership::retrieve($membershipId)
                ->invite(CreateInvitationCommand::from([
                    'company' => $company,
                    'email' => $inviteUserCommand->email,
                    'role' => Role::query()->where('code', $inviteUserCommand->roleCode)->sole(),
                    'invitedBy' => $actor,
                    'plaintextToken' => $plaintextToken,
                ]))
                ->persist();

            $invitation = Invitation::query()->with('role')->findOrFail($membershipId);
            $this->invitationAudit->invited($invitation, $actor, $requestOrigin);

            return $invitation;
        });

        Mail::to($inviteUserCommand->email)->queue(new InvitationMail(
            companyName: $company->name,
            email: $inviteUserCommand->email,
            plaintextToken: $plaintextToken,
            expiresAt: $invitation->expires_at,
        ));

        return $invitation;
    }

    protected function removedMembershipId(Company $company, ?string $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        // The pivot is UUID-keyed (HasUuids), so the column yields ?string.
        return CompanyUser::onlyTrashed()
            ->where('company_id', $company->getKey())
            ->where('user_id', $userId)
            ->value('id');
    }
}
