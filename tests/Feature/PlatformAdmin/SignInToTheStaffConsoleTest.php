<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use App\Foundation\Auth\IO\Filament\Pages\SignInToTheStaffConsole;

class SignInToTheStaffConsoleTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string STAFF_PASSWORD = 'correct-horse-staff';

    protected const array RECOVERY_CODES = ['recovery-code-one', 'recovery-code-two'];

    protected const string WRONG_CODE = '000000';

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep(self::RECOVERY_CODES);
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
    public function when_staff_sign_in_with_spaces_around_their_password_then_they_are_refused_and_stay_signed_out(): void
    {
        // Given a staff member with a known password

        // When they sign in to the console typing spaces around that password
        $testable = $this->signInToTheConsoleWith($this->withSpacesAround(self::STAFF_PASSWORD));

        // Then the password is checked as typed, so the sign-in page refuses them and they are not signed in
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

    #[Test]
    public function when_staff_enter_a_wrong_code_then_they_are_refused_and_stay_signed_out(): void
    {
        // Given a staff member past the password step

        // When they enter a wrong code
        $testable = $this->enterTheCode($this->signInToTheConsoleWith(self::STAFF_PASSWORD), self::WRONG_CODE);

        // Then the code is refused, and they are not signed in
        $this->assertCodeRefused($testable);
    }

    #[Test]
    public function when_staff_use_a_recovery_code_a_second_time_then_they_are_refused(): void
    {
        // Given a staff member who signed in once with a recovery code, then signed out
        $this->enterTheRecoveryCode($this->signInToTheConsoleWith(self::STAFF_PASSWORD), self::RECOVERY_CODES[0]);
        auth()->logout();

        // When they enter the same recovery code again
        $testable = $this->enterTheRecoveryCode($this->signInToTheConsoleWith(self::STAFF_PASSWORD), self::RECOVERY_CODES[0]);

        // Then the recovery code is refused, and they are not signed in
        $this->assertRecoveryCodeRefused($testable);
    }

    // Edge
    #[Test]
    public function when_staff_sign_in_with_a_recovery_code_then_they_are_signed_in_and_the_code_is_used_up(): void
    {
        // Given a staff member past the password step, holding two recovery codes

        // When they enter one of their recovery codes in place of a code
        $testable = $this->enterTheRecoveryCode($this->signInToTheConsoleWith(self::STAFF_PASSWORD), self::RECOVERY_CODES[0]);

        // Then they are signed in, and that recovery code is no longer stored
        $this->assertSignedInWithTheCodeUsedUp($testable);
    }

    #[Test]
    public function when_staff_ask_to_be_remembered_then_the_console_does_not_remember_them(): void
    {
        // Given a staff member never remembered on any browser, past the password step, who ticked to be remembered
        $this->platformAdmin->forceFill(['remember_token' => null])->save();
        $testable = $this->signInToTheConsoleAskingToBeRemembered();

        // When they enter their current code
        $testable = $this->enterTheCode($testable, $this->currentCodeFor($this->platformAdmin));

        // Then they are signed in for this session only, with no remembered-browser token issued
        $this->assertSignedInWithoutBeingRemembered($testable);
    }

    // Happy
    #[Test]
    public function when_staff_sign_in_with_their_password_and_current_code_then_they_are_taken_to_the_dashboard(): void
    {
        // Given a staff member with a known password and two-step sign-in set up

        // When they sign in to the console with that password and their current code
        $testable = $this->enterTheCode($this->signInToTheConsoleWith(self::STAFF_PASSWORD), $this->currentCodeFor($this->platformAdmin));

        // Then they are taken to the dashboard, signed in as themselves
        $this->assertSignedInToTheDashboard($testable);
    }

    protected function signInToTheConsoleWith(string $password): Testable
    {
        return Livewire::test(SignInToTheStaffConsole::class)
            ->fillForm(['email' => $this->platformAdmin->email, 'password' => $password])
            ->call('authenticate');
    }

    protected function assertSignInRefused(Testable $testable): void
    {
        $testable->assertHasErrors(['data.email' => 'These credentials do not match our records.']);
        $this->assertGuest();
    }

    protected function enterTheCode(Testable $testable, string $code): Testable
    {
        return $testable
            ->set('data.multiFactor.app.code', $code)
            ->call('authenticate');
    }

    protected function assertCodeRefused(Testable $testable): void
    {
        $testable->assertHasErrors(['data.multiFactor.app.code' => 'The code you entered is invalid.']);
        $this->assertGuest();
    }

    protected function enterTheRecoveryCode(Testable $testable, string $recoveryCode): Testable
    {
        return $testable
            ->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', $recoveryCode)
            ->call('authenticate');
    }

    protected function assertRecoveryCodeRefused(Testable $testable): void
    {
        $testable->assertHasErrors(['data.multiFactor.app.recoveryCode' => 'The recovery code you entered is invalid.']);
        $this->assertGuest();
    }

    protected function assertSignedInWithTheCodeUsedUp(Testable $testable): void
    {
        $testable->assertRedirect(Filament::getUrl());
        $this->assertAuthenticatedAs($this->platformAdmin);
        $this->assertSame([false], array_map(
            fn (string $hashedRecoveryCode): bool => Hash::check(self::RECOVERY_CODES[0], $hashedRecoveryCode),
            $this->platformAdmin->refresh()->getAppAuthenticationRecoveryCodes() ?? [],
        ));
    }

    protected function signInToTheConsoleAskingToBeRemembered(): Testable
    {
        return Livewire::test(SignInToTheStaffConsole::class)
            ->fillForm(['email' => $this->platformAdmin->email, 'password' => self::STAFF_PASSWORD])
            ->set('data.remember', true)
            ->call('authenticate');
    }

    protected function assertSignedInWithoutBeingRemembered(Testable $testable): void
    {
        $testable->assertRedirect(Filament::getUrl());
        $this->assertAuthenticatedAs($this->platformAdmin);
        $this->assertNull($this->platformAdmin->fresh()?->remember_token);
    }

    protected function assertSignedInToTheDashboard(Testable $testable): void
    {
        $testable->assertRedirect(Filament::getUrl());
        $this->assertAuthenticatedAs($this->platformAdmin);
    }
}
