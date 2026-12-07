<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;

class SignInToTheStaffConsoleTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string STAFF_PASSWORD = 'correct-horse-staff';

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        $this->platformAdmin = $this->aPlatformAdmin();
        $this->platformAdmin->update(['password' => self::STAFF_PASSWORD]);
    }

    // Sad
    #[Test]
    public function when_staff_sign_in_with_a_wrong_password_then_they_are_refused_and_stay_signed_out(): void
    {
        // Given a staff member with a known password

        // When they sign in to the console with a wrong password
        $testable = $this->signInToTheConsoleWith('wrong-password');

        // Then the sign-in page refuses them, and they are not signed in
        $this->assertSignInRefused($testable);
    }

    #[Test]
    public function when_a_person_not_on_the_staff_list_signs_in_with_their_password_then_they_are_refused_and_stay_signed_out(): void
    {
        // Given the person's password is right, but the staff list names someone else
        $this->aPlatformAdmin();

        // When they sign in to the console with their password
        $testable = $this->signInToTheConsoleWith(self::STAFF_PASSWORD);

        // Then the sign-in page refuses them, and they are not signed in
        $this->assertSignInRefused($testable);
    }

    // Happy
    #[Test]
    public function when_staff_sign_in_with_their_password_then_they_are_taken_to_the_dashboard(): void
    {
        // Given a staff member with a known password

        // When they sign in to the console with that password
        $testable = $this->signInToTheConsoleWith(self::STAFF_PASSWORD);

        // Then they are taken to the dashboard, signed in as themselves
        $this->assertSignedInToTheDashboard($testable);
    }

    protected function signInToTheConsoleWith(string $password): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm(['email' => $this->platformAdmin->email, 'password' => $password])
            ->call('authenticate');
    }

    protected function assertSignInRefused(Testable $testable): void
    {
        $testable->assertHasErrors(['data.email' => 'These credentials do not match our records.']);
        $this->assertGuest();
    }

    protected function assertSignedInToTheDashboard(Testable $testable): void
    {
        $testable->assertRedirect(Filament::getUrl());
        $this->assertAuthenticatedAs($this->platformAdmin);
    }
}
