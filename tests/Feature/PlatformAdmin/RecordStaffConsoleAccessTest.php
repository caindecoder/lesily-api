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

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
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

    protected function assertOneRefusalCounting(User $user, int $occurrences): void
    {
        $this->assertDatabaseCount('access_log', 1);
        $accessLogEntry = AccessLogEntry::query()->sole();
        $this->assertSame(AccessEvent::NotFound, $accessLogEntry->event);
        $this->assertSame($user->getKey(), $accessLogEntry->user_id);
        $this->assertNull($accessLogEntry->company_id);
        $this->assertSame($occurrences, $accessLogEntry->occurrences);
    }

    protected function enterTheCodeThroughTheConsole(TestResponse $challengeResponse, string $code): TestResponse
    {
        $snapshot = $challengeResponse->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $this->submitToTheConsole($snapshot, ['data.multiFactor.app.code' => $code], 'authenticate');
    }

    protected function signOutOfTheConsole(): TestResponse
    {
        return $this->post($this->consoleUrl('/logout'));
    }
}
