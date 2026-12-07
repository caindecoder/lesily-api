<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AccessLog\Enums\AccessEvent;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\AccessLog\Entities\AccessLogEntry;
use App\Foundation\AccessLog\Enums\AccessEventReason;

class RecordStaffConsoleAccessTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string STAFF_PASSWORD = 'correct-horse-staff';

    protected const string CUSTOMER_PASSWORD = 'correct-horse-customer';

    protected const string WRONG_CODE = '000000';

    protected const array RECOVERY_CODES = ['recovery-code-one', 'recovery-code-two'];

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep(self::RECOVERY_CODES);
        $this->platformAdmin->update(['password' => self::STAFF_PASSWORD]);
        $this->attachMember($this->company, $this->platformAdmin, Role::factory()->create());
        $this->owner->update(['password' => self::CUSTOMER_PASSWORD]);
    }

    // Sad
    #[Test, DataProvider('provideFailedSignIns')]
    public function when_a_console_sign_in_fails_then_one_failed_sign_in_is_recorded_for_the_platform(string $who, AccessEventReason $accessEventReason): void
    {
        // Given a person and the credentials they try
        [$email, $password, $user] = $this->credentialsOf($who);

        // When they sign in to the console with them
        $this->signInThroughTheConsole($email, $password);

        // Then one failed sign-in row is recorded for that person, with its reason and no company
        $this->assertOnePlatformRowFor(AccessEvent::LoginFailed, $accessEventReason, $user);
    }

    #[Test]
    public function when_staff_enter_a_wrong_code_then_one_failed_sign_in_is_recorded_for_the_platform(): void
    {
        // Given a staff member past the password step, who is also an employee of Contoso
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);

        // When they enter a wrong code
        $this->enterTheCodeThroughTheConsole($challengeResponse, self::WRONG_CODE);

        // Then one failed sign-in row is recorded for them, for the wrong code, with no company
        $this->assertOnePlatformRowFor(AccessEvent::LoginFailed, AccessEventReason::WrongTwoFactorCode, $this->platformAdmin);
    }

    #[Test]
    public function when_a_person_taken_off_the_staff_list_enters_their_code_then_a_not_staff_failure_is_recorded(): void
    {
        // Given a staff member past the password step, then taken off the staff list
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);
        $this->allowlist([]);

        // When they enter their current code
        $this->enterTheCodeThroughTheConsole($challengeResponse, $this->currentCodeFor($this->platformAdmin));

        // Then one failed sign-in row is recorded for them, as not staff, with no company
        $this->assertOnePlatformRowFor(AccessEvent::LoginFailed, AccessEventReason::NotStaff, $this->platformAdmin);
    }

    #[Test]
    public function when_the_password_changes_before_the_code_is_entered_then_a_wrong_password_failure_is_recorded(): void
    {
        // Given a staff member past the password step, whose password is then changed
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);
        $this->platformAdmin->update(['password' => 'a-new-password']);

        // When they enter their current code
        $this->enterTheCodeThroughTheConsole($challengeResponse, $this->currentCodeFor($this->platformAdmin));

        // Then one failed sign-in row is recorded for them, for a wrong password, with no company
        $this->assertOnePlatformRowFor(AccessEvent::LoginFailed, AccessEventReason::WrongPassword, $this->platformAdmin);
    }

    #[Test]
    public function when_a_sign_in_is_held_back_at_the_password_step_then_the_blocked_try_is_recorded(): void
    {
        // Given five wrong passwords tried against a staff email
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->signInThroughTheConsole($this->platformAdmin->email, 'wrong-password');
        }

        // When a sixth is tried, past the sign-in limit
        $this->signInThroughTheConsole($this->platformAdmin->email, 'wrong-password');

        // Then one blocked try is recorded, with no person and no company
        $this->assertOnePlatformRowFor(AccessEvent::RateLimited, null, null);
    }

    #[Test]
    public function when_staff_are_held_back_at_the_code_step_then_the_blocked_try_is_recorded_and_no_second_challenge(): void
    {
        // Given a staff member past the password step who has entered five wrong codes
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->enterTheCodeThroughTheConsole($challengeResponse, self::WRONG_CODE);
        }

        // When they enter a sixth code, past the code step's limit
        $this->enterTheCodeThroughTheConsole($challengeResponse, self::WRONG_CODE);

        // Then one blocked try is recorded for them, and the only challenge row is the one from the password step
        $this->assertOnePlatformRowFor(AccessEvent::RateLimited, null, $this->platformAdmin);
        $this->assertOnePlatformRowFor(AccessEvent::LoginChallenged, null, $this->platformAdmin);
    }

    #[Test]
    public function when_a_signed_in_person_not_on_the_staff_list_opens_the_console_a_third_time_then_one_refusal_counts_three(): void
    {
        // Given Contoso's owner, not on the staff list, has opened the console twice
        $this->openTheConsoleAs($this->owner);
        $this->openTheConsoleAs($this->owner);

        // When they open it a third time
        $this->openTheConsoleAs($this->owner);

        // Then one refusal row is recorded for them, counted three times, with no company
        $this->assertOneRefusalCounting($this->owner, 3);
    }

    // Edge
    #[Test]
    public function when_staff_pass_the_password_step_then_one_challenge_is_recorded_for_the_platform(): void
    {
        // Given a staff member with two-step sign-in set up, who is also an employee of Contoso

        // When they sign in to the console with their password
        $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);

        // Then one challenge row is recorded for them, with no company, and none for Contoso
        $this->assertOnePlatformRowFor(AccessEvent::LoginChallenged, null, $this->platformAdmin);
    }

    #[Test]
    public function when_staff_sign_in_with_a_recovery_code_then_the_sign_in_is_recorded_as_a_recovery(): void
    {
        // Given a staff member past the password step, who is also an employee of Contoso
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);

        // When they enter one of their recovery codes in place of a code
        $this->enterTheRecoveryCodeThroughTheConsole($challengeResponse, self::RECOVERY_CODES[0]);

        // Then one sign-in row is recorded for them, for a recovery code, with no company
        $this->assertOnePlatformRowFor(AccessEvent::LoginSucceeded, AccessEventReason::RecoveryCode, $this->platformAdmin);
    }

    #[Test]
    public function when_staff_sign_in_with_their_code_and_a_stray_recovery_code_then_the_sign_in_is_not_recorded_as_a_recovery(): void
    {
        // Given a staff member past the password step
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);

        // When they enter their current code, with text left in the recovery-code field they did not switch to
        $this->enterTheCodeBesideARecoveryCodeThroughTheConsole($challengeResponse, $this->currentCodeFor($this->platformAdmin), self::RECOVERY_CODES[0]);

        // Then one sign-in row is recorded for them, with no reason and no company
        $this->assertOnePlatformRowFor(AccessEvent::LoginSucceeded, null, $this->platformAdmin);
    }

    // Happy
    #[Test]
    public function when_staff_sign_in_with_their_code_then_one_sign_in_is_recorded_for_the_platform(): void
    {
        // Given a staff member past the password step, who is also an employee of Contoso
        $challengeResponse = $this->signInThroughTheConsole($this->platformAdmin->email, self::STAFF_PASSWORD);

        // When they enter their current code
        $this->enterTheCodeThroughTheConsole($challengeResponse, $this->currentCodeFor($this->platformAdmin));

        // Then one sign-in row is recorded for them, with no reason and no company, and none for Contoso
        $this->assertOnePlatformRowFor(AccessEvent::LoginSucceeded, null, $this->platformAdmin);
    }

    #[Test]
    public function when_staff_sign_out_then_one_sign_out_is_recorded_for_the_platform(): void
    {
        // Given a staff member signed in to the console, who is also an employee of Contoso
        $this->actingAs($this->platformAdmin);

        // When they sign out
        $this->signOutOfTheConsole();

        // Then one sign-out row is recorded for them, with no company, and none for Contoso
        $this->assertOnePlatformRowFor(AccessEvent::LoggedOut, null, $this->platformAdmin);
    }

    public static function provideFailedSignIns(): array
    {
        return [
            'an unknown email' => ['nobody', AccessEventReason::UnknownAccount],
            'staff, a wrong password' => ['staff', AccessEventReason::WrongPassword],
            'a customer, their own password' => ['customer', AccessEventReason::NotStaff],
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: ?User}
     */
    protected function credentialsOf(string $who): array
    {
        return match ($who) {
            'staff' => [$this->platformAdmin->email, 'wrong-password', $this->platformAdmin],
            'customer' => [$this->owner->email, self::CUSTOMER_PASSWORD, $this->owner],
            default => ['nobody@example.com', 'any-password', null],
        };
    }

    protected function signInThroughTheConsole(string $email, string $password): TestResponse
    {
        return $this->submitToTheConsole(
            $this->componentSnapshotFrom($this->get($this->consoleUrl('/login'))),
            ['data.email' => $email, 'data.password' => $password],
            'authenticate',
        );
    }

    protected function assertOnePlatformRowFor(AccessEvent $accessEvent, ?AccessEventReason $accessEventReason, ?User $user): void
    {
        $this->assertSame(1, AccessLogEntry::query()->where('event', $accessEvent)->count());
        $accessLogEntry = AccessLogEntry::query()->where('event', $accessEvent)->sole();
        $this->assertSame([$accessEventReason, $user?->getKey(), null], [$accessLogEntry->reason, $accessLogEntry->user_id, $accessLogEntry->company_id]);
        $this->assertSame(0, AccessLogEntry::query()->where('company_id', $this->company->getKey())->count());
    }

    protected function enterTheCodeThroughTheConsole(TestResponse $challengeResponse, string $code): TestResponse
    {
        $snapshot = $challengeResponse->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $this->submitToTheConsole($snapshot, ['data.multiFactor.app.code' => $code], 'authenticate');
    }

    protected function assertOneRefusalCounting(User $user, int $occurrences): void
    {
        $this->assertDatabaseCount('access_log', 1);
        $accessLogEntry = AccessLogEntry::query()->sole();
        $this->assertSame(AccessEvent::NotFound, $accessLogEntry->event);
        $this->assertSame($user->getKey(), $accessLogEntry->user_id);
        $this->assertNull($accessLogEntry->company_id);
        $this->assertSame($occurrences, $accessLogEntry->occurrences);
    }

    protected function enterTheRecoveryCodeThroughTheConsole(TestResponse $challengeResponse, string $recoveryCode): TestResponse
    {
        $snapshot = $challengeResponse->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $this->submitToTheConsole($snapshot, ['data.multiFactor.app.useRecoveryCode' => true, 'data.multiFactor.app.recoveryCode' => $recoveryCode], 'authenticate');
    }

    protected function enterTheCodeBesideARecoveryCodeThroughTheConsole(TestResponse $challengeResponse, string $code, string $recoveryCode): TestResponse
    {
        $snapshot = $challengeResponse->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $this->submitToTheConsole($snapshot, ['data.multiFactor.app.code' => $code, 'data.multiFactor.app.recoveryCode' => $recoveryCode], 'authenticate');
    }

    protected function signOutOfTheConsole(): TestResponse
    {
        return $this->post($this->consoleUrl('/logout'));
    }
}
