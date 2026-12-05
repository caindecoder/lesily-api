<?php

namespace App\Foundation\Auth\Aggregates;

use Carbon\CarbonImmutable;
use App\Foundation\EventStore\AggregateRoot;
use App\Foundation\Auth\Events\User2FAEnabled;
use App\Foundation\Auth\Events\User2FADisabled;
use App\Foundation\Auth\Events\UserPasswordReset;
use App\Foundation\Auth\Events\UserPasswordChanged;
use App\Foundation\Auth\Events\UserGoogleOAuthLinked;
use App\Foundation\Auth\Events\User2FARecoveryCodeUsed;
use App\Foundation\Auth\Events\UserGoogleOAuthUnlinked;
use App\Foundation\Auth\Events\User2FARecoveryCodesRegenerated;
use App\Foundation\Auth\Exceptions\GoogleAlreadyLinkedException;

/**
 * The sign-in half of a users row's history: password, 2FA and the Google link. It loads
 * the same id as User and writes the same stream; one request never holds both unsaved.
 */
class UserAuthentication extends AggregateRoot
{
    protected bool $twoFactorEnabled = false;

    protected bool $googleLinked = false;

    public function confirmTwoFactor(): static
    {
        if ($this->twoFactorEnabled) {
            return $this;
        }

        return $this->recordThat(new User2FAEnabled(
            userId: $this->uuid(),
            confirmedAt: CarbonImmutable::now(),
        ));
    }

    public function linkGoogleOAuth(string $googleSubjectId): static
    {
        if ($this->googleLinked) {
            throw GoogleAlreadyLinkedException::alreadyLinked();
        }

        return $this->recordThat(new UserGoogleOAuthLinked(
            userId: $this->uuid(),
            googleSubjectId: $googleSubjectId,
            linkedAt: CarbonImmutable::now(),
        ));
    }

    public function unlinkGoogleOAuth(): static
    {
        return $this->recordThat(new UserGoogleOAuthUnlinked(
            userId: $this->uuid(),
            unlinkedAt: CarbonImmutable::now(),
        ));
    }

    public function useRecoveryCode(int $remaining): static
    {
        return $this->recordThat(new User2FARecoveryCodeUsed(
            userId: $this->uuid(),
            remaining: $remaining,
        ));
    }

    /**
     * Guardless (mirrors useRecoveryCode, not the guarded confirmTwoFactor): the disable
     * interactor's read-model not-enabled check is the gate, and the happy path drives the
     * aggregate from a factory-arranged user with no replayed User2FAEnabled — a guard would
     * swallow the marker. applyUser2FADisabled resets the flag so a later re-enable records.
     */
    public function disableTwoFactor(): static
    {
        return $this->recordThat(new User2FADisabled(
            userId: $this->uuid(),
            disabledAt: CarbonImmutable::now(),
        ));
    }

    /**
     * Guardless with no apply (mirrors useRecoveryCode): rotating the recovery codes does
     * not change the enrollment state — the new hashes are written to the users column by
     * the interactor and this is a pure non-secret audit marker.
     */
    public function regenerateRecoveryCodes(): static
    {
        return $this->recordThat(new User2FARecoveryCodesRegenerated(
            userId: $this->uuid(),
            regeneratedAt: CarbonImmutable::now(),
        ));
    }

    /**
     * Guardless with no apply: the password is not aggregate state (no invariant on it) — it is a
     * projected read-model column. The interactor hashes the new password and passes the hash, so the
     * event carries the hash, never plaintext (as at register — though register hashes inside the
     * aggregate, this hashes in the interactor); the projector applies it to users.password. Event-sourced
     * precisely because that column is projected — a direct write would be reverted on replay.
     */
    public function changePassword(string $passwordHash): static
    {
        return $this->recordThat(new UserPasswordChanged(
            userId: $this->uuid(),
            passwordHash: $passwordHash,
            changedAt: CarbonImmutable::now(),
        ));
    }

    /**
     * Guardless with no apply (mirrors changePassword): the password is not aggregate state — it is a
     * projected read-model column. The interactor (inside the broker's reset callback) hashes the new
     * password and passes the hash, so the event carries the hash, never plaintext; the projector applies
     * it to users.password. Event-sourced precisely because that column is projected — a direct write
     * would be reverted on replay.
     */
    public function resetPassword(string $passwordHash): static
    {
        return $this->recordThat(new UserPasswordReset(
            userId: $this->uuid(),
            passwordHash: $passwordHash,
            resetAt: CarbonImmutable::now(),
        ));
    }

    protected function applyUser2FAEnabled(User2FAEnabled $user2FAEnabled): void
    {
        $this->twoFactorEnabled = true;
    }

    protected function applyUser2FADisabled(User2FADisabled $user2FADisabled): void
    {
        $this->twoFactorEnabled = false;
    }

    protected function applyUserGoogleOAuthLinked(UserGoogleOAuthLinked $userGoogleOAuthLinked): void
    {
        $this->googleLinked = true;
    }

    protected function applyUserGoogleOAuthUnlinked(UserGoogleOAuthUnlinked $userGoogleOAuthUnlinked): void
    {
        $this->googleLinked = false;
    }
}
