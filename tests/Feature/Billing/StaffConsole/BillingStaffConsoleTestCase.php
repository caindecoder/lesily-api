<?php

namespace Tests\Feature\Billing\StaffConsole;

use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Tests\Feature\PlatformAdmin\PlatformAdminTestCase;
use App\Billing\Invoices\Entities\Invoice as InvoiceReadModel;

abstract class BillingStaffConsoleTestCase extends PlatformAdminTestCase
{
    protected const string OLDEST_ON = '2026-09-01 09:00:00';

    protected const string MIDDLE_ON = '2026-10-01 09:00:00';

    protected const string NEWEST_ON = '2026-11-01 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    protected function anInvoiceIssuedOn(string $issuedOn, string $invoiceNumber, int $amountCents): InvoiceReadModel
    {
        $this->travelTo($issuedOn);
        $invoice = $this->anIssuedInvoiceFor($this->company, $this->subscriptionOf($this->company), $this->invoiceOf($invoiceNumber, $amountCents));
        $this->travelBack();

        return $invoice;
    }

    protected function aFullPageOfInvoicesIssuedOn(string $issuedOn): void
    {
        foreach (range(1, 15) as $sequence) {
            $this->anInvoiceIssuedOn($issuedOn, sprintf('INV-2026-%06d', 200 + $sequence), 60000);
        }
    }

    protected function aPaidInvoiceIssuedOn(string $issuedOn, string $invoiceNumber, int $amountCents): InvoiceReadModel
    {
        $this->travelTo($issuedOn);
        $invoice = $this->aPaidInvoiceFor($this->company, $this->subscriptionOf($this->company), $this->invoiceOf($invoiceNumber, $amountCents));
        $this->travelBack();

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    protected function invoiceOf(string $invoiceNumber, int $amountCents): array
    {
        return [
            'invoiceNumber' => $invoiceNumber,
            'amountCents' => $amountCents,
            'lineItems' => [[
                'description' => 'Pro Plan — Monthly',
                'quantity' => 1,
                'unitPriceCents' => $amountCents,
                'amountCents' => $amountCents,
                'lineType' => 'plan_subscription',
                'sortOrder' => 0,
            ]],
        ];
    }

    protected function assertReviewRecorded(InvoiceReadModel $invoice): void
    {
        $this->assertReadRecorded(AuditAction::AdminReviewed, AuditSubjectType::Invoice, $invoice);
        $this->assertDatabaseHas('audit_trail', [
            'action' => 'admin_reviewed',
            'event_class' => 'AdminInvoiceReviewed',
            'description' => "Platform admin reviewed invoice {$invoice->invoice_number}.",
            'subject_label' => $invoice->invoice_number,
            'actor_label' => $this->platformAdmin->name,
            'stored_event_id' => null,
            'metadata' => null,
        ]);
    }
}
