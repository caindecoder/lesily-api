<?php

namespace App\Foundation\Auth\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\Auth\UseCases\TokenRevoker;
use App\Foundation\Auth\UseCases\PasswordVerifier;
use App\Foundation\Auth\Aggregates\UserAuthentication;
use App\Foundation\Auth\Exceptions\GoogleNotLinkedException;
use App\Foundation\Auth\UseCases\Commands\UnlinkGoogleAccountCommand;

class UnlinkGoogleAccountInteractor
{
    public function __construct(
        private PasswordVerifier $passwordVerifier,
        private TokenRevoker $tokenRevoker,
    ) {}

    public function execute(User $user, UnlinkGoogleAccountCommand $unlinkGoogleAccountCommand, string $currentTokenId): void
    {
        if ($user->google_id === null) {
            throw new GoogleNotLinkedException;
        }

        $this->passwordVerifier->verify($user, $unlinkGoogleAccountCommand->password);

        DB::transaction(function () use ($user): void {
            UserAuthentication::retrieve($user->getKey())->unlinkGoogleOAuth()->persist();
        });

        $this->tokenRevoker->revokeAllForUserExcept($user, $currentTokenId);
    }
}
