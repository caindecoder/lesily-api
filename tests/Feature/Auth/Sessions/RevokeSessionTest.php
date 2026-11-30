<?php

namespace Tests\Feature\Auth\Sessions;

use Illuminate\Http\Response;
use Laravel\Sanctum\NewAccessToken;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Http\Responses\ApiErrorCode;

class RevokeSessionTest extends AuthTestCase
{
    // Sad
    #[Test]
    public function when_no_token_is_provided_then_the_request_is_rejected_as_unauthenticated(): void
    {
        // Given no authenticated token

        // When a session revocation is attempted
        $response = $this->deleteJson('/api/v1/me/sessions/1');

        // Then the Sanctum guard rejects it
        $this->assertUnauthenticated($response);
    }

    // The owner-scoped lookup never reveals whether an id exists outside the caller's sessions.
    #[Test]
    public function when_revoking_an_unknown_session_then_it_is_not_found(): void
    {
        // Given a user holding one active session
        $user = $this->aRegisteredUser();
        $newAccessToken = $this->aSessionFor($user);

        // When they revoke an id that does not exist (their own id, shifted past the last row)
        $response = $this->revokeSession($newAccessToken->plainTextToken, $newAccessToken->accessToken->getKey() + 1);

        // Then it is not found
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
    }

    // Account tokens carry no company scope, so the owner-only lookup is the whole isolation guarantee.
    #[Test]
    public function when_revoking_a_session_owned_by_another_user_then_it_is_not_found_and_that_session_survives(): void
    {
        // Given two users, each holding an active session
        $user = $this->aRegisteredUser();
        $otherUser = $this->aRegisteredUser('bob@contoso.lk');
        $callerToken = $this->aSessionFor($user)->plainTextToken;
        $foreignNewAccessToken = $this->aSessionFor($otherUser, 'mobile');

        // When the caller tries to revoke the other user's session
        $response = $this->revokeSession($callerToken, $foreignNewAccessToken->accessToken->getKey());

        // Then it is not found and the other user's session is untouched
        $this->assertSessionRefusedAndIntact($response, $foreignNewAccessToken);
    }

    // The numeric route constraint stops MySQL coercing '{n}abc' onto the caller's real token {n}.
    #[Test]
    public function when_revoking_a_malformed_token_id_then_it_is_not_found_and_no_session_is_deleted(): void
    {
        // Given a user holding one active session
        $user = $this->aRegisteredUser();
        $newAccessToken = $this->aSessionFor($user);

        // When they revoke a malformed id whose numeric prefix matches their own token id
        $response = $this->revokeSession($newAccessToken->plainTextToken, $newAccessToken->accessToken->getKey().'abc');

        // Then it is refused as not-found and their real session is untouched
        $this->assertSessionRefusedAndIntact($response, $newAccessToken);
    }

    // Edge
    // Revoke deletes the caller's row with no expiry filter, unlike the session list, which hides expired ones.
    #[Test]
    public function when_revoking_an_expired_session_then_it_is_removed(): void
    {
        // Given a user with an active session (to authenticate) and an expired, unpruned one
        $user = $this->aRegisteredUser();
        $activeNewAccessToken = $this->aSessionFor($user);
        $expiredNewAccessToken = $this->anExpiredSessionFor($user, 'old-laptop');

        // When they revoke the expired session by id
        $response = $this->revokeSession($activeNewAccessToken->plainTextToken, $expiredNewAccessToken->accessToken->getKey());

        // Then it is removed despite being expired — revoke ignores the expiry the list filters on
        $this->assertSessionRevoked($response, $expiredNewAccessToken);
    }

    // Revoking the current session doubles as logging out this device.
    #[Test]
    public function when_revoking_the_users_current_session_then_it_is_removed_and_that_session_stops_authenticating(): void
    {
        // Given a user holding a single active session
        $user = $this->aRegisteredUser();
        $newAccessToken = $this->aSessionFor($user);

        // When they revoke that same (current) session
        $response = $this->revokeSession($newAccessToken->plainTextToken, $newAccessToken->accessToken->getKey());

        // Then it is gone and no longer authenticates
        $this->assertSessionRevoked($response, $newAccessToken);
    }

    // Happy
    #[Test]
    public function when_revoking_one_of_the_users_own_sessions_then_it_is_removed_and_the_others_remain_active(): void
    {
        // Given a user with two active sessions: the current one and another device
        $user = $this->aRegisteredUser();
        $currentNewAccessToken = $this->aSessionFor($user, 'web');
        $otherNewAccessToken = $this->aSessionFor($user, 'mobile');

        // When they revoke the other device from their current session
        $response = $this->revokeSession($currentNewAccessToken->plainTextToken, $otherNewAccessToken->accessToken->getKey());

        // Then only that session is gone — the current session still authenticates
        $this->assertOnlyTargetSessionRevoked($response, $otherNewAccessToken, $currentNewAccessToken->plainTextToken);
    }

    protected function revokeSession(string $token, int|string $tokenId): TestResponse
    {
        return $this->withToken($token)->deleteJson("/api/v1/me/sessions/{$tokenId}");
    }

    /**
     * The session is refused as not-found, its row remains, and it still authenticates —
     * proving the revoke never reached it. Used for both another user's token and a malformed
     * id that must not coerce onto one of the caller's own sessions.
     */
    protected function assertSessionRefusedAndIntact(TestResponse $response, NewAccessToken $newAccessToken): void
    {
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $newAccessToken->accessToken->getKey()]);
        $this->probeWith($newAccessToken->plainTextToken)->assertOk();
    }

    /**
     * The revoked session succeeds with no content, its row is gone, and the token no longer
     * authenticates (forgetGuards forces a fresh DB re-check).
     */
    protected function assertSessionRevoked(TestResponse $response, NewAccessToken $newAccessToken): void
    {
        $response->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $newAccessToken->accessToken->getKey()]);
        $this->assertUnauthenticated($this->probeWith($newAccessToken->plainTextToken));
    }

    /**
     * Only the targeted session is revoked: it succeeds and is dead, while the survivor token
     * still authenticates.
     */
    protected function assertOnlyTargetSessionRevoked(TestResponse $response, NewAccessToken $targetNewAccessToken, string $survivorToken): void
    {
        $this->assertSessionRevoked($response, $targetNewAccessToken);
        $this->probeWith($survivorToken)->assertOk();
    }
}
