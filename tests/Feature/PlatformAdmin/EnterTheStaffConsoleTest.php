<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

class EnterTheStaffConsoleTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
    }

    // Sad
    #[Test]
    public function when_a_visitor_who_is_not_signed_in_opens_the_console_then_they_are_sent_to_the_sign_in_page(): void
    {
        // Given nobody is signed in

        // When they open the staff console
        $response = $this->openTheConsoleAs(null);

        // Then they are sent to the console's sign-in page, still signed out
        $this->assertSentToSignIn($response);
    }

    #[Test]
    public function when_a_signed_in_person_not_on_the_staff_list_opens_the_console_then_nothing_is_found(): void
    {
        // Given Contoso's owner is signed in, and the staff list names a staff member, not them
        $this->aPlatformAdmin();

        // When the owner opens the staff console
        $response = $this->openTheConsoleAs($this->owner);

        // Then the response is not found, a page that reveals no console
        $this->assertConsoleNotRevealed($response);
    }

    #[Test]
    public function when_the_staff_list_is_empty_then_nobody_is_let_in(): void
    {
        // Given a person who would be staff, signed in, and the staff list emptied
        $platformAdmin = $this->aPlatformAdmin();
        $this->allowlist([]);

        // When they open the staff console
        $response = $this->openTheConsoleAs($platformAdmin);

        // Then the response is not found, a page that reveals no console
        $this->assertConsoleNotRevealed($response);
    }

    #[Test]
    public function when_staff_without_two_step_open_the_console_then_they_are_sent_to_set_it_up(): void
    {
        // Given a staff member signed in who has not set up two-step sign-in
        $platformAdmin = $this->aPlatformAdmin();

        // When they open the staff console
        $response = $this->openTheConsoleAs($platformAdmin);

        // Then they are sent to the two-step set-up page, still signed in
        $this->assertSentToSetUp($response, $platformAdmin);
    }

    #[Test]
    public function when_a_console_action_is_sent_to_the_api_host_then_nothing_is_found(): void
    {
        // Given the API's own host, not the console's

        // When a console action is sent to the API host's console action address
        $response = $this->sendAConsoleActionToTheApiHost();

        // Then the response is not found, and the API host starts no console session
        $this->assertNoConsoleOnTheApiHost($response);
    }

    #[Test]
    public function when_a_person_taken_off_the_staff_list_acts_on_an_open_console_page_then_nothing_is_found(): void
    {
        // Given a staff member with the dashboard open, then taken off the staff list
        $snapshot = $this->componentSnapshotFrom($this->openTheConsoleAs($this->aPlatformAdminWithTwoStep()));
        $this->allowlist([]);

        // When they act on the open page
        $response = $this->submitToTheConsole($snapshot, [], '$refresh');

        // Then the response is not found, and the action does not run
        $this->assertActionRefused($response);
    }

    #[Test]
    public function when_a_member_holding_the_staff_role_but_not_on_the_staff_list_opens_the_console_then_nothing_is_found(): void
    {
        // Given a Contoso member holding the seeded staff role, while the staff list names a staff member, not them
        $member = $this->memberWithRole('platform_super_admin');
        $this->aPlatformAdmin();

        // When they open the staff console
        $response = $this->openTheConsoleAs($member);

        // Then the response is not found, a page that reveals no console
        $this->assertConsoleNotRevealed($response);
    }

    // Edge
    #[Test]
    public function when_staff_without_two_step_open_the_set_up_page_then_it_is_shown(): void
    {
        // Given a staff member signed in who has not set up two-step sign-in
        $platformAdmin = $this->aPlatformAdmin();

        // When they open the two-step set-up page
        $response = $this->openTheSetUpPageAs($platformAdmin);

        // Then the set-up page is shown
        $this->assertSetUpShown($response);
    }

    #[Test]
    public function when_a_staff_list_entry_is_in_capitals_then_that_staff_member_still_sees_the_dashboard(): void
    {
        // Given a staff member with two-step sign-in set up, whose staff-list entry is written in capitals
        $platformAdmin = $this->aPlatformAdminWithTwoStep();
        $this->allowlist([strtoupper($platformAdmin->getKey())]);

        // When they open the staff console
        $response = $this->openTheConsoleAs($platformAdmin);

        // Then they see the dashboard
        $this->assertDashboardShown($response);
    }

    // Happy
    #[Test]
    public function when_staff_open_the_console_then_they_see_the_dashboard(): void
    {
        // Given a staff member signed in with two-step sign-in set up, listed after another staff member
        $platformAdmin = $this->aPlatformAdminWithTwoStep();
        $this->allowlist([User::factory()->create()->getKey(), $platformAdmin->getKey()]);

        // When they open the staff console
        $response = $this->openTheConsoleAs($platformAdmin);

        // Then they see the dashboard
        $this->assertDashboardShown($response);
    }

    protected function assertSentToSignIn(TestResponse $response): void
    {
        $response->assertRedirect($this->consoleUrl('/login'));
        $this->assertGuest();
    }

    protected function assertConsoleNotRevealed(TestResponse $response): void
    {
        $response->assertNotFound();
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    protected function assertSentToSetUp(TestResponse $response, User $platformAdmin): void
    {
        $response->assertRedirect($this->consoleUrl('/multi-factor-authentication/set-up'));
        $this->assertAuthenticatedAs($platformAdmin);
    }

    protected function sendAConsoleActionToTheApiHost(): TestResponse
    {
        return $this->postJson(
            config('app.url').app('livewire')->getUpdateUri(),
            ['components' => []],
            ['X-Livewire' => 'true'],
        );
    }

    protected function assertNoConsoleOnTheApiHost(TestResponse $response): void
    {
        $this->assertResourceNotFound($response);
        $response->assertCookieMissing('XSRF-TOKEN');
    }

    protected function assertActionRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $response->assertJsonMissingPath('components');
    }

    protected function openTheSetUpPageAs(User $platformAdmin): TestResponse
    {
        $this->actingAs($platformAdmin);

        return $this->get($this->consoleUrl('/multi-factor-authentication/set-up'));
    }

    protected function assertSetUpShown(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertSee('Set up two-factor authentication');
    }

    protected function assertDashboardShown(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertSee('Dashboard');
        $response->assertSeeText('People in a company');
    }
}
