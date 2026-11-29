<?php

namespace Tests\Feature\Auth\TwoFactor;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Foundation\Auth\Events\User2FAEnabled;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\Auth\Aggregates\User as UserAggregate;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class EnableTwoFactorTest extends AuthTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    #[Test]
    public function when_enrollment_is_confirmed_without_a_code_then_the_request_is_rejected_as_invalid(): void
    {
        // Given (a Pro member mid-enrollment)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $this->enable($this->member, $this->company);

        // When they confirm with no code at all
        $response = $this->confirmWith($this->member, $this->company, []);

        // Then the request is rejected as a validation error naming the code
        $this->assertValidationRejected($response, 'code', 'The code field is required.');
    }

    #[Test]
    #[DataProvider('provideSubProPlans')]
    public function when_a_sub_pro_user_starts_enrollment_then_two_factor_is_unavailable(BillingPlan $billingPlan): void
    {
        // Given (a member of a company whose plan does not grant 2FA)
        $this->putOnPlan($this->company, $billingPlan);

        // When the member starts 2FA enrollment
        $response = $this->enable($this->member, $this->company);

        // Then enrollment is refused and no secret is staged
        $this->assertFeatureUnavailable($response, $this->member);
    }

    #[Test]
    public function when_enrollment_is_confirmed_without_being_started_then_it_is_rejected(): void
    {
        // Given (a Pro member who never started enrollment — no staged secret)
        $this->putOnPlan($this->company, BillingPlan::Pro);

        // When they submit a confirmation code
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then it is rejected and nothing is enabled
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'TWO_FACTOR_SETUP_NOT_STARTED');
        $this->assertNoTwoFactorPersisted($this->member);
    }

    #[Test]
    public function when_the_staged_secret_is_confirmed_just_outside_the_ten_minute_window_then_it_is_rejected(): void
    {
        // Given (a Pro member who started enrollment and let the staged secret age past its window)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $this->enable($this->member, $this->company);
        $this->travel(10 * 60 + 30)->seconds();

        // When they confirm with a valid code
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then the setup has expired and nothing is enabled
        $this->assertSetupExpired($response, $this->member);
    }

    #[Test]
    public function when_enrollment_is_confirmed_with_an_invalid_code_then_nothing_is_persisted(): void
    {
        // Given (a Pro member mid-enrollment whose authenticator code will not verify)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: false);
        $this->enable($this->member, $this->company);

        // When they submit a code the authenticator does not accept
        $response = $this->confirm($this->member, $this->company, '000000');

        // Then it is rejected, 2FA stays disabled and nothing is audited beyond the ready-made company's rows
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'INVALID_TWO_FACTOR_CODE');
        $this->assertNoTwoFactorPersisted($this->member);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_two_factor_stays_off(): void
    {
        // Given a Pro member mid-enrollment, and an audit trail that refuses the next row
        config(['app.debug' => false]);
        $user = User::factory()->create();
        $this->inTwoCompanies($user);
        $this->fakeTotpVerifier(verifies: true);
        $this->enable($user, $this->ownedCompany);
        $this->failTheAuditTrail();

        // When they confirm with a valid code
        $response = $this->confirm($user, $this->ownedCompany, '123456');

        // Then the enrollment fails whole: 2FA stays off, nothing recorded, the staged secret kept for a retry
        $this->assertEnrollmentRolledBack($response, $user);
    }

    #[Test]
    public function when_an_enrolled_user_starts_enrollment_again_then_it_is_rejected(): void
    {
        // Given (a Pro member who already has 2FA enabled)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $user = User::factory()->withTwoFactor()->create();
        $this->attachMember($this->company, $user, Role::factory()->create());

        // When they start enrollment a second time
        $response = $this->enable($user, $this->company);

        // Then it is refused as a conflict and no new secret is staged
        $response->assertConflict();
        $response->assertJsonPath('error_code', 'TWO_FACTOR_ALREADY_ENABLED');
        $this->assertNull(Cache::get("2fa-setup:{$user->getKey()}"), 'A rejected re-enrollment must stage no pending secret.');
    }

    // Sad — 2FA confirm is idempotent on the aggregate: re-confirming records no second marker.
    #[Test]
    public function when_two_factor_is_already_confirmed_then_re_confirming_records_no_further_change(): void
    {
        // Given a user who has already confirmed 2FA
        $userId = (string) Str::uuid();
        UserAggregate::retrieve($userId)->confirmTwoFactor()->persist();

        // When 2FA is confirmed again
        UserAggregate::retrieve($userId)->confirmTwoFactor()->persist();

        // Then only one enable marker was ever recorded
        $this->assertSame(1, LesilyStoredEvent::query()->where('event_class', User2FAEnabled::class)->count());
    }

    #[Test]
    public function when_confirmation_attempts_exceed_the_limit_then_they_are_throttled(): void
    {
        // Given (an authenticated Pro member)
        $this->putOnPlan($this->company, BillingPlan::Pro);

        // When confirm is called past the per-IP auth-tier allowance (the TOTP brute-force surface)
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->confirm($this->member, $this->company, '123456');
        }
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then the over-limit attempt is throttled
        $this->assertThrottled($response);
    }

    #[Test]
    public function when_the_staged_secret_is_confirmed_just_inside_the_ten_minute_window_then_it_is_accepted(): void
    {
        // Given (a Pro member who started enrollment and returns just inside the window)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $stagedSecret = $this->enable($this->member, $this->company)->json('data.secret');
        $this->travel(9 * 60 + 30)->seconds();

        // When they confirm with a valid code
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then 2FA is enabled from the still-staged secret
        $this->assertIsString($stagedSecret);
        $this->assertTwoFactorEnabled($response, $this->member, $stagedSecret);
    }

    #[Test]
    public function when_a_recovery_code_draw_repeats_then_the_repeat_is_replaced(): void
    {
        // Given (a Pro member completing enrollment, whose second recovery-code draw repeats the first)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $this->enable($this->member, $this->company);
        $expectedCodes = $this->recoveryCodeDrawsRepeatingTheFirst();

        // When they confirm with a valid code
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then the repeat is replaced by the next draw and ten distinct codes come back, in the order drawn
        $codes = $response->json('data.recovery_codes');
        $this->assertIsArray($codes);
        $this->assertSame($expectedCodes, $codes);
    }

    #[Test]
    public function when_enrollment_starts_then_a_provisioning_uri_and_secret_are_returned_without_persisting(): void
    {
        // Given (a Pro member who has not yet enabled 2FA)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier();

        // When they start enrollment
        $response = $this->enable($this->member, $this->company);

        // Then a TOTP secret + provisioning URI are returned, but nothing is persisted yet
        $this->assertProvisioningReturnedWithoutPersisting($response, $this->member);
    }

    #[Test]
    public function when_enrollment_is_confirmed_then_ten_unique_recovery_codes_are_returned_hashed(): void
    {
        // Given (a Pro member completing enrollment)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $this->enable($this->member, $this->company);

        // When they confirm with a valid code
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then exactly 10 distinct codes are returned, stored hashed (never plaintext)
        $codes = $response->json('data.recovery_codes');
        $this->assertIsList($codes);
        $this->assertRecoveryCodesHashed($this->member, $codes);
    }

    #[Test]
    public function when_enrollment_is_confirmed_then_the_recorded_event_carries_no_secret(): void
    {
        // Given (a Pro member completing enrollment)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $stagedSecret = $this->enable($this->member, $this->company)->json('data.secret');

        // When they confirm
        $this->confirm($this->member, $this->company, '123456');

        // Then the recorded User2FAEnabled marker holds only non-secret metadata (Design-Y)
        $this->assertIsString($stagedSecret);
        $this->assertEnableMarkerCarriesNoSecret($stagedSecret);
    }

    #[Test]
    public function when_a_pro_user_completes_enrollment_then_two_factor_is_enabled(): void
    {
        // Given (a Pro member mid-enrollment whose authenticator code verifies)
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->fakeTotpVerifier(verifies: true);
        $stagedSecret = $this->enable($this->member, $this->company)->json('data.secret');

        // When they confirm with a valid code
        $response = $this->confirm($this->member, $this->company, '123456');

        // Then 2FA is enabled and the secret is stored encrypted
        $this->assertIsString($stagedSecret);
        $this->assertTwoFactorEnabled($response, $this->member, $stagedSecret);
    }

    #[Test]
    public function when_a_pro_user_completes_enrollment_then_each_company_of_the_user_records_it(): void
    {
        // Given a user who owns a Pro company and works for another, enrolling from a known device
        $user = User::factory()->create();
        $this->inTwoCompanies($user);
        $this->fakeTotpVerifier(verifies: true);
        $this->enable($user, $this->ownedCompany);
        $this->fromADevice();

        // When they confirm with a valid code
        $response = $this->confirm($user, $this->ownedCompany, '123456');

        // Then each company's audit trail records that 2FA was turned on, with the role the user holds there
        $this->assertAuditedInEachCompany($response, $user, AuditAction::TwoFactorEnabled);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 2);
    }

    /**
     * @return array<string, array{BillingPlan}>
     */
    public static function provideSubProPlans(): array
    {
        return [
            'free' => [BillingPlan::Free],
            'starter' => [BillingPlan::Starter],
        ];
    }

    protected function enable(User $user, Company $company): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson(
            '/api/v1/auth/2fa/enable',
            [],
            ['X-Company-Context' => $company->getKey()],
        );
    }

    protected function confirm(User $user, Company $company, string $code): TestResponse
    {
        return $this->confirmWith($user, $company, ['code' => $code]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function confirmWith(User $user, Company $company, array $payload): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson(
            '/api/v1/auth/2fa/confirm',
            $payload,
            ['X-Company-Context' => $company->getKey()],
        );
    }

    protected function assertSetupExpired(TestResponse $response, User $user): void
    {
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'TWO_FACTOR_SETUP_NOT_STARTED');
        $this->assertNoTwoFactorPersisted($user);
    }

    protected function assertFeatureUnavailable(TestResponse $response, User $user): void
    {
        $response->assertForbidden();
        $response->assertJsonPath('error_code', 'FEATURE_NOT_AVAILABLE');
        $response->assertJsonPath('upgrade_to', 'Pro');
        $this->assertNull(Cache::get("2fa-setup:{$user->getKey()}"), 'A blocked enrollment must stage no pending secret.');
    }

    protected function assertProvisioningReturnedWithoutPersisting(TestResponse $response, User $user): void
    {
        $response->assertOk();
        $secret = $response->json('data.secret');
        $this->assertIsString($secret);
        $uri = $response->json('data.otpauth_uri');
        $this->assertIsString($uri);
        $this->assertNotSame('', $secret, 'Enrollment must return a TOTP secret to provision the authenticator.');
        $this->assertStringStartsWith('otpauth://', $uri);
        $this->assertStringContainsString($secret, $uri);
        $this->assertNoTwoFactorPersisted($user);
    }

    protected function assertTwoFactorEnabled(TestResponse $response, User $user, string $stagedSecret): void
    {
        $response->assertOk();
        $user = User::query()->whereKey($user->getKey())->firstOrFail();
        $this->assertNotNull($user->two_factor_confirmed_at, '2FA must be marked enabled at confirm.');
        $this->assertNotEmpty($response->json('data.recovery_codes'), 'Recovery codes are shown once at confirm.');
        $this->assertNull(Cache::get("2fa-setup:{$user->getKey()}"), 'The staged secret is cleared once confirmed.');
        $this->assertSecretStoredEncrypted($user, $stagedSecret);
    }

    protected function assertSecretStoredEncrypted(User $user, string $stagedSecret): void
    {
        // Read the RAW column (bypassing the model's `encrypted` cast) so the test
        // would RED if the secret were ever stored in plaintext.
        $raw = (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_secret');
        $this->assertNotSame($stagedSecret, $raw, 'The TOTP secret must be encrypted at rest, not plaintext.');
        $this->assertSame($stagedSecret, Crypt::decryptString($raw), 'The encrypted secret must decrypt to the staged value.');
    }

    /**
     * @param  list<string>  $returnedCodes
     */
    protected function assertRecoveryCodesHashed(User $user, array $returnedCodes): void
    {
        $stored = User::query()->whereKey($user->getKey())->firstOrFail()->two_factor_recovery_codes ?? [];
        $this->assertSame(range(0, 9), array_keys($returnedCodes), 'Ten recovery codes come back as a list.');
        $this->assertCount(10, array_unique($returnedCodes), 'Recovery codes must be distinct.');
        $this->assertSame([], array_intersect($returnedCodes, $stored), 'No plaintext code may appear in storage.');
        foreach ($returnedCodes as $index => $code) {
            $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code, 'Every recovery code takes the XXXX-XXXX shape.');
            $this->assertTrue(Hash::check($code, $stored[$index]), 'Every returned code must verify against its stored hash.');
        }
    }

    /**
     * Scripts the four-character draws so the second code repeats the first, and
     * returns the ten distinct codes a confirm should hand back. Only the generator
     * draws four characters; every other draw (the validator's placeholder, once
     * per process) stays random.
     *
     * @return list<string>
     */
    protected function recoveryCodeDrawsRepeatingTheFirst(): array
    {
        $codes = array_map(fn (int $draw): string => sprintf('AAAA-%04d', $draw), range(1, 10));
        $halves = array_merge(...array_map(fn (string $code): array => explode('-', $code), [$codes[0], ...$codes]));
        Str::createRandomStringsUsing(function (int $length) use (&$halves): string {
            return ($length === 4 ? array_shift($halves) : null) ?? Str::password($length, symbols: false);
        });
        $this->beforeApplicationDestroyed(fn () => Str::createRandomStringsNormally());

        return $codes;
    }

    protected function assertEnableMarkerCarriesNoSecret(string $stagedSecret): void
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()->where('event_class', User2FAEnabled::class)->sole();
        $properties = $eloquentStoredEvent->event_properties;
        $this->assertSame(['userId', 'confirmedAt'], array_keys($properties), 'The marker must carry only non-secret metadata.');
        $this->assertStringNotContainsString($stagedSecret, (string) json_encode($properties), 'The TOTP secret must never enter the event store.');
    }

    protected function assertEnrollmentRolledBack(TestResponse $response, User $user): void
    {
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertNoTwoFactorPersisted($user);
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', User2FAEnabled::class)->count());
        $this->assertIsString(Cache::get("2fa-setup:{$user->getKey()}"), 'A rolled-back confirm must keep the staged secret.');
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    protected function assertNoTwoFactorPersisted(User $user): void
    {
        $this->assertDatabaseHas('users', [
            'id' => $user->getKey(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }
}
