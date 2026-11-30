<?php

namespace Tests\Feature\Foundation\AccessLog;

use Closure;
use Throwable;
use RuntimeException;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Companies\Exceptions\StaleOwnershipException;
use App\Foundation\Http\Exceptions\ConsentRequiredException;
use App\Foundation\Auth\Exceptions\EmailNotVerifiedException;
use App\Foundation\Http\Exceptions\RoleInsufficientException;
use App\Foundation\Auth\Exceptions\IncorrectPasswordException;
use App\Foundation\Auth\Exceptions\DeviceLimitReachedException;
use App\Foundation\Auth\Exceptions\GoogleTokenInvalidException;
use App\Foundation\Auth\Exceptions\InvalidCredentialsException;
use App\Foundation\Auth\Exceptions\GoogleEmailMismatchException;
use App\Foundation\Http\Exceptions\CompanyAccessDeniedException;
use App\Compliance\Dsar\Exceptions\DsarRequesterMismatchException;
use App\Foundation\Billing\Exceptions\FeatureUnavailableException;
use App\Foundation\Auth\Exceptions\LoginChallengeNotFoundException;
use App\Companies\Memberships\Exceptions\InviteEmailMismatchException;
use App\Foundation\Auth\Exceptions\GoogleAccountNotRegisteredException;
use App\Foundation\Auth\Exceptions\TwoFactorVerificationFailedException;
use App\Companies\Memberships\Exceptions\InvitationAllowanceExceededException;

class KeepRecordedRefusalsOutOfTheErrorLogTest extends FoundationTestCase
{
    // Edge
    /** @param  Closure(): Throwable  $failure */
    #[Test]
    #[DataProvider('provideExceptionsThatStayReported')]
    public function when_any_other_exception_is_raised_then_it_is_still_reported(Closure $failure): void
    {
        // Given reports are captured
        Exceptions::fake();
        $throwable = $failure();

        // When the exception is reported
        report($throwable);

        // Then it reaches the error log
        Exceptions::assertReported($throwable::class);
    }

    // Happy
    /** @param  Closure(): Throwable  $refusal */
    #[Test]
    #[DataProvider('provideRecordedRefusals')]
    public function when_a_recorded_refusal_is_raised_then_it_is_not_reported(Closure $refusal): void
    {
        // Given reports are captured
        Exceptions::fake();
        $throwable = $refusal();

        // When the refusal is reported
        report($throwable);

        // Then it never reaches the error log
        Exceptions::assertNotReported($throwable::class);
    }

    /** @return array<string, array{Closure(): Throwable}> */
    public static function provideExceptionsThatStayReported(): array
    {
        return [
            'a conflict the access log does not record' => [fn () => new StaleOwnershipException],
            'a server failure' => [fn () => new RuntimeException('Induced failure.')],
        ];
    }

    /** @return array<string, array{Closure(): Throwable}> */
    public static function provideRecordedRefusals(): array
    {
        return [
            'invalid credentials' => [fn () => new InvalidCredentialsException],
            'two-factor verification failed' => [fn () => new TwoFactorVerificationFailedException],
            'incorrect password' => [fn () => new IncorrectPasswordException],
            'device limit reached' => [fn () => new DeviceLimitReachedException],
            'company access denied' => [fn () => new CompanyAccessDeniedException],
            'consent required' => [fn () => new ConsentRequiredException],
            'feature unavailable' => [fn () => new FeatureUnavailableException('Pro', '/settings/billing/upgrade')],
            'role insufficient' => [fn () => new RoleInsufficientException('companies.update')],
            'invite email mismatch' => [fn () => new InviteEmailMismatchException],
            'DSAR requester mismatch' => [fn () => new DsarRequesterMismatchException],
            'login challenge not found' => [fn () => new LoginChallengeNotFoundException],
            'invitation allowance exceeded' => [fn () => new InvitationAllowanceExceededException(60)],
            'google token invalid' => [fn () => new GoogleTokenInvalidException],
            'google email mismatch' => [fn () => GoogleEmailMismatchException::notTheUsersEmail()],
            'google account not registered' => [fn () => new GoogleAccountNotRegisteredException('nimal@gmail.com', 'Nimal Silva')],
            'email not verified' => [fn () => new EmailNotVerifiedException],
        ];
    }
}
