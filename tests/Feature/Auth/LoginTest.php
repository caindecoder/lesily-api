<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Support\Arr;
use Illuminate\Support\Sleep;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Foundation\Billing\Enums\BillingPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Auth\Totp\LoginChallengeStore;

class LoginTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Frozen clock so the 90-day token expiry is assertable to the second.
        $this->travelTo('2026-06-21 00:00:00');
    }

    // Sad
    // The generic error gives no hint that the email exists.
    #[Test]
    public function when_the_password_is_wrong_then_login_is_rejected_with_a_generic_credentials_error(): void
    {
        // Given a registered user
        $this->aRegisteredUser();

        // When they submit the right email but the wrong password
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => 'not-the-password',
        ]);

        // Then the attempt is rejected with the generic credentials error, after the time box
        $this->assertCredentialsRejected($response);
        $this->assertWaitedOutTheTimeBox(1);
    }

    // Identical rejections never disclose whether an email is registered.
    #[Test]
    public function when_the_email_is_unknown_then_login_is_rejected_with_the_same_generic_error(): void
    {
        // Given a registered user, so a wrong-password rejection exists to compare against
        $this->aRegisteredUser();

        // When an unknown email and the known email with a wrong password are each tried
        $unknownEmailResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'ghost@contoso.lk',
            'password' => self::LOGIN_PASSWORD,
        ]);
        $wrongPasswordResponse = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => 'not-the-password',
        ]);

        // Then the unknown-email response is rejected identically to the wrong-password one, each after the time box
        $this->assertCredentialsRejected($unknownEmailResponse);
        $this->assertWaitedOutTheTimeBox(2);
        $this->assertSameRejection($unknownEmailResponse, $wrongPasswordResponse);
    }

    // Shape checks only: no password policy runs here, so a too-short password is a 401, not a 422.
    #[Test]
    #[DataProvider('invalidCredentialPayloadProvider')]
    public function when_a_required_credential_field_is_missing_or_malformed_then_the_request_is_rejected_as_invalid(array $override, string $invalidField, string $expectedMessage): void
    {
        // Given an otherwise-valid login with one missing or malformed field
        $payload = [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
            ...$override,
        ];

        // When the guest submits it
        $response = $this->postJson('/api/v1/auth/login', $payload);

        // Then login is rejected by validation and the offending field is reported
        $this->assertValidationRejected($response, $invalidField, $expectedMessage);
    }

    // The per-IP limit throttles credential stuffing against one address.
    #[Test]
    public function when_login_attempts_from_one_ip_exceed_the_limit_then_further_attempts_are_throttled(): void
    {
        // Given the per-IP auth quota for the minute is exhausted
        $this->exhaustAuthLimit(10, '/api/v1/auth/login');

        // When another login is attempted
        $response = $this->postJson('/api/v1/auth/login', []);

        // Then it is throttled with retry guidance
        $this->assertThrottled($response);
    }

    // The device cap is enforced before the session is minted.
    #[Test]
    #[DataProvider('provideDeviceCappedPlans')]
    public function when_a_capped_account_at_the_limit_logs_in_then_it_is_rejected(BillingPlan $billingPlan): void
    {
        // Given a user on a device-capped plan already holding three active sessions
        $user = $this->aRegisteredUser();
        $this->memberOfCompanyOnPlan($user, $billingPlan);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in from a fourth device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then it is rejected, no fourth session is minted, and "last seen" is not bumped
        $this->assertDeviceLimitRejected($response, $user, 3);
        $this->assertNull($user->refresh()->last_logged_at, 'A capped login must not stamp last_logged_at.');
    }

    // A company on its trial acts as the top plan, so its members meet the device cap.
    #[Test]
    public function when_a_trial_company_member_at_the_limit_logs_in_then_it_is_rejected(): void
    {
        // Given a member of a company on its trial, holding three active sessions
        $user = $this->aRegisteredUser();
        $this->memberOfTrialCompany($user);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in from a fourth device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then it is rejected, no fourth session is minted, and "last seen" is not bumped
        $this->assertDeviceLimitRejected($response, $user, 3);
        $this->assertNull($user->refresh()->last_logged_at, 'A capped login must not stamp last_logged_at.');
    }

    #[Test]
    public function when_a_member_of_a_capped_and_an_uncapped_company_is_at_the_limit_then_login_is_rejected(): void
    {
        // Given a user on three active devices, a member of a Free company AND a Pro company
        $user = $this->aRegisteredUser();
        $this->memberOfCompanyOnPlan($user, BillingPlan::Free);
        $this->memberOfCompanyOnPlan($user, BillingPlan::Pro);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in from a fourth device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then the Pro membership caps them — one capped membership is sufficient
        $this->assertDeviceLimitRejected($response, $user, 3);
    }

    // Edge
    #[Test]
    public function when_the_time_box_is_set_longer_then_a_failed_login_waits_that_long(): void
    {
        // Given a registered user, and a time box of 60 seconds
        $this->aRegisteredUser();
        Config::set('auth.timebox_duration', 60_000_000);

        // When they submit the right email but the wrong password
        $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => 'not-the-password',
        ]);

        // Then the refusal waited out close to the whole 60 seconds
        Sleep::assertSlept(
            fn (CarbonInterval $carbonInterval): bool => $carbonInterval->totalMicroseconds > 59_000_000
                && $carbonInterval->totalMicroseconds <= 60_000_000,
        );
    }

    #[Test]
    public function when_a_token_is_issued_then_it_carries_the_ninety_day_expiry(): void
    {
        // Given a registered user (the clock is frozen in setUp)
        $this->aRegisteredUser();

        // When they log in
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then the returned expiry is exactly 90 days out
        $expiresAt = $response->json('data.expiresAt');
        $this->assertNotNull($expiresAt);
        $this->assertSame(
            now()->addDays(90)->toDateTimeString(),
            Carbon::parse($expiresAt)->toDateTimeString(),
        );
    }

    // The device name lets the Active Sessions list identify each token.
    #[Test]
    #[DataProvider('deviceNameResolutionProvider')]
    public function when_login_issues_a_token_then_it_is_named_by_the_device_resolution_rules(?string $suppliedDeviceName, string $userAgent, string $expectedTokenName): void
    {
        // Given a registered user
        $user = $this->aRegisteredUser();
        $payload = ['email' => self::LOGIN_EMAIL, 'password' => self::LOGIN_PASSWORD];
        if ($suppliedDeviceName !== null) {
            $payload['deviceName'] = $suppliedDeviceName;
        }

        // When they log in from a device — supplying a name, or relying on the User-Agent
        $this->withHeader('User-Agent', $userAgent)
            ->postJson('/api/v1/auth/login', $payload)
            ->assertOk();

        // Then the issued token carries the resolved device name
        $this->assertTokenNamed($user, $expectedTokenName);
    }

    // The device-name resolver runs before validation, so a non-string must not reach the typed sink.
    #[Test]
    public function when_the_supplied_device_name_is_not_a_string_then_it_is_ignored_in_favour_of_the_user_agent(): void
    {
        // Given a registered user
        $user = $this->aRegisteredUser();

        // When they log in with a non-string deviceName (an array) from a known device
        $this->withHeader('User-Agent', 'Mozilla/5.0 (TestAgent)')
            ->postJson('/api/v1/auth/login', [
                'email' => self::LOGIN_EMAIL,
                'password' => self::LOGIN_PASSWORD,
                'deviceName' => ['not', 'a', 'string'],
            ])->assertOk();

        // Then the malformed name is ignored and the token is named for the User-Agent
        $this->assertTokenNamed($user, 'Mozilla/5.0 (TestAgent)');
    }

    // A soft-deleted membership pivot must not count toward the device limit.
    #[Test]
    public function when_a_capped_membership_is_removed_then_the_account_is_no_longer_device_limited(): void
    {
        // Given a user removed from their only Pro company but still holding three sessions
        $user = $this->aRegisteredUser();
        $this->memberOfCompanyOnPlan($user, BillingPlan::Pro);
        CompanyUser::query()->where('user_id', $user->getKey())->update(['deleted_at' => now()]);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in from a fourth device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then the removed membership no longer caps them — the login succeeds
        $response->assertOk();
    }

    // Only Pro and higher plans carry the device cap.
    #[Test]
    #[DataProvider('provideUncappedPlans')]
    public function when_an_uncapped_plan_exceeds_three_devices_then_login_is_allowed(BillingPlan $billingPlan): void
    {
        // Given a user on an uncapped plan already holding three active sessions
        $user = $this->aRegisteredUser();
        $this->memberOfCompanyOnPlan($user, $billingPlan);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in from a fourth device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then login still succeeds and the fourth session is issued (uncapped)
        $this->assertSessionIssued($response, $user, 4);
    }

    #[Test]
    public function when_an_expired_token_does_not_count_toward_the_limit(): void
    {
        // Given a Pro member with two active sessions and one expired (unpruned) row
        $user = $this->aRegisteredUser();
        $this->memberOfCompanyOnPlan($user, BillingPlan::Pro);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->anExpiredSessionFor($user, 'old-laptop');

        // When they log in from a third active device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then login succeeds — the expired row was not counted (else they'd be at the cap)
        $this->assertSessionIssued($response, $user, 4);
    }

    #[Test]
    public function when_an_expired_trial_company_member_exceeds_three_devices_then_login_is_allowed(): void
    {
        // Given a member of a company whose trial ended without a plan, holding three active sessions
        $user = $this->aRegisteredUser();
        $this->memberOfExpiredTrialCompany($user);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in from a fourth device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then login still succeeds — no plan and no trial carries no device cap
        $this->assertSessionIssued($response, $user, 4);
    }

    // The device-cap guard sits after the 2FA gate, which mints no token.
    #[Test]
    public function when_a_capped_two_factor_user_logs_in_then_the_challenge_is_issued_not_the_cap_error(): void
    {
        // Given a 2FA-enrolled Pro member already at three active devices
        $user = $this->aTwoFactorUser();
        $this->memberOfCompanyOnPlan($user, BillingPlan::Pro);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');
        $this->aSessionFor($user, 'tablet');

        // When they log in with valid credentials
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then a 2FA challenge is issued (202), not the cap error — the cap is enforced at verify
        $response->assertAccepted();
        $this->assertNotEmpty($response->json('data.challenge_id'), 'A 2FA login must return a challenge, not the device-cap error.');
        $this->assertSame(3, $user->tokens()->count(), 'No token is minted at the challenge step.');
    }

    // The challenge advertises its real expiry; the clock is frozen in setUp.
    #[Test]
    public function when_a_two_factor_user_submits_valid_credentials_then_a_challenge_is_issued_without_a_token(): void
    {
        // Given a registered user with 2FA enabled
        $user = $this->aTwoFactorUser();

        // When they submit valid credentials
        $response = $this->login();

        // Then a 2FA challenge is issued instead of a token, it resolves to that user, and nothing waited out the time box
        $this->assertChallengeIssued($response, $user);
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function when_an_unverified_user_submits_valid_credentials_then_login_still_succeeds(): void
    {
        // Given a registered but unverified user
        $user = User::factory()
            ->withEmail(self::LOGIN_EMAIL)
            ->withPassword(self::LOGIN_PASSWORD)
            ->unverified()
            ->create();

        // When they submit valid credentials
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then login still succeeds (no email-verification gate)
        $this->assertLoginSucceeded($response, $user);
    }

    // Happy
    #[Test]
    public function when_a_valid_login_succeeds_then_the_issued_token_authenticates_a_protected_route(): void
    {
        // Given a registered user who logs in and receives a token
        $user = $this->aRegisteredUser();
        $token = $this->issuedTokenFrom($this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]));

        // When the token is presented to a Sanctum-guarded route
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/_test/authenticated-probe');

        // Then it authenticates as that user
        $response->assertOk();
        $response->assertJsonPath('user_id', $user->getKey());
    }

    // The stamp lives in the login interactor, not in the token mint service.
    #[Test]
    public function when_a_non_two_factor_login_succeeds_then_last_logged_at_is_stamped(): void
    {
        // Given a registered user who has never logged in (the clock is frozen in setUp)
        $user = $this->aRegisteredUser();

        // When they log in
        $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ])->assertOk();

        // Then their last_logged_at is stamped to now
        $this->assertLastLoggedAtStamped($user);
    }

    #[Test]
    public function when_valid_credentials_are_submitted_then_the_token_and_user_are_returned(): void
    {
        // Given a registered user
        $user = $this->aRegisteredUser();

        // When they submit valid credentials
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then a token and their user record are returned, without waiting out the time box
        $this->assertLoginSucceeded($response, $user);
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function when_a_pro_member_below_the_device_limit_logs_in_then_a_session_is_issued(): void
    {
        // Given a Pro member with two active sessions (under the cap)
        $user = $this->aRegisteredUser();
        $this->memberOfCompanyOnPlan($user, BillingPlan::Pro);
        $this->aSessionFor($user, 'web');
        $this->aSessionFor($user, 'mobile');

        // When they log in from a third device
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);

        // Then the cap allows it and the third session is issued
        $this->assertSessionIssued($response, $user, 3);
    }

    protected function assertCredentialsRejected(TestResponse $response): void
    {
        $response->assertUnauthorized();
        $response->assertJsonPath('error_code', 'UNAUTHENTICATED');
        $response->assertJsonPath('message', 'Invalid credentials.');
    }

    protected function assertWaitedOutTheTimeBox(int $refusals): void
    {
        Sleep::assertSleptTimes($refusals);
        Sleep::assertSlept(
            fn (CarbonInterval $carbonInterval): bool => $carbonInterval->totalMicroseconds > 0
                && $carbonInterval->totalMicroseconds <= Config::integer('auth.timebox_duration'),
            $refusals,
        );
    }

    protected function assertSameRejection(TestResponse $unknownEmailResponse, TestResponse $wrongPasswordResponse): void
    {
        // The per-request correlation_id legitimately differs and reveals nothing;
        // every other field must match so the two failures are indistinguishable.
        $this->assertSame($unknownEmailResponse->status(), $wrongPasswordResponse->status());
        $unknownEmailBody = $unknownEmailResponse->json();
        $this->assertIsArray($unknownEmailBody);
        $this->assertSame(
            Arr::except($unknownEmailBody, 'correlation_id'),
            Arr::except($wrongPasswordResponse->json(), 'correlation_id'),
        );
    }

    /**
     * Each row blanks or corrupts one field of an otherwise-valid login and pins the
     * rule's verbatim message.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidCredentialPayloadProvider(): array
    {
        return [
            'blank email' => [['email' => ''], 'email', 'The email field is required.'],
            'blank password' => [['password' => ''], 'password', 'The password field is required.'],
            'malformed email' => [['email' => 'not-an-email'], 'email', 'The email field must be a valid email address.'],
        ];
    }

    /**
     * The two device-capped tiers — Pro and Enterprise both enforce the 3-device
     * concurrent limit (S14); Free and Starter are uncapped.
     *
     * @return array<string, array{BillingPlan}>
     */
    public static function provideDeviceCappedPlans(): array
    {
        return [
            'pro' => [BillingPlan::Pro],
            'enterprise' => [BillingPlan::Enterprise],
        ];
    }

    /**
     * The device-name resolution rules: an explicit `deviceName` wins; absent it, the
     * parsed User-Agent names the token; a blank User-Agent falls back to "Unknown device"
     * (the degenerate floor — a token must always carry a meaningful name).
     *
     * @return array<string, array{0: ?string, 1: string, 2: string}>
     */
    public static function deviceNameResolutionProvider(): array
    {
        return [
            'blank user agent falls back to unknown device' => [null, '', 'Unknown device'],
            'user agent names the device when none supplied' => [null, 'Mozilla/5.0 (TestAgent)', 'Mozilla/5.0 (TestAgent)'],
            'explicit device name wins' => ['Alice iPhone', 'Mozilla/5.0 (TestAgent)', 'Alice iPhone'],
        ];
    }

    /**
     * The uncapped tiers — Free and Starter carry no concurrent-device limit (S14).
     *
     * @return array<string, array{BillingPlan}>
     */
    public static function provideUncappedPlans(): array
    {
        return [
            'free' => [BillingPlan::Free],
            'starter' => [BillingPlan::Starter],
        ];
    }

    protected function assertSessionIssued(TestResponse $response, User $user, int $expectedTokens): void
    {
        $response->assertOk();
        $this->assertNotEmpty($response->json('data.token'), 'A session token must be issued.');
        $this->assertSame($expectedTokens, $user->tokens()->count(), 'The new session must be minted.');
    }

    protected function login(): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => self::LOGIN_EMAIL,
            'password' => self::LOGIN_PASSWORD,
        ]);
    }

    protected function assertChallengeIssued(TestResponse $response, User $user): void
    {
        $response->assertAccepted();
        $response->assertJsonMissingPath('data.token');
        $this->assertSame(0, $user->tokens()->count(), 'No Sanctum token may be minted until 2FA verification.');
        $challengeId = $response->json('data.challenge_id');
        $this->assertIsString($challengeId);
        $this->assertTrue(
            now()->addMinutes(LoginChallengeStore::TTL_MINUTES)->equalTo($response->json('data.expires_at')),
            'The challenge must advertise its real 5-minute expiry.',
        );
        $this->assertSame($user->getKey(), app(LoginChallengeStore::class)->find($challengeId)?->userId);
    }

    protected function assertLoginSucceeded(TestResponse $response, User $user): void
    {
        $response->assertOk();
        $response->assertJsonStructure(['data' => ['token', 'expiresAt', 'user' => ['id', 'name', 'email']]]);
        $response->assertJsonPath('data.user.email', $user->email);
        // The user block whitelists {id,name,email}; pin that the hash never leaks.
        $response->assertJsonMissingPath('data.user.password');
    }
}
