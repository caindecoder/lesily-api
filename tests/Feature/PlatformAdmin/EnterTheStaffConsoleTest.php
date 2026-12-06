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

    protected function openTheConsoleAs(?User $user): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->get($this->consoleUrl('/'));
    }

    protected function consoleUrl(string $path): string
    {
        return 'http://'.config('platform.panel_domain').$path;
    }

    protected function assertSentToSignIn(TestResponse $response): void
    {
        $response->assertRedirect($this->consoleUrl('/login'));
        $this->assertGuest();
    }
}
