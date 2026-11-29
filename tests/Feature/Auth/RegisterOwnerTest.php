<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use App\Companies\Enums\CompanyStatus;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Consent\Entities\ConsentRecord;
use App\Consent\Events\ConsentRecorded;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\CountryConfig\Entities\Country;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\Auth\Events\UserSignedUpAsOwner;
use Illuminate\Database\UniqueConstraintViolationException;
use App\Foundation\Auth\UseCases\RegistrationUniquenessGuard;
use App\Foundation\Auth\UseCases\Commands\RegisterOwnerCommand;
use App\Foundation\Auth\Exceptions\RegistrationConflictException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class RegisterOwnerTest extends AuthTestCase
{
    private const EXISTING_EMAIL = 'existing@contoso.lk';

    private const EXISTING_BR = 'PV-99999999';

    private const EXISTING_EPF = 'A-999999';

    protected function setUp(): void
    {
        parent::setUp();

        // Registration fires the welcome + verification reactors (genesis side
        // effects); spy them at the boundary so this suite stays about the account.
        Notification::fake();

        // The owner pivot resolves Role::findByCode('owner') from the real
        // UC-1-136 catalog; production runs the seeder at deploy.
        $this->seedRbacCatalog();
        $this->travelTo('2026-06-08 00:00:00');
    }

    // Sad (validation) — a malformed payload is rejected before any aggregate runs.
    #[Test]
    #[DataProvider('invalidPayloadProvider')]
    public function when_the_registration_payload_is_invalid_then_it_is_rejected_and_nothing_is_created(array $override, string $invalidField, string $expectedMessage): void
    {
        // Given an otherwise-valid signup with one invalid field
        $payload = [...$this->validRegistrationPayload(), ...$override];

        // When the guest submits it
        $response = $this->postJson('/api/v1/auth/register', $payload);

        // Then registration is rejected, the offending field is reported and nothing is created or sent
        $this->assertRejectedAndNothingCreated($response, $invalidField, $expectedMessage);
    }

    /**
     * Each row blanks, nulls or corrupts one field of an otherwise-valid payload and
     * pins the rule's verbatim message.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidPayloadProvider(): array
    {
        return [
            'missing password' => [['password' => ''], 'password', 'The password field is required.'],
            'weak password' => [['password' => 'short'], 'password', 'Password must be at least 8 characters.'],
            'terms null' => [['acceptedTos' => null], 'acceptedTos', 'You must agree to the Terms of Service to continue.'],
            'terms not accepted' => [['acceptedTos' => false], 'acceptedTos', 'You must agree to the Terms of Service to continue.'],
            'missing name' => [['name' => ''], 'name', 'The name field is required.'],
            'over-long name' => [['name' => str_repeat('a', 256)], 'name', 'The name field must not be greater than 255 characters.'],
            'missing email' => [['email' => ''], 'email', 'The email field is required.'],
            'owner email not an email' => [['email' => 'nimal-at-contoso'], 'email', 'The email field must be a valid email address.'],
            'missing company name' => [['companyName' => ''], 'companyName', 'The company name field is required.'],
            'over-long company name' => [['companyName' => str_repeat('a', 256)], 'companyName', 'The company name field must not be greater than 255 characters.'],
            'missing BR number' => [['brNumber' => ''], 'brNumber', 'The BR (Business Registration) number is required.'],
            'BR with no digit' => [['brNumber' => 'PVABC'], 'brNumber', 'Invalid BR number format.'],
            'BR with a symbol' => [['brNumber' => 'PV#1234'], 'brNumber', 'Invalid BR number format.'],
            'company BR with a letter in its digits' => [['brNumber' => 'PV 12A45'], 'brNumber', 'Invalid BR number format.'],
            'company BR over eight digits' => [['brNumber' => 'PV 123456789'], 'brNumber', 'Invalid BR number format.'],
            'legacy BR malformed' => [['brNumber' => 'N(PVS) X1'], 'brNumber', 'Invalid BR number format.'],
            'public company BR with a letter in its digits' => [['brNumber' => 'PB 12A45'], 'brNumber', 'Invalid BR number format.'],
            'guarantee company BR over eight digits' => [['brNumber' => 'GL 123456789'], 'brNumber', 'Invalid BR number format.'],
            'guarantee company BR with a letter in its digits' => [['brNumber' => 'GA 12A45'], 'brNumber', 'Invalid BR number format.'],
            'quoted company BR with a malformed suffix' => [['brNumber' => 'PQ 1234 PBX'], 'brNumber', 'Invalid BR number format.'],
            'legacy BR over eight digits' => [['brNumber' => 'N(PVS) 123456789'], 'brNumber', 'Invalid BR number format.'],
            'legacy BR with trailing characters' => [['brNumber' => 'N(PVS) 123X'], 'brNumber', 'Invalid BR number format.'],
            'BR that is not text' => [['brNumber' => ['PV 7935']], 'brNumber', 'The br number field must be a string.'],
            'over-long BR number' => [['brNumber' => str_repeat('b', 256)], 'brNumber', 'The br number field must not be greater than 255 characters.'],
            'missing EPF number' => [['epfNumber' => ''], 'epfNumber', 'The EPF employer number is required.'],
            'EPF with two letters' => [['epfNumber' => 'AB/12345'], 'epfNumber', 'Invalid EPF number format.'],
            'EPF with seven digits' => [['epfNumber' => 'A/1234567'], 'epfNumber', 'Invalid EPF number format.'],
            'EPF with no letter' => [['epfNumber' => '12345'], 'epfNumber', 'Invalid EPF number format.'],
            'EPF with no digits' => [['epfNumber' => 'A/'], 'epfNumber', 'Invalid EPF number format.'],
            'EPF that is not text' => [['epfNumber' => ['A/12345']], 'epfNumber', 'The epf number field must be a string.'],
            'over-long EPF number' => [['epfNumber' => str_repeat('e', 256)], 'epfNumber', 'The epf number field must not be greater than 255 characters.'],
            'missing country' => [['country' => ''], 'country', 'The country field is required.'],
            'country beyond two characters' => [['country' => 'LKA'], 'country', 'The country field must be 2 characters.'],
            'missing emergency contact name' => [['emergencyContactName' => ''], 'emergencyContactName', 'The emergency contact name field is required.'],
            'missing emergency contact email' => [['emergencyContactEmail' => ''], 'emergencyContactEmail', 'The emergency contact email field is required.'],
            'emergency contact email not an email' => [['emergencyContactEmail' => 'kamala-at-contoso'], 'emergencyContactEmail', 'The emergency contact email must be a valid email address.'],
            'missing emergency contact phone' => [['emergencyContactPhone' => ''], 'emergencyContactPhone', 'The emergency contact phone field is required.'],
            'phone not a number' => [['emergencyContactPhone' => '12345'], 'emergencyContactPhone', 'The emergency contact phone must be a valid phone number.'],
            'phone that is not text' => [['emergencyContactPhone' => ['0712345678']], 'emergencyContactPhone', 'The emergency contact phone field must be a string.'],
            'phone outside Sri Lanka' => [['emergencyContactPhone' => '+442071838750'], 'emergencyContactPhone', 'The emergency contact phone must be a valid phone number.'],
            'phone outside Sri Lanka with its country named' => [['emergencyContactPhone' => '+442071838750', 'emergencyContactPhone_country' => 'GB'], 'emergencyContactPhone', 'The emergency contact phone must be a valid phone number.'],
            'phone outside Sri Lanka with the country key redirected' => [['emergencyContactPhone' => '+442071838750', 'LK' => 'GB'], 'emergencyContactPhone', 'The emergency contact phone must be a valid phone number.'],
            'missing relationship' => [['emergencyContactRelationship' => ''], 'emergencyContactRelationship', 'The emergency contact relationship field is required.'],
            'relationship not on the list' => [['emergencyContactRelationship' => 'cousin'], 'emergencyContactRelationship', 'The selected emergency contact relationship is invalid.'],
        ];
    }

    // Sad (conflict) — a globally-unique identifier already in use is rejected
    // with 409 (well-formed but conflicts with current state — api-conventions §6),
    // and nothing new is persisted.
    #[Test]
    #[DataProvider('duplicateFieldProvider')]
    public function when_a_registration_field_is_already_registered_then_it_conflicts(array $override, string $expectedCode, string $expectedMessage): void
    {
        // Given an account already holds these identifiers
        $this->givenAnExistingOwnerAccount();
        $usersBefore = User::query()->count();
        $companiesBefore = Company::query()->count();

        // When a guest registers colliding on one of them
        $response = $this->postJson('/api/v1/auth/register', [...$this->validRegistrationPayload(), ...$override]);

        // Then the registration conflicts, creates nothing new and welcomes nobody
        $this->assertConflict($response, $expectedCode, $expectedMessage);
        $this->assertNothingCreatedOrSent($usersBefore, $companiesBefore);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function duplicateFieldProvider(): array
    {
        return [
            'email' => [['email' => self::EXISTING_EMAIL], 'EMAIL_REGISTERED', 'This email is already registered. Try logging in.'],
            'business registration number' => [['brNumber' => self::EXISTING_BR], 'BR_NUMBER_REGISTERED', 'This BR number is already registered.'],
            'employer provident fund number' => [['epfNumber' => self::EXISTING_EPF], 'EPF_NUMBER_REGISTERED', 'This EPF number is already registered.'],
        ];
    }

    // Sad (conflict precedence) — when several identifiers collide at once, the
    // guard reports the first in its own order (email, then BR, then EPF).
    #[Test]
    #[DataProvider('collidingFieldsProvider')]
    public function when_several_registration_fields_are_already_registered_then_the_first_conflict_in_guard_order_is_reported(array $override, string $expectedCode, string $expectedMessage): void
    {
        // Given an account already holds these identifiers
        $this->givenAnExistingOwnerAccount();
        $usersBefore = User::query()->count();
        $companiesBefore = Company::query()->count();

        // When a guest registers colliding on two of them at once
        $response = $this->postJson('/api/v1/auth/register', [...$this->validRegistrationPayload(), ...$override]);

        // Then the first conflict in guard order is reported and nothing is created or sent
        $this->assertConflict($response, $expectedCode, $expectedMessage);
        $this->assertNothingCreatedOrSent($usersBefore, $companiesBefore);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function collidingFieldsProvider(): array
    {
        return [
            'email and BR both taken' => [['email' => self::EXISTING_EMAIL, 'brNumber' => self::EXISTING_BR], 'EMAIL_REGISTERED', 'This email is already registered. Try logging in.'],
            'BR and EPF both taken' => [['brNumber' => self::EXISTING_BR, 'epfNumber' => self::EXISTING_EPF], 'BR_NUMBER_REGISTERED', 'This BR number is already registered.'],
        ];
    }

    // Sad — a registration whose client IP can't be resolved (an empty REMOTE_ADDR) is rejected
    // with a clean 422, NOT a 500, and no consent record is minted without its IP.
    #[Test]
    public function when_the_client_ip_is_undeterminable_then_registration_is_rejected_as_invalid(): void
    {
        // Given a guest whose request carries no resolvable client IP
        // When they register
        $response = $this->withServerVariables(['REMOTE_ADDR' => ''])
            ->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then it is rejected as a validation error (a clean 4xx), not a server crash,
        // and the refusal happens before anything is written — the guard sits ahead of
        // the transaction, so a relocation below it would leave an orphan account
        $this->assertValidationRejected($response, 'ip', 'The ip field is required.');
        $this->assertNothingPersisted();
    }

    #[Test]
    public function when_the_registration_cannot_be_audited_then_no_owner_or_company_is_created(): void
    {
        // Given a guest with the full signup payload, and an audit trail that takes the
        // company's four rows but cannot write the registration's
        config(['app.debug' => false]);
        $this->failTheAuditTrailAfter(4);

        // When they register as owner
        $response = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then the request fails and the owner, the company and its trial are all rolled back
        $response->assertInternalServerError();
        $this->assertNothingPersisted();
    }

    // Edge (race backstop) — two concurrent signups can both pass the pre-tx
    // check-then-act guard; the second to persist hits the DB UNIQUE constraint.
    // That backstop must surface the same field-specific 409, never a 500.
    #[Test]
    #[DataProvider('duplicateFieldProvider')]
    public function when_a_race_slips_past_the_uniqueness_guard_then_the_database_backstop_still_conflicts(array $override, string $expectedCode, string $expectedMessage): void
    {
        // Given an account already holds these identifiers, and the pre-tx guard is
        // bypassed to reproduce the concurrent race that slips past check-then-act
        $this->givenAnExistingOwnerAccount();
        $this->bypassUniquenessGuard();
        $usersBefore = User::query()->count();
        $companiesBefore = Company::query()->count();

        // When a guest registers colliding on one of them
        $response = $this->postJson('/api/v1/auth/register', [...$this->validRegistrationPayload(), ...$override]);

        // Then the database backstop conflicts identically and creates nothing new
        $this->assertConflict($response, $expectedCode, $expectedMessage);
        $this->assertNoNewAccounts($usersBefore, $companiesBefore);
    }

    // Edge (re-raise) — a unique violation the translator cannot map (an index
    // outside email/BR/EPF) must surface as the original 500, never be masked as a
    // registration 409. Bypassing the guard AND nulling the translation forces the
    // backstop down the unmapped path while a real duplicate still trips the index.
    #[Test]
    public function when_the_backstop_cannot_map_the_violation_then_the_original_error_is_not_masked(): void
    {
        // Given the pre-tx guard is bypassed and the translator maps nothing
        config(['app.debug' => false]);
        $this->givenAnExistingOwnerAccount();
        $this->app->instance(RegistrationUniquenessGuard::class, new class extends RegistrationUniquenessGuard
        {
            public function ensureUnique(RegisterOwnerCommand $command): void {}

            public function conflictFor(UniqueConstraintViolationException $violation): ?RegistrationConflictException
            {
                return null;
            }
        });
        $usersBefore = User::query()->count();
        $companiesBefore = Company::query()->count();

        // When a guest collides on email so the DB UNIQUE constraint genuinely fires
        $response = $this->postJson('/api/v1/auth/register', [...$this->validRegistrationPayload(), 'email' => self::EXISTING_EMAIL]);

        // Then the original database fault surfaces, never a masked conflict
        $response->assertInternalServerError();
        $response->assertJsonPath('error_code', 'INTERNAL_ERROR');
        $this->assertNoNewAccounts($usersBefore, $companiesBefore);
    }

    // Edge (atomic rollback) — an unsupported country passes shape validation but
    // throws mid-transaction (after the owner is written), proving the whole
    // registration rolls back as one unit.
    #[Test]
    public function when_an_unsupported_country_is_submitted_then_nothing_is_persisted(): void
    {
        // Given a signup for a country with no stored row
        $payload = [...$this->validRegistrationPayload(), 'country' => 'ZZ'];

        // When the guest submits it
        $response = $this->postJson('/api/v1/auth/register', $payload);

        // Then the request is rejected and the half-built account is rolled back
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'UNSUPPORTED_COUNTRY');
        $response->assertJsonPath('message', 'Selected country is not supported.');
        $this->assertNothingPersisted();
    }

    #[Test]
    public function when_a_stored_country_code_is_submitted_in_lower_case_then_nothing_is_persisted(): void
    {
        // Given a signup for Sri Lanka's code written in lower case
        $payload = [...$this->validRegistrationPayload(), 'country' => 'lk'];

        // When the guest submits it
        $response = $this->postJson('/api/v1/auth/register', $payload);

        // Then the request is rejected as an unsupported country and nothing is kept
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'UNSUPPORTED_COUNTRY');
        $this->assertNothingPersisted();
    }

    #[Test]
    public function when_a_country_with_a_stored_row_is_submitted_then_the_company_is_registered(): void
    {
        // Given a stored country other than Sri Lanka and a signup for it
        $country = Country::factory()->create();
        $payload = [...$this->validRegistrationPayload(), 'country' => $country->code];

        // When the guest submits it
        $response = $this->postJson('/api/v1/auth/register', $payload);

        // Then the owner is registered with a company in that country
        $this->assertRegistrationSucceeded($response);
        $this->assertSame($country->code, Company::query()->sole()->country);
    }

    // Edge (rate limit) — the public register endpoint runs under the auth-tier
    // per-IP limit (10/min) so credential-stuffing and signup abuse are throttled.
    #[Test]
    public function when_registration_attempts_exceed_the_auth_rate_limit_then_they_are_throttled(): void
    {
        // Given the per-IP auth quota for the minute is exhausted
        $this->exhaustAuthLimit(10, '/api/v1/auth/register');

        // When another registration is attempted
        $response = $this->postJson('/api/v1/auth/register', []);

        // Then it is throttled with retry guidance
        $this->assertThrottled($response);
    }

    // Edge (rate limit) — the limit is keyed per-IP, so one abusive client can't
    // throttle signups for everyone (the limiter is excluded from mutation testing,
    // so this behavioural test is the only guard on the ->by(ip) key).
    #[Test]
    public function when_a_separate_ip_registers_then_it_is_unaffected_by_another_ips_throttle(): void
    {
        // Given one IP has exhausted its auth quota for the minute
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.1']);
        $this->exhaustAuthLimit(10, '/api/v1/auth/register');
        $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests();

        // When a different IP makes its first attempt
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.2'])
            ->postJson('/api/v1/auth/register', []);

        // Then it is not throttled by the other IP's exhausted quota
        $response->assertUnprocessable();
    }

    #[Test]
    #[DataProvider('acceptedValueProvider')]
    public function when_a_field_takes_an_accepted_form_then_the_owner_is_registered(array $override): void
    {
        // Given a signup whose field takes one of its accepted forms
        $payload = [...$this->validRegistrationPayload(), ...$override];

        // When the guest submits it
        $response = $this->postJson('/api/v1/auth/register', $payload);

        // Then the owner is registered
        $this->assertRegistrationSucceeded($response);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function acceptedValueProvider(): array
    {
        return [
            'BR of a private company' => [['brNumber' => 'PV 7935']],
            'BR padded to eight digits' => [['brNumber' => 'PV00302809']],
            'BR with a hyphen' => [['brNumber' => 'PV-12345678']],
            'BR of a public company with its suffixes' => [['brNumber' => 'PV 7617 PB/PQ']],
            'BR of a quoted company' => [['brNumber' => 'PQ 160']],
            'BR of a guarantee company' => [['brNumber' => 'GA 2336']],
            'BR in the legacy form' => [['brNumber' => 'N(PVS) 17333']],
            'BR in the legacy form without a space' => [['brNumber' => 'N(PVS)17333']],
            'BR in lower case' => [['brNumber' => 'pv 7935']],
            'BR from a provincial registry' => [['brNumber' => 'WP/RBN/1234']],
            'BR from a provincial registry starting like a prefix' => [['brNumber' => 'GAMPAHA/123']],
            'EPF as on the registration form' => [['epfNumber' => 'A/099999']],
            'EPF with a space' => [['epfNumber' => 'A 85000']],
            'EPF with a hyphen' => [['epfNumber' => 'A-12345']],
            'EPF run together' => [['epfNumber' => 'A12345']],
            'EPF in lower case' => [['epfNumber' => 'a/12345']],
            'phone in local form' => [['emergencyContactPhone' => '0712345678']],
            'phone with the country code' => [['emergencyContactPhone' => '+94712345678']],
            'phone with the country code and spaces' => [['emergencyContactPhone' => '+94 71 234 5678']],
            'relationship spouse' => [['emergencyContactRelationship' => 'spouse']],
            'relationship parent' => [['emergencyContactRelationship' => 'parent']],
            'relationship sibling' => [['emergencyContactRelationship' => 'sibling']],
            'relationship business partner' => [['emergencyContactRelationship' => 'business_partner']],
            'relationship lawyer' => [['emergencyContactRelationship' => 'lawyer']],
            'relationship other' => [['emergencyContactRelationship' => 'other']],
        ];
    }

    #[Test]
    public function when_another_company_already_has_the_name_then_the_owner_is_still_registered(): void
    {
        // Given a company already registered under the same name
        Company::factory()->named('Contoso')->create();

        // When a guest registers a company of that name
        $response = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then the owner is registered beside the existing company of that name
        $this->assertRegistrationSucceeded($response);
        $this->assertSame(2, Company::query()->where('name', 'Contoso')->count());
    }

    // Edge — register is UA-derived (no deviceName on the register contract, per design):
    // a client-supplied deviceName smuggled into the body is ignored in favour of the
    // User-Agent, so the signup seam can't be used to set an arbitrary token name.
    #[Test]
    public function when_an_owner_registers_with_a_supplied_device_name_then_it_is_ignored_in_favour_of_the_user_agent(): void
    {
        // Given a guest registering from a device, also smuggling a deviceName into the body
        // When they register
        $this->withHeader('User-Agent', 'Mozilla/5.0 (TestAgent)')
            ->postJson('/api/v1/auth/register', [
                ...$this->validRegistrationPayload(),
                'deviceName' => 'Smuggled Device',
            ])->assertCreated();

        // Then the supplied name is ignored — the token is named for the User-Agent
        $owner = User::query()->where('email', 'nimal@contoso.lk')->sole();
        $this->assertTokenNamed($owner, 'Mozilla/5.0 (TestAgent)');
    }

    // Edge — registration mints the owner's first session, so the device name + "last
    // seen" stamp apply here too (register has no deviceName field — UA-derived).
    #[Test]
    public function when_an_owner_registers_then_the_token_is_named_for_the_device_and_last_logged_at_is_stamped(): void
    {
        // Given a guest registering from a device (the clock is frozen in setUp)
        // When they register
        $this->withHeader('User-Agent', 'Mozilla/5.0 (TestAgent)')
            ->postJson('/api/v1/auth/register', $this->validRegistrationPayload())
            ->assertCreated();

        // Then the owner's session token is named for the device and last_logged_at is stamped
        $owner = User::query()->where('email', 'nimal@contoso.lk')->sole();
        $this->assertTokenNamed($owner, 'Mozilla/5.0 (TestAgent)');
        $this->assertLastLoggedAtStamped($owner);
    }

    #[Test]
    public function when_an_owner_signs_up_with_a_local_phone_then_it_is_stored_in_international_form(): void
    {
        // Given a guest whose emergency contact's phone is written the local way
        $payload = [...$this->validRegistrationPayload(), 'emergencyContactPhone' => '0771234567'];

        // When the guest registers as owner
        $response = $this->postJson('/api/v1/auth/register', $payload);

        // Then the contact's phone is stored as +94771234567
        $this->assertRegistrationSucceeded($response);
        $this->assertOwnerEnrolledWithEmergencyContact('nimal@contoso.lk');
    }

    // Happy — the walking skeleton: one POST stands up the whole owner account.
    #[Test]
    public function when_a_valid_owner_registers_then_the_company_starts_its_trial_with_the_owner_enrolled(): void
    {
        // Given a guest with the full signup payload
        // When the guest registers as owner
        $response = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then the owner account is stood up atomically
        $this->assertRegistrationSucceeded($response);
        $this->assertOwnerAccountProjected('nimal@contoso.lk');
        $this->assertCompanyOnTrialWithOwner('nimal@contoso.lk');
        $this->assertOwnerEnrolledWithEmergencyContact('nimal@contoso.lk');
        $this->assertConsentRecorded('nimal@contoso.lk');
        $this->assertConsentStored('nimal@contoso.lk');
        $this->assertCompanyFollowsItsCountry('nimal@contoso.lk');
    }

    // Happy — the issued token is a real credential: it authenticates the new owner
    // straight through auth:sanctum + auth.company (#03) with the fresh membership.
    #[Test]
    public function when_the_registration_token_is_used_then_it_authenticates_the_new_owner(): void
    {
        // Given a freshly registered owner and the token + company from the response
        $registrationResponse = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());
        $token = $this->issuedTokenFrom($registrationResponse);
        $companyId = $this->companyIdFrom($registrationResponse);

        // When the token is used against a company-scoped route
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/_test/company-context-probe', ['X-Company-Context' => $companyId]);

        // Then it authenticates the owner and binds their company
        $response->assertOk();
        $response->assertJsonPath('company_id', $companyId);
    }

    #[Test]
    public function when_an_owner_registers_then_the_registration_is_audited_with_its_origin(): void
    {
        // Given a guest on a known device with the full signup payload
        $this->fromADevice();

        // When they register as owner
        $response = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then their registration is audited in their new company, as theirs, with where it came from
        $response->assertCreated();
        $this->assertRegistrationAudited($response, User::query()->where('email', 'nimal@contoso.lk')->sole());
    }

    #[Test]
    public function when_an_owner_registers_then_the_company_and_each_consent_are_audited(): void
    {
        // Given a guest on a known device, with the terms at v1.0 and the privacy policy at v2.3
        $this->fromADevice();
        config(['lesily.policies' => ['tos' => 'v1.0', 'privacy' => 'v2.3']]);

        // When they register as owner
        $response = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then the new company holds five rows: the registration, its creation, the emergency contact and each consent
        $response->assertCreated();
        $owner = User::query()->where('email', 'nimal@contoso.lk')->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();
        $this->assertCompanyCreationAudited($response, $company, $owner);
        $this->assertConsentsAudited($response, $company, $owner);
        $this->assertSame(5, AuditEntry::query()->where('company_id', $company->getKey())->count());
    }

    #[Test]
    public function when_an_owner_registers_then_the_emergency_contact_is_audited_encrypted(): void
    {
        // Given a guest on a known device
        $this->fromADevice();

        // When they register as owner, naming an emergency contact
        $response = $this->postJson('/api/v1/auth/register', $this->validRegistrationPayload());

        // Then the contact they set is audited from nothing to its four values, each encrypted
        $response->assertCreated();
        $owner = User::query()->where('email', 'nimal@contoso.lk')->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();
        $this->assertContactChangeAudited($response, $this->membershipOf($company, $owner), [
            'name' => ['from' => null, 'to' => 'Kamala Perera'],
            'email' => ['from' => null, 'to' => 'kamala@contoso.lk'],
            'phone' => ['from' => null, 'to' => '+94771234567'],
            'relationship' => ['from' => null, 'to' => 'spouse'],
        ]);
        $this->assertSame(5, AuditEntry::query()->where('company_id', $company->getKey())->count());
    }

    protected function assertRegistrationAudited(TestResponse $response, User $owner): void
    {
        $requestId = $response->headers->get('Correlation-Id');
        $this->assertIsString($requestId);
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $owner->getKey())
            ->where('event_class', UserSignedUpAsOwner::class)
            ->sole();
        $auditEntry = AuditEntry::query()->where('action', AuditAction::UserRegistered)->sole();

        $this->assertSame([
            'company_id' => $company->getKey(),
            'stored_event_id' => $eloquentStoredEvent->getKey(),
            'event_class' => 'UserSignedUpAsOwner',
            'subject' => ['user', $owner->getKey(), $owner->name],
            'description' => 'User registered',
            'actor' => [$owner->getKey(), 'owner', $owner->name],
            'origin' => [self::DEVICE_IP, self::DEVICE, $requestId],
            'metadata' => null,
            'severity' => 'info',
        ], [
            'company_id' => $auditEntry->company_id,
            'stored_event_id' => $auditEntry->stored_event_id,
            'event_class' => $auditEntry->event_class,
            'subject' => [$auditEntry->subject_type->value, $auditEntry->subject_id, $auditEntry->subject_label],
            'description' => $auditEntry->description,
            'actor' => [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label],
            'origin' => [$auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id],
            'metadata' => $auditEntry->metadata,
            'severity' => $auditEntry->severity,
        ]);
    }

    protected function assertRegistrationSucceeded(TestResponse $response): void
    {
        $response->assertCreated();
        $response->assertJsonStructure(['data' => ['token', 'user' => ['id'], 'company' => ['id']]]);
        $response->assertJsonPath('data.user.name', 'Nimal Perera');
        $response->assertJsonPath('data.user.email', 'nimal@contoso.lk');
    }

    protected function assertOwnerAccountProjected(string $email): void
    {
        $user = User::query()->where('email', $email)->sole();

        $this->assertSame('Nimal Perera', $user->name);
        $this->assertTrue(Hash::check('S3cure-Pass!', $user->password));
    }

    protected function assertCompanyOnTrialWithOwner(string $ownerEmail): void
    {
        $owner = User::query()->where('email', $ownerEmail)->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();

        $this->assertSame('Contoso', $company->name);
        $this->assertSame(CompanyStatus::Trial, $company->status);
        $this->assertSame('2026-07-08 00:00:00', $company->trial_ends_at?->toDateTimeString());
        $this->assertDatabaseHas('subscriptions', [
            'company_id' => $company->getKey(),
            'status' => 'trial',
            'trial_ends_at' => '2026-07-08 00:00:00',
        ]);
    }

    protected function assertConsentRecorded(string $ownerEmail): void
    {
        $owner = User::query()->where('email', $ownerEmail)->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();

        // One version-stamped record per policy type (UC-1-069); sole() doubles
        // as the exactly-one-per-type count assertion, and the total bounds the set.
        $this->assertSame(2, LesilyStoredEvent::query()
            ->whereForCompany($company->getKey())
            ->where('event_class', ConsentRecorded::class)
            ->count());

        foreach (['tos', 'privacy'] as $policyType) {
            $eloquentStoredEvent = LesilyStoredEvent::query()
                ->whereForCompany($company->getKey())
                ->where('event_class', ConsentRecorded::class)
                ->where('event_properties->policyType', $policyType)
                ->sole();

            $this->assertSame('v1.0', $eloquentStoredEvent->event_properties['version']);
            $this->assertSame($owner->getKey(), $eloquentStoredEvent->event_properties['userId']);
            $this->assertSame('127.0.0.1', $eloquentStoredEvent->event_properties['ip']);
        }
    }

    protected function assertConsentStored(string $ownerEmail): void
    {
        $owner = User::query()->where('email', $ownerEmail)->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();

        $this->assertSame(2, ConsentRecord::query()->where('company_id', $company->getKey())->count());

        foreach (['tos', 'privacy'] as $policyType) {
            $consent = ConsentRecord::query()
                ->where('company_id', $company->getKey())
                ->where('policy_type', $policyType)
                ->sole();
            $eloquentStoredEvent = LesilyStoredEvent::query()
                ->whereForCompany($company->getKey())
                ->where('event_class', ConsentRecorded::class)
                ->where('event_properties->policyType', $policyType)
                ->sole();

            $this->assertSame(
                [$owner->getKey(), 'v1.0', '127.0.0.1', '2026-06-08 00:00:00', $eloquentStoredEvent->getKey()],
                [$consent->user_id, $consent->version, $consent->ip_address, $consent->consented_at->toDateTimeString(), $consent->stored_event_id],
            );
        }
    }

    protected function assertCompanyFollowsItsCountry(string $ownerEmail): void
    {
        $owner = User::query()->where('email', $ownerEmail)->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();

        $this->assertDatabaseHas('company_settings', [
            'company_id' => $company->getKey(),
            'currency' => null,
            'timezone' => null,
            'locale_default' => null,
            'fiscal_year_start_month' => null,
            'working_days_per_week' => null,
            'default_work_hours_per_day' => null,
        ]);
    }

    protected function assertOwnerEnrolledWithEmergencyContact(string $ownerEmail): void
    {
        $owner = User::query()->where('email', $ownerEmail)->sole();
        $company = Company::query()->where('owner_id', $owner->getKey())->sole();
        $ownerRole = Role::findByCode('owner');

        $this->assertNotNull($ownerRole);
        $companyUser = CompanyUser::query()
            ->where('user_id', $owner->getKey())
            ->where('company_id', $company->getKey())
            ->where('role_id', $ownerRole->getKey())
            ->sole();
        $this->assertSame(
            ['Kamala Perera', 'kamala@contoso.lk', '+94771234567', 'spouse'],
            [$companyUser->emergency_contact_name, $companyUser->emergency_contact_email, $companyUser->emergency_contact_phone, $companyUser->emergency_contact_relationship],
        );
    }

    protected function givenAnExistingOwnerAccount(): void
    {
        User::factory()->withEmail(self::EXISTING_EMAIL)->create();
        Company::factory()->registeredAs(self::EXISTING_BR, self::EXISTING_EPF)->create();
    }

    protected function assertConflict(TestResponse $response, string $expectedCode, string $expectedMessage): void
    {
        $response->assertConflict();
        $response->assertJsonPath('error_code', $expectedCode);
        $response->assertJsonPath('message', $expectedMessage);
        $response->assertJsonPath('errors', []);
        $response->assertJsonStructure(['status', 'message', 'error_code', 'errors', 'correlation_id']);
        $this->assertNotEmpty($response->json('correlation_id'));
    }

    protected function assertNoNewAccounts(int $usersBefore, int $companiesBefore): void
    {
        $this->assertSame($usersBefore, User::query()->count(), 'No user may be created on a conflict.');
        $this->assertSame($companiesBefore, Company::query()->count(), 'No company may be created on a conflict.');
        $this->assertDatabaseCount('stored_events', 0);
        $this->assertNothingAudited();
    }

    protected function assertNothingCreatedOrSent(int $usersBefore, int $companiesBefore): void
    {
        $this->assertNoNewAccounts($usersBefore, $companiesBefore);
        Notification::assertNothingSent();
    }

    protected function bypassUniquenessGuard(): void
    {
        // Replace the pre-transaction check with a no-op so the request reaches the
        // DB UNIQUE constraint — the only honest single-process way to exercise the
        // race backstop, where the conflict is detected by the database, not the guard.
        $this->app->instance(RegistrationUniquenessGuard::class, new class extends RegistrationUniquenessGuard
        {
            public function ensureUnique(RegisterOwnerCommand $command): void {}
        });
    }

    protected function assertRejectedAndNothingCreated(TestResponse $response, string $invalidField, string $expectedMessage): void
    {
        $this->assertValidationRejected($response, $invalidField, $expectedMessage);
        $this->assertNothingPersisted();
        Notification::assertNothingSent();
    }

    protected function assertNothingPersisted(): void
    {
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('companies', 0);
        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertDatabaseCount('company_user', 0);
        $this->assertDatabaseCount('stored_events', 0);
        $this->assertNothingAudited();
    }
}
