<?php

namespace Tests\Feature\Billing\StaffConsole;

use Throwable;
use Illuminate\Support\Str;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use App\Billing\Invoices\Entities\Invoice;
use App\Billing\Invoices\Enums\InvoiceStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Billing\Invoices\UseCases\Commands\ReviewInvoiceAsAdminCommand;
use App\Billing\Invoices\UseCases\Interactors\ReviewInvoiceAsAdminInteractor;

class ReviewInvoiceAsAdminTest extends BillingStaffConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    public function when_the_invoice_is_unknown_then_it_is_refused_and_no_review_is_recorded(): void
    {
        // Given an invoice id no invoice has
        $unknownInvoiceId = (string) Str::uuid();

        // When staff review it
        try {
            $this->reviewInvoice($unknownInvoiceId);
            $this->fail('An unknown invoice was reviewed.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then the invoice is not found, and nothing is recorded beyond what Contoso's creation wrote
            $this->assertRefusedAsUnknownInvoice($modelNotFoundException);
        }
    }

    // Edge
    #[Test]
    public function when_staff_also_belong_to_another_company_then_this_companys_invoice_is_still_reviewed(): void
    {
        // Given staff who own another company, and a paid invoice of Contoso's
        $otherCompany = Company::factory()->create();
        $this->attachMember($otherCompany, $this->platformAdmin, $this->seededRole('owner'));
        $invoice = $this->aPaidInvoiceFor($this->company, $this->subscriptionOf($this->company));

        // When staff review Contoso's invoice
        $reviewedInvoice = $this->reviewInvoiceExpectingNoRefusal($invoice->getKey());

        // Then Contoso's invoice is returned and the review is recorded in Contoso's trail
        $this->assertTrue($reviewedInvoice->is($invoice));
        $this->assertReviewRecorded($invoice);
    }

    #[Test]
    #[DataProvider('provideNonPaidStates')]
    public function when_the_invoice_is_not_paid_then_staff_still_review_it(string $state, InvoiceStatus $invoiceStatus): void
    {
        // Given a Contoso invoice in a state that is not paid
        $invoice = $this->anInvoiceInState($state, $this->subscriptionOf($this->company));

        // When staff review it
        $reviewedInvoice = $this->reviewInvoiceExpectingNoRefusal($invoice->getKey());

        // Then the invoice is returned in its stored status and the review is recorded
        $this->assertSame($invoiceStatus, $reviewedInvoice->status);
        $this->assertReviewRecorded($invoice);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_review_keeps_them_cut_to_size(): void
    {
        // Given a paid invoice of Contoso's
        $invoice = $this->aPaidInvoiceFor($this->company, $this->subscriptionOf($this->company));

        // When staff review it from a browser whose name and request id are 300 characters long
        $this->reviewInvoice($invoice->getKey(), new RequestOrigin(self::ORIGIN_IP, str_repeat('a', 300), str_repeat('b', 300)));

        // Then the review keeps the first 255 characters of each
        $this->assertReviewKeptCutToSize();
    }

    // Happy
    #[Test]
    public function when_staff_review_an_invoice_then_it_is_returned_and_the_review_is_recorded(): void
    {
        // Given a paid invoice of Contoso's, as stored, and the events stored so far
        $invoice = $this->aPaidInvoiceFor($this->company, $this->subscriptionOf($this->company));
        $invoiceBefore = $invoice->refresh()->getAttributes();
        $storedEventsBefore = LesilyStoredEvent::query()->count();

        // When staff review it
        $reviewedInvoice = $this->reviewInvoice($invoice->getKey());

        // Then the invoice is returned, the review is recorded, and nothing else changed
        $this->assertTrue($reviewedInvoice->is($invoice));
        $this->assertReviewRecorded($invoice);
        $this->assertInvoiceAndEventsUnchanged($invoiceBefore, $storedEventsBefore);
    }

    protected function reviewInvoice(string $invoiceId, ?RequestOrigin $requestOrigin = null): Invoice
    {
        return app(ReviewInvoiceAsAdminInteractor::class)->execute(
            ReviewInvoiceAsAdminCommand::validateAndCreate(['invoice' => $invoiceId]),
            $this->platformAdmin,
            $requestOrigin ?? new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }

    protected function assertRefusedAsUnknownInvoice(ModelNotFoundException $modelNotFoundException): void
    {
        $this->assertSame(Invoice::class, $modelNotFoundException->getModel());
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    protected function reviewInvoiceExpectingNoRefusal(string $invoiceId): Invoice
    {
        try {
            return $this->reviewInvoice($invoiceId);
        } catch (Throwable $throwable) {
            $this->fail('The review was refused: '.$throwable->getMessage());
        }
    }

    /**
     * @return array<string, array{string, InvoiceStatus}>
     */
    public static function provideNonPaidStates(): array
    {
        return [
            'voided' => ['voided', InvoiceStatus::Voided],
            'failed' => ['failed', InvoiceStatus::Failed],
            'disputed (pending + open dispute)' => ['disputed', InvoiceStatus::Pending],
        ];
    }

    protected function assertReviewKeptCutToSize(): void
    {
        $auditEntry = AuditEntry::query()->where('action', AuditAction::AdminReviewed)->sole();
        $this->assertSame([str_repeat('a', 255), str_repeat('b', 255)], [$auditEntry->user_agent, $auditEntry->request_id]);
    }

    /**
     * @param  array<string, mixed>  $invoiceBefore
     */
    protected function assertInvoiceAndEventsUnchanged(array $invoiceBefore, int $storedEventsBefore): void
    {
        $this->assertSame($invoiceBefore, Invoice::query()->whereKey($invoiceBefore['id'])->sole()->getAttributes());
        $this->assertSame($storedEventsBefore, LesilyStoredEvent::query()->count());
    }
}
