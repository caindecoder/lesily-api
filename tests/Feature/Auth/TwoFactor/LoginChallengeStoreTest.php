<?php

namespace Tests\Feature\Auth\TwoFactor;

use Illuminate\Support\Str;
use Tests\Feature\Auth\AuthTestCase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Auth\Totp\LoginChallengeStore;

/**
 * @testclass-carveout: infra-primitive — cache-seam TTL/attempt/payload-shape
 * mechanics of the 2FA challenge port, provable only at the store seam; no HTTP
 * walk can pin expiry/decrement timing or a half-shaped cache entry deterministically.
 */
class LoginChallengeStoreTest extends AuthTestCase
{
    // Sad
    #[Test]
    public function when_a_cached_challenge_payload_is_incomplete_then_it_does_not_resolve(): void
    {
        // Given a cache entry under a challenge key that carries only part of the payload
        $challengeId = (string) Str::uuid();
        Cache::put("2fa-challenge:{$challengeId}", ['userId' => (string) Str::uuid()]);

        // When the challenge is resolved
        $twoFactorChallenge = $this->store()->find($challengeId);

        // Then it does not resolve
        $this->assertNull($twoFactorChallenge, 'A half-shaped challenge payload must not resolve.');
    }

    #[Test]
    public function when_a_challenge_has_expired_then_it_no_longer_resolves(): void
    {
        // Given a challenge created now
        $challengeId = $this->store()->create((string) Str::uuid());

        // When its lifetime has elapsed
        $this->travel(LoginChallengeStore::TTL_MINUTES + 1)->minutes();

        // Then it no longer resolves
        $this->assertNull($this->store()->find($challengeId), 'An expired challenge must not resolve.');
    }

    #[Test]
    public function when_a_challenge_runs_out_of_attempts_then_it_is_deleted(): void
    {
        // Given a fresh challenge with the full attempt allowance
        $challengeId = $this->store()->create((string) Str::uuid());

        // When every attempt is spent
        for ($attempt = 0; $attempt < LoginChallengeStore::MAX_ATTEMPTS; $attempt++) {
            $this->store()->recordFailure($challengeId);
        }

        // Then the challenge is gone
        $this->assertNull($this->store()->find($challengeId), 'A challenge with no attempts left must be deleted.');
    }

    #[Test]
    public function when_a_challenge_is_failed_mid_window_then_it_still_expires_on_its_original_lifetime(): void
    {
        // Given a challenge created now
        $challengeId = $this->store()->create((string) Str::uuid());

        // When a failure is recorded partway through its lifetime, then the rest of it elapses
        $this->travel(LoginChallengeStore::TTL_MINUTES - 1)->minutes();
        $this->store()->recordFailure($challengeId);
        $this->travel(2)->minutes();

        // Then it has still expired — a failure must not slide the original window forward
        $this->assertNull($this->store()->find($challengeId), 'A failure must not extend the challenge lifetime.');
    }

    // Edge
    #[Test]
    public function when_a_failure_is_recorded_for_an_unknown_challenge_then_it_is_a_no_op(): void
    {
        // Given an id with no live challenge
        $unknownId = (string) Str::uuid();

        // When a failure is recorded against it
        $this->store()->recordFailure($unknownId);

        // Then nothing errors and nothing resolves
        $this->assertNull($this->store()->find($unknownId), 'Recording a failure on an unknown challenge must be a safe no-op.');
    }

    #[Test]
    public function when_a_single_attempt_remains_then_the_challenge_still_resolves(): void
    {
        // Given a challenge that has spent all but its last attempt
        $challengeId = $this->store()->create((string) Str::uuid());
        for ($attempt = 0; $attempt < LoginChallengeStore::MAX_ATTEMPTS - 1; $attempt++) {
            $this->store()->recordFailure($challengeId);
        }

        // When it is resolved, then it survives with exactly one attempt left (not deleted early)
        $this->assertSame(1, $this->store()->find($challengeId)?->attemptsRemaining);
    }

    #[Test]
    public function when_a_challenge_was_cached_without_a_pending_link_field_then_it_resolves_with_none(): void
    {
        // Given a challenge cached in the shape written before the pending link existed
        $challengeId = (string) Str::uuid();
        Cache::put("2fa-challenge:{$challengeId}", ['userId' => 'a-user', 'attemptsRemaining' => 5, 'expiresAt' => now()->addMinutes(5)->getTimestamp()]);

        // When the challenge is resolved
        $twoFactorChallenge = $this->store()->find($challengeId);

        // Then it resolves with no pending link
        $this->assertNotNull($twoFactorChallenge);
        $this->assertNull($twoFactorChallenge->pendingGoogleSubjectId);
    }

    #[Test]
    public function when_a_challenge_carries_a_pending_google_link_then_it_survives_a_failed_attempt(): void
    {
        // Given a challenge opened with a pending Google link, then failed once
        $challengeId = $this->store()->create((string) Str::uuid(), 'a-google-subject');
        $this->store()->recordFailure($challengeId);

        // When the challenge is resolved
        $twoFactorChallenge = $this->store()->find($challengeId);

        // Then it still carries the pending link, one attempt down
        $this->assertNotNull($twoFactorChallenge);
        $this->assertSame('a-google-subject', $twoFactorChallenge->pendingGoogleSubjectId);
        $this->assertSame(LoginChallengeStore::MAX_ATTEMPTS - 1, $twoFactorChallenge->attemptsRemaining);
    }

    // Happy
    #[Test]
    public function when_a_failure_is_recorded_then_the_remaining_attempts_decrement(): void
    {
        // Given a fresh challenge with the full attempt allowance
        $challengeId = $this->store()->create((string) Str::uuid());

        // When one verify attempt fails
        $this->store()->recordFailure($challengeId);

        // Then the challenge still resolves with one fewer attempt
        $this->assertSame(
            LoginChallengeStore::MAX_ATTEMPTS - 1,
            $this->store()->find($challengeId)?->attemptsRemaining,
            'A recorded failure must decrement the remaining attempts.',
        );
    }

    #[Test]
    public function when_a_challenge_is_created_then_it_resolves_to_its_user(): void
    {
        // Given a challenge opened for a user
        $userId = (string) Str::uuid();
        $challengeId = $this->store()->create($userId);

        // When the challenge is resolved
        $twoFactorChallenge = $this->store()->find($challengeId);

        // Then it resolves to that user with a full attempt allowance
        $this->assertNotNull($twoFactorChallenge, 'A created challenge must resolve.');
        $this->assertSame($userId, $twoFactorChallenge->userId);
        $this->assertSame(LoginChallengeStore::MAX_ATTEMPTS, $twoFactorChallenge->attemptsRemaining);
    }

    #[Test]
    public function when_a_challenge_is_forgotten_then_it_no_longer_resolves(): void
    {
        // Given a live challenge
        $challengeId = $this->store()->create((string) Str::uuid());

        // When it is forgotten
        $this->store()->forget($challengeId);

        // Then it no longer resolves
        $this->assertNull($this->store()->find($challengeId), 'A forgotten challenge must not resolve.');
    }

    protected function store(): LoginChallengeStore
    {
        return app(LoginChallengeStore::class);
    }
}
