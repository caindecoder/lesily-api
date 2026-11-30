<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Billing\Invoices\Aggregates\Invoice;
use App\Billing\Invoices\Events\InvoiceVoided;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Billing\Invoices\Exceptions\InvoiceNotVoidableException;

/**
 * Voiding an unpaid invoice at the domain seam — SM-1-04 T7 (Pending → Voided)
 * and T8 (Failed → Voided) plus the no-charge-collected guard.
 *
 * Domain-seam test class (conv-plan §2.14 Rule C): the Invoice aggregate ships
 * caller-less at HTTP by declared design (slice-#10 B4 — the admin/dispute
 * producers land with later slices), so these guards are provable only at this
 * seam; the walks protect the future producers and replay integrity.
 */
class VoidInvoiceTest extends BillingTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test, DataProvider('provideNonVoidableStates')]
    public function when_a_paid_or_terminal_invoice_is_voided_then_the_void_is_rejected(
        string $state,
        int $storedEventCount,
    ): void {
        // Given an invoice in a state that cannot be voided
        $subscription = $this->subscriptionOf($this->company);
        $invoice = $this->anInvoiceInState($state, $subscription);

        // When an admin voids it
        try {
            Invoice::retrieve($invoice->getKey())
                ->void($this->voidInvoiceCommand($invoice))
                ->persist();

            $this->fail('Expected InvoiceNotVoidableException was not thrown.');
        } catch (InvoiceNotVoidableException $invoiceNotVoidableException) {
            // Then the void is rejected naming the blocking state and no new event is stored
            $this->assertStringContainsString("while {$state}", $invoiceNotVoidableException->getMessage());
            $this->assertNoNewInvoiceEvents($invoice->getKey(), $storedEventCount);
        }
    }

    // Edge
    #[Test]
    public function when_a_failed_invoice_is_voided_then_the_invoice_is_voided(): void
    {
        // Given an invoice in dunning whose dispute resolved before any successful retry
        $subscription = $this->subscriptionOf($this->company);
        $invoice = $this->aFailedInvoiceFor($this->company, $subscription);

        // When it is voided pre-payment
        Invoice::retrieve($invoice->getKey())
            ->void($this->voidInvoiceCommand($invoice, [
                'source' => 'dispute-pre-payment',
                'reason' => 'Dispute resolved - invoice should not have been issued.',
            ]))
            ->persist();

        // Then the void event is stored and the dunning invoice is terminally voided
        $this->assertInvoiceEventRecorded(InvoiceVoided::class, $invoice->getKey(), [
            'source' => 'dispute-pre-payment',
        ]);
        $this->assertInvoiceRowState($invoice->getKey(), [
            'status' => 'voided',
            'void_source' => 'dispute-pre-payment',
            'failure_count' => 1,
        ]);
    }

    // Happy
    #[Test]
    public function when_a_pending_invoice_is_voided_then_the_invoice_is_voided(): void
    {
        // Given a pending invoice and the admin correcting it
        $subscription = $this->subscriptionOf($this->company);
        $invoice = $this->anIssuedInvoiceFor($this->company, $subscription);
        $platformAdmin = User::factory()->create();

        // When the admin voids it as issued-in-error
        Invoice::retrieve($invoice->getKey())
            ->void($this->voidInvoiceCommand($invoice, ['voidedBy' => $platformAdmin]))
            ->persist();

        // Then the void event is stored and the row reflects the terminal void
        $this->assertInvoiceEventRecorded(InvoiceVoided::class, $invoice->getKey(), [
            'voidedBy' => $platformAdmin->getKey(),
            'source' => 'admin-correction',
        ]);
        $this->assertInvoiceRowState($invoice->getKey(), [
            'status' => 'voided',
            'voided_by' => $platformAdmin->getKey(),
            'void_reason' => 'Issued in error - admin correction.',
            'void_source' => 'admin-correction',
        ]);
        $this->assertNotNull($invoice->fresh()?->voided_at);
    }

    /**
     * States that must reject a void, with the number of stored events their
     * fixture arrangement leaves on the stream.
     *
     * @return array<string, array{string, int}>
     */
    public static function provideNonVoidableStates(): array
    {
        return [
            'paid' => ['paid', 2],
            'refunded' => ['refunded', 3],
            'voided' => ['voided', 2],
        ];
    }
}
