<?php

namespace App\Foundation\Auth\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Foundation\Auth\UseCases\TokenRevoker;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\Auth\UseCases\CurrentSession;
use App\Foundation\Auth\UseCases\PasswordVerifier;
use App\Foundation\Auth\Aggregates\UserAuthentication;
use App\Foundation\AuditTrail\UseCases\Audit\UserLevelAudit;
use App\Foundation\Auth\UseCases\Commands\ChangePasswordCommand;

/**
 * Change own password (UC-1-016): re-authenticate the user with their current password, then
 * event-source the new password and revoke their OTHER sessions. The current-password gate is
 * the use case's policy (E07) — it MUST reject before any write so a wrong password leaves the
 * password and every session intact (the Minimal Guarantee). The current token id is resolved by
 * the delivery layer and passed in, keeping this interactor free of request-scoped Sanctum state.
 */
class ChangePasswordInteractor
{
    public function __construct(
        private PasswordVerifier $passwordVerifier,
        private TokenRevoker $tokenRevoker,
        private UserLevelAudit $userLevelAudit,
    ) {}

    public function execute(User $user, ChangePasswordCommand $changePasswordCommand, CurrentSession $currentSession): void
    {
        $this->passwordVerifier->verify($user, $changePasswordCommand->currentPassword);

        DB::transaction(function () use ($user, $changePasswordCommand, $currentSession): void {
            UserAuthentication::retrieve($user->getKey())
                ->changePassword(Hash::make($changePasswordCommand->newPassword))
                ->persist();

            $this->tokenRevoker->revokeAllForUserExcept($user, $currentSession->tokenId);

            $this->userLevelAudit->record($user, AuditAction::PasswordChanged, $currentSession->requestOrigin);
        });
    }
}
