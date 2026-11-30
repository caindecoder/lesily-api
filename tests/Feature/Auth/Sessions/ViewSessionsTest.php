<?php

namespace Tests\Feature\Auth\Sessions;

use App\Models\User;
use Laravel\Sanctum\NewAccessToken;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;

class ViewSessionsTest extends AuthTestCase
{
    // Sad
    #[Test]
    public function when_no_token_is_presented_then_the_session_list_is_rejected(): void
    {
        // Given no authenticated token

        // When the active sessions are requested
        $response = $this->getJson('/api/v1/me/sessions');

        // Then the Sanctum guard rejects it
        $this->assertUnauthenticated($response);
    }

    // Edge
    // The other user's session has a future expiry, so a broken OR-grouping in the query would leak it
    #[Test]
    public function when_listing_sessions_then_only_the_users_own_sessions_are_returned(): void
    {
        // Given two users, each holding an active session
        $viewer = $this->aRegisteredUser();
        $otherUser = $this->aRegisteredUser('bob@contoso.lk');
        $viewerToken = $this->aSessionFor($viewer)->plainTextToken;
        $foreignTokenId = $this->aSessionFor($otherUser, 'mobile')->accessToken->getKey();

        // When the viewer lists their active sessions
        $response = $this->listSessions($viewerToken);

        // Then they see only their own — the other user's session is absent
        $this->assertOnlyOwnSessions($response, $viewer, $foreignTokenId);
    }

    // An expired session's row lingers until pruned, so the list itself must leave it out
    #[Test]
    public function when_a_session_has_expired_then_it_is_excluded_from_the_list(): void
    {
        // Given a user with one active session and one expired session
        $user = $this->aRegisteredUser();
        $activeToken = $this->aSessionFor($user)->plainTextToken;
        $expiredTokenId = $this->anExpiredSessionFor($user, 'old-laptop')->accessToken->getKey();

        // When they list their active sessions
        $response = $this->listSessions($activeToken);

        // Then only the active session remains — the expired one is excluded
        $this->assertSessionExcluded($response, $expiredTokenId);
    }

    // Sanctum rejects a token older than the expiration window, so the list must not show it
    #[Test]
    public function when_a_session_predates_the_global_expiry_window_then_it_is_excluded(): void
    {
        // Given a user with one fresh active session and one whose created_at predates
        // the global expiry window (a null-expiry token old enough that Sanctum rejects it)
        $user = $this->aRegisteredUser();
        $freshToken = $this->aSessionFor($user)->plainTextToken;
        $staleTokenId = $this->aSessionPredatingTheWindow($user, 'ancient')->accessToken->getKey();

        // When they list their active sessions
        $response = $this->listSessions($freshToken);

        // Then the stale session is excluded — only the fresh one remains
        $this->assertSessionExcluded($response, $staleTokenId);
    }

    // The UI marks the current session as this device and guards it from self-revoke
    #[Test]
    public function when_listing_sessions_then_the_requesting_token_is_flagged_as_current(): void
    {
        // Given a user holding two active sessions
        $user = $this->aRegisteredUser();
        $currentNewAccessToken = $this->aSessionFor($user);
        $this->aSessionFor($user, 'mobile');

        // When they list their sessions using one of those tokens
        $response = $this->listSessions($currentNewAccessToken->plainTextToken);

        // Then only the requesting token is flagged as the current session
        $this->assertExactlyCurrentSession($response, $currentNewAccessToken->accessToken->getKey());
    }

    // Happy
    // The row shape is exactly what the Active Sessions screen renders per device
    #[Test]
    public function when_a_user_has_active_sessions_then_each_is_listed_with_its_device_and_last_active_time(): void
    {
        // Given a user with one active session minted for a named device. Freeze on a
        // whole-second boundary: last_used_at is a second-precision column, so a frozen
        // sub-second now() would not round-trip through the database.
        $this->travelTo(now()->startOfSecond());
        $user = $this->aRegisteredUser();
        $deviceName = 'Chrome on Windows';
        $newAccessToken = $this->aSessionFor($user, $deviceName);

        // When they list their active sessions — minted earlier, listed now, so
        // last_used_at (stamped at list time) is provably distinct from created_at.
        $this->travel(5)->minutes();
        $response = $this->listSessions($newAccessToken->plainTextToken);

        // Then the row carries its id, device, last-active time, and current flag
        $this->assertSessionListed($response, $newAccessToken->accessToken->getKey(), $deviceName);
    }

    protected function listSessions(string $token): TestResponse
    {
        return $this->withToken($token)->getJson('/api/v1/me/sessions');
    }

    /**
     * The list contains exactly the viewer's own tokens and never the foreign one.
     */
    protected function assertOnlyOwnSessions(TestResponse $response, User $viewer, int $foreignTokenId): void
    {
        $response->assertOk();
        $tokenIds = $response->collect('data')->pluck('token_id')->all();
        $this->assertNotEmpty($tokenIds);
        $this->assertEqualsCanonicalizing($viewer->tokens()->pluck('id')->all(), $tokenIds);
        $this->assertNotContains($foreignTokenId, $tokenIds);
    }

    /**
     * The excluded token is absent and only the single active session remains.
     */
    protected function assertSessionExcluded(TestResponse $response, int $excludedTokenId): void
    {
        $response->assertOk();
        $tokenIds = $response->collect('data')->pluck('token_id')->all();
        $this->assertNotEmpty($tokenIds);
        $this->assertNotContains($excludedTokenId, $tokenIds);
        $this->assertCount(1, $tokenIds);
    }

    /**
     * Mint a null-expiry token whose created_at predates the global expiration window —
     * Sanctum would refuse to authenticate it, so the active-session list must exclude it.
     */
    protected function aSessionPredatingTheWindow(User $user, string $name): NewAccessToken
    {
        $newAccessToken = $user->createToken($name); // null expires_at — relies on the global window
        $window = Config::integer('sanctum.expiration');
        $newAccessToken->accessToken->forceFill(['created_at' => now()->subMinutes($window + 1)])->save();

        return $newAccessToken;
    }

    /**
     * Exactly one session is flagged current, and it is the requesting token.
     */
    protected function assertExactlyCurrentSession(TestResponse $response, int $currentTokenId): void
    {
        $response->assertOk();
        $currentTokenIds = $response->collect('data')->where('current_session', true)->pluck('token_id')->all();
        $this->assertNotEmpty($currentTokenIds);
        $this->assertSame([$currentTokenId], $currentTokenIds);
    }

    /**
     * The single listed session carries its id, device name, last-active time, and
     * current-session flag — the full shape one session row renders.
     */
    protected function assertSessionListed(TestResponse $response, int $tokenId, string $deviceName): void
    {
        $response->assertOk()
            ->assertJsonPath('data.0.token_id', $tokenId)
            ->assertJsonPath('data.0.device_name', $deviceName)
            ->assertJsonPath('data.0.last_used_at', now()->toJSON())
            ->assertJsonPath('data.0.current_session', true);
    }
}
