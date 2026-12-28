<?php

namespace Tests\Feature\Foundation\AccessLog;

use Throwable;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Companies\Exceptions\CompanyAlreadyExistsException;
use App\Billing\Invoices\Exceptions\InvoiceNotPayableException;
use App\Billing\Invoices\Exceptions\InvoiceNotVoidableException;
use App\Billing\Invoices\Exceptions\InvoiceAlreadyIssuedException;
use App\Billing\Invoices\Exceptions\InvoiceNotRefundableException;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Foundation\Auth\Exceptions\UserAlreadyRegisteredException;
use App\Foundation\CountryConfig\Exceptions\CountrySourceException;
use App\Billing\Invoices\Exceptions\CorruptReceiptSnapshotException;
use App\Billing\Invoices\Exceptions\ReceiptRenderingFailedException;
use App\Compliance\Dsar\Exceptions\DsarExportArchiveFailedException;
use App\Foundation\Auth\Exceptions\GoogleSignInUnavailableException;
use App\Foundation\RolesPermissions\Exceptions\SeederSourceException;
use App\Billing\Invoices\Exceptions\InvoiceAmountNotPositiveException;
use App\Billing\Invoices\Exceptions\InvoiceDisputeNotAllowedException;
use App\Billing\Invoices\Exceptions\InvoiceLineItemsMismatchException;
use App\Compliance\Dsar\Exceptions\DsarReportRenderingFailedException;
use App\Foundation\AccessLog\Exceptions\AccessLogWriteFailedException;
use App\Companies\Memberships\Exceptions\MembershipContentionException;
use App\Foundation\Http\Exceptions\IdempotencyCacheUnavailableException;
use App\Billing\Invoices\Exceptions\InvoiceRefundAmountMismatchException;
use App\Billing\Invoices\Exceptions\InvoicePaymentAmountMismatchException;
use App\Compliance\Dsar\Entities\Exceptions\DsarExportFileMissingException;
use App\Compliance\Breach\Exceptions\BreachIncidentAlreadyRecordedException;
use App\Compliance\Breach\Exceptions\RegulatorAddressNotConfiguredException;
use App\Billing\Subscriptions\Exceptions\SubscriptionAlreadyStartedException;
use App\Companies\Memberships\Exceptions\InvitationAcceptContentionException;

class KeepRefusalsOutOfTheErrorLogTest extends FoundationTestCase
{
    protected const int APP_EXCEPTIONS_AT_LEAST = 80;

    protected const string LOCK_FIGHT = 'Two requests fought over one row.';

    protected const string SERVICE_DOWN = 'An outside service or setting is down.';

    protected const string SERVER_FAILURE = 'A server-side failure.';

    protected const string ACCESS_LOG_DOWN = 'The access log could not be written.';

    protected const string GUARD_BUG = "A record's own guard, reached only by a bug.";

    /** @var array<class-string<Throwable>, string> */
    protected const array KEPT_IN_THE_ERROR_LOG = [
        InvitationAcceptContentionException::class => self::LOCK_FIGHT,
        MembershipContentionException::class => self::LOCK_FIGHT,
        OwnershipTransferContentionException::class => self::LOCK_FIGHT,
        GoogleSignInUnavailableException::class => self::SERVICE_DOWN,
        IdempotencyCacheUnavailableException::class => self::SERVICE_DOWN,
        ReceiptRenderingFailedException::class => self::SERVICE_DOWN,
        RegulatorAddressNotConfiguredException::class => self::SERVICE_DOWN,
        CorruptReceiptSnapshotException::class => self::SERVER_FAILURE,
        CountrySourceException::class => self::SERVER_FAILURE,
        DsarExportArchiveFailedException::class => self::SERVER_FAILURE,
        DsarExportFileMissingException::class => self::SERVER_FAILURE,
        DsarReportRenderingFailedException::class => self::SERVER_FAILURE,
        SeederSourceException::class => self::SERVER_FAILURE,
        AccessLogWriteFailedException::class => self::ACCESS_LOG_DOWN,
        InvoiceAlreadyIssuedException::class => self::GUARD_BUG,
        InvoiceAmountNotPositiveException::class => self::GUARD_BUG,
        InvoiceDisputeNotAllowedException::class => self::GUARD_BUG,
        InvoiceLineItemsMismatchException::class => self::GUARD_BUG,
        InvoiceNotPayableException::class => self::GUARD_BUG,
        InvoiceNotRefundableException::class => self::GUARD_BUG,
        InvoiceNotVoidableException::class => self::GUARD_BUG,
        InvoicePaymentAmountMismatchException::class => self::GUARD_BUG,
        InvoiceRefundAmountMismatchException::class => self::GUARD_BUG,
        BreachIncidentAlreadyRecordedException::class => self::GUARD_BUG,
        CompanyAlreadyExistsException::class => self::GUARD_BUG,
        SubscriptionAlreadyStartedException::class => self::GUARD_BUG,
        UserAlreadyRegisteredException::class => self::GUARD_BUG,
    ];

    // Edge
    #[Test]
    public function when_a_failure_from_outside_the_app_is_raised_then_it_is_still_reported(): void
    {
        // Given reports are captured
        Exceptions::fake();
        $runtimeException = new RuntimeException('Induced failure.');

        // When the failure is reported
        report($runtimeException);

        // Then it reaches the error log
        Exceptions::assertReported(RuntimeException::class);
    }

    // Happy
    #[Test]
    public function when_the_app_exceptions_are_walked_then_only_the_ones_kept_on_purpose_reach_the_error_log(): void
    {
        // Given every exception class under app/**/Exceptions
        // When the handler is asked whether it would report each one
        $walk = $this->walkAppExceptions();

        // Then only the classes kept on purpose would be reported
        $this->assertOnlyKeptOnesReported($walk);
    }

    /** @return array{walked: int, reported: list<string>} */
    protected function walkAppExceptions(): array
    {
        $exceptionHandler = $this->app->make(ExceptionHandler::class);
        $walked = 0;
        $reported = [];

        foreach (Finder::create()->files()->in(app_path())->path('#(^|/)Exceptions/#')->name('*.php') as $splFileInfo) {
            $class = 'App\\'.strtr(substr($splFileInfo->getRelativePathname(), 0, -4), '/', '\\');

            if (! class_exists($class)) {
                continue;
            }

            $reflectionClass = new ReflectionClass($class);

            if ($reflectionClass->isAbstract() || ! $reflectionClass->implementsInterface(Throwable::class)) {
                continue;
            }

            $walked++;
            $exception = $reflectionClass->newInstanceWithoutConstructor();

            if ($exception instanceof Throwable && $exceptionHandler->shouldReport($exception)) {
                $reported[] = $reflectionClass->getName();
            }
        }

        return ['walked' => $walked, 'reported' => $reported];
    }

    /** @param  array{walked: int, reported: list<string>}  $walk */
    protected function assertOnlyKeptOnesReported(array $walk): void
    {
        $kept = array_keys(self::KEPT_IN_THE_ERROR_LOG);
        sort($kept);
        $reported = $walk['reported'];
        sort($reported);

        $this->assertGreaterThanOrEqual(self::APP_EXCEPTIONS_AT_LEAST, $walk['walked']);
        $this->assertSame($kept, $reported);
    }
}
