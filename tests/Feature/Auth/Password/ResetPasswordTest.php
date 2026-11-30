<?php

namespace Tests\Feature\Auth\Password;

use App\Models\User;
use RuntimeException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\Auth\Events\UserPasswordReset;
use Tests\Feature\Foundation\InteractsWithQueuedReactors;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * Resetting a forgotten password via the emailed link (UC-1-008, reset portion). A guest submits a
 * single-use token + their email + a new password; a valid token replaces the password (event-sourced),
 * invalidates ALL of the user's sessions and confirms by email, while an invalid / expired / used token
 * is collapsed to a single 422 RESET_LINK_INVALID (the broker deletes a consumed token, so expired vs
 * used are indistinguishable — collapsing also avoids leaking token state).
 */
class ResetPasswordTest extends AuthTestCase
{
    use InteractsWithQueuedReactors;

    protected function setUp(): void
    {
        parent::setUp();

        // Error-path render parity (amendment M): APP_DEBUG=true (the local default) masks the prod
        // render path, so the 422/429 rejections below must render their mapped envelopes as CI/prod do.
        config(['app.debug' => false]);
    }

    // Sad
    #[Test]
    #[DataProvider('provideInvalidResetPayloads')]
    public function when_the_submission_is_invalid_then_it_is_rejected(array $payload, string $invalidField, string $expectedMessage): void
    {
        // Given an invalid reset-password submission
        // When it is submitted
        $response = $this->resetPassword($payload);

        // Then it is rejected as a validation error naming the offending field
        $this->assertValidationRejected($response, $invalidField, $expectedMessage);
    }

    #[Test]
    public function when_the_reset_token_was_never_issued_then_the_reset_is_refused(): void
    {
        // Given a member of two companies with an active session, and a token that was never issued
        $user = $this->aRegisteredUser();
        $this->inTwoCompanies($user);
        $this->aSessionFor($user);

        // When a reset is submitted with that garbage token
        $response = $this->resetPassword([
            'token' => 'never-issued-token',
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then it is refused, the password is untouched, the session survives (Minimal Guarantee), and nothing is audited
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::ResetLinkInvalid);
        $response->assertJsonPath('message', 'This reset link is invalid or has expired. Request a new one.'); // pins the non-leaking security copy (Infection-blind bootstrap)
        $this->assertResetRefused($user, self::LOGIN_PASSWORD, 1);
        $this->assertNothingAudited();
    }

    #[Test]
    public function when_the_reset_token_has_expired_then_the_reset_is_refused(): void
    {
        // Given a reset token that was issued more than 60 minutes ago
        $user = $this->aRegisteredUser();
        $token = $this->aResetTokenFor($user);
        $this->travel(61)->minutes();

        // When it is used to reset the password
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then it is refused with the same collapsed error and nothing changes
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::ResetLinkInvalid);
        $this->assertResetRefused($user, self::LOGIN_PASSWORD, 0);
    }

    #[Test]
    public function when_the_reset_token_has_already_been_used_then_the_reset_is_refused(): void
    {
        // Given a token already consumed by a successful reset
        $user = $this->aRegisteredUser();
        $token = $this->aResetTokenFor($user);
        $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ])->assertNoContent();

        // When the same token is submitted again
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reuse is refused with the collapsed error — the token is single-use
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::ResetLinkInvalid);
    }

    #[Test]
    public function when_the_email_does_not_match_the_token_then_the_reset_is_refused(): void
    {
        // Given a token issued for Alice and a second account, Bob
        $user = $this->aRegisteredUser();
        $otherUser = $this->aRegisteredUser('bob@contoso.lk');
        $aliceToken = $this->aResetTokenFor($user);

        // When Alice's token is submitted with Bob's email
        $response = $this->resetPassword([
            'token' => $aliceToken,
            'email' => $otherUser->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reset is refused and neither account's password changes (a token is bound to its email)
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::ResetLinkInvalid);
        $this->assertResetRefused($user, self::LOGIN_PASSWORD, 0);
        $this->assertResetRefused($otherUser, self::LOGIN_PASSWORD, 0);
    }

    #[Test]
    public function when_the_reset_projection_fails_then_the_password_sessions_and_link_are_untouched(): void
    {
        // Given a user on two devices with a valid reset token and a users projection that fails mid-reset
        $user = $this->aRegisteredUser();
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $token = $this->aResetTokenFor($user);
        $this->induceProjectorFailureFor(UserPasswordReset::class);

        // When they reset their password
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reset fails whole: the old password, both sessions, the link still usable, no event
        $this->assertResetRolledBack($response, $user);
    }

    #[Test]
    public function when_the_session_revocation_fails_then_the_password_reset_is_rolled_back(): void
    {
        // Given a user on two devices with a valid reset token and a session revocation that fails
        $user = $this->aRegisteredUser();
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $token = $this->aResetTokenFor($user);
        $this->bindThrowingTokenRevoker();

        // When they reset their password
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reset fails whole: the old password, both sessions, the link still usable, no event
        $this->assertResetRolledBack($response, $user);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_the_password_reset_is_rolled_back(): void
    {
        // Given a member on two devices with a valid reset token, and an audit trail that refuses the next row
        $user = $this->aRegisteredUser();
        $this->inTwoCompanies($user);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $token = $this->aResetTokenFor($user);
        $this->failTheAuditTrail();

        // When they reset their password
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reset fails whole and no audit row is left
        $this->assertResetRolledBack($response, $user);
        $this->assertNothingAudited();
    }

    #[Test]
    public function when_too_many_resets_are_attempted_then_they_are_throttled(): void
    {
        // Given the shared per-IP auth-tier allowance is exhausted against the reset endpoint
        $this->exhaustAuthLimit(10, '/api/v1/auth/reset-password');

        // When one more reset is attempted
        $response = $this->resetPassword([]);

        // Then the over-limit attempt is throttled — the reset endpoint is a brute-force surface
        $this->assertThrottled($response);
    }

    // Edge
    #[Test]
    public function when_the_confirmation_reactor_fails_after_the_reset_commits_then_the_reset_revocation_and_token_consumption_survive(): void
    {
        // Given a user on two devices with a valid reset token and a confirmation reactor that fails at delivery time
        $user = $this->aRegisteredUser();
        $webNewAccessToken = $this->aSessionFor($user, 'web');
        $mobileNewAccessToken = $this->aSessionFor($user, 'mobile');
        $token = $this->aResetTokenFor($user);
        Queue::fake();
        $this->bindThrowingPasswordChangedReactor();

        // When they reset their password and the deferred confirmation is drained
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);
        $response->assertNoContent();

        try {
            $this->runQueuedHandlersFor(UserPasswordReset::class);
            $this->fail('Draining the queued reactor should surface the induced failure.');
        } catch (AssertionFailedError $assertionFailedError) {
            throw $assertionFailedError;
        } catch (RuntimeException $runtimeException) {
            // Then the committed reset, the revocation of every session and the token consumption
            // survived the delivery failure
            $this->assertAllSessionsRevoked($response, $user, [$webNewAccessToken->plainTextToken, $mobileNewAccessToken->plainTextToken]);
            $this->assertResetSurvivedReactorFailure($user, $runtimeException);
        }
    }

    #[Test]
    public function when_the_password_is_reset_then_each_company_of_the_user_records_it(): void
    {
        // Given a user who owns one company and works for another, resetting from a known device
        $user = $this->aRegisteredUser();
        $this->inTwoCompanies($user);
        $token = $this->aResetTokenFor($user);
        $this->fromADevice();

        // When they reset their password
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then each company's audit trail records the reset, with the role the user holds there
        $this->assertAuditedInEachCompany($response, $user, AuditAction::PasswordReset);
        $this->assertDatabaseCount('audit_trail', 2);
    }

    // Happy
    #[Test]
    public function when_a_valid_reset_is_submitted_then_the_password_is_replaced(): void
    {
        // Given a registered user and a valid reset token issued for them
        $user = $this->aRegisteredUser();
        $token = $this->aResetTokenFor($user);

        // When they reset their password with a valid new one
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reset succeeds, the new password fully replaces the old one, and the write was event-sourced
        $response->assertNoContent();
        $this->assertPasswordReplaced($user, self::LOGIN_PASSWORD, self::NEW_PASSWORD);
        $this->assertResetWasEventSourced(self::NEW_PASSWORD);
    }

    #[Test]
    public function when_the_password_is_reset_then_all_sessions_are_revoked(): void
    {
        // Given a registered user signed in on two devices, with a valid reset token
        $user = $this->aRegisteredUser();
        $webNewAccessToken = $this->aSessionFor($user, 'web');
        $mobileNewAccessToken = $this->aSessionFor($user, 'mobile');
        $token = $this->aResetTokenFor($user);

        // When they reset their password
        $response = $this->resetPassword([
            'token' => $token,
            'email' => $user->email,
            'password' => self::NEW_PASSWORD,
        ]);

        // Then the reset succeeds and every one of their sessions is revoked (they re-log in with the new pw)
        $this->assertAllSessionsRevoked($response, $user, [$webNewAccessToken->plainTextToken, $mobileNewAccessToken->plainTextToken]);
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function provideInvalidResetPayloads(): array
    {
        return [
            'missing token' => [['email' => 'alice@contoso.lk', 'password' => self::NEW_PASSWORD], 'token', 'The token field is required.'],
            'missing email' => [['token' => 'a-token', 'password' => self::NEW_PASSWORD], 'email', 'The email field is required.'],
            'malformed email' => [['token' => 'a-token', 'email' => 'not-an-email', 'password' => self::NEW_PASSWORD], 'email', 'The email field must be a valid email address.'],
            'missing password' => [['token' => 'a-token', 'email' => 'alice@contoso.lk'], 'password', 'The password field is required.'],
            'password one below the minimum' => [['token' => 'a-token', 'email' => 'alice@contoso.lk', 'password' => 'Sh0rt!x'], 'password', 'The password field must be at least 8 characters.'],
            'password over the length cap' => [['token' => 'a-token', 'email' => 'alice@contoso.lk', 'password' => str_repeat('a', 256)], 'password', 'The password field must not be greater than 255 characters.'],
        ];
    }

    /**
     * The reset was refused: the original password still authenticates, the attempted new password
     * (self::NEW_PASSWORD) was NOT stored, and not a single session was revoked (the Minimal Guarantee —
     * goes RED if any write or revoke leaks past a refused reset).
     */
    protected function assertResetRefused(User $user, string $originalPassword, int $expectedSessions): void
    {
        $user = User::query()->whereKey($user->getKey())->firstOrFail();
        $this->assertTrue(Hash::check($originalPassword, $user->password), 'The original password must still authenticate.');
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $user->password), 'A rejected new password must not be stored.');
        $this->assertSame($expectedSessions, $user->tokens()->count(), 'A rejected reset must revoke no sessions.');
    }

    /**
     * The reset failed after its event write and was rolled back whole: a
     * 500, the original password and both sessions intact, the reset token
     * still stored for a retry, and no UserPasswordReset left on the stream.
     */
    protected function assertResetRolledBack(TestResponse $response, User $user): void
    {
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertResetRefused($user, self::LOGIN_PASSWORD, 2);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', UserPasswordReset::class)->count());
    }

    /**
     * The reset succeeded (204) and revoked ALL of the user's sessions — every prior token no longer
     * authenticates (forgetGuards forces a fresh DB re-check) and not one token row remains. Goes RED if
     * the revoke-all is a no-op — the TokenRevoker null (revoke-all) branch.
     *
     * @param  list<string>  $priorTokens
     */
    protected function assertAllSessionsRevoked(TestResponse $response, User $user, array $priorTokens): void
    {
        $response->assertNoContent();
        foreach ($priorTokens as $token) {
            $this->assertUnauthenticated($this->probeWith($token));
        }
        $this->assertSame(0, $user->tokens()->count(), 'A reset must revoke every one of the user\'s sessions.');
    }

    /**
     * The reset survived a delivery-time confirmation failure: the drained job surfaced the induced
     * failure (not some other error), the NEW password authenticates, and the broker consumed the
     * single-use token — the reactor failed AFTER the committed write and the steps that follow it.
     * Call it AFTER any token-count assertion: assertPasswordReplaced logs in and mints a token.
     */
    protected function assertResetSurvivedReactorFailure(User $user, RuntimeException $runtimeException): void
    {
        $this->assertSame('Induced delivery-time reactor failure.', $runtimeException->getMessage());
        $this->assertPasswordReplaced($user, self::LOGIN_PASSWORD, self::NEW_PASSWORD);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    /**
     * The reset write was event-sourced, not a direct read-model save: exactly one UserPasswordReset was
     * stored and it carries the NEW password's hash. Goes RED if the interactor writes users.password
     * directly — the behavioural tests cannot catch that (a direct write yields identical read-model state),
     * yet it would be silently reverted on a projection replay (amendment R).
     */
    protected function assertResetWasEventSourced(string $newPassword): void
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()->where('event_class', UserPasswordReset::class)->sole();
        $this->assertTrue(
            Hash::check($newPassword, $eloquentStoredEvent->event_properties['passwordHash']),
            'The stored UserPasswordReset must carry the new password hash (event-sourced write, not a direct save).',
        );
    }
}
