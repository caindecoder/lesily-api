<?php

namespace App\Billing\Invoices\Projectors;

use App\Billing\Invoices\Events\InvoicePaid;
use App\Billing\Invoices\Enums\InvoiceStatus;
use App\Billing\Invoices\Events\InvoiceVoided;
use App\Billing\Invoices\Events\InvoiceCreated;
use App\Billing\Invoices\Events\InvoiceRefunded;
use App\Billing\Invoices\Entities\InvoiceLineItem;
use App\Billing\Invoices\Events\InvoiceDisputeFiled;
use App\Billing\Invoices\Events\InvoicePaymentFailed;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use App\Billing\Invoices\Entities\Invoice as InvoiceReadModel;

/**
 * Mirrors the Invoice aggregate's lifecycle events into the `invoices` +
 * `invoice_line_items` read models (ERD-1-04). Line items are inserted with the
 * parent invoice on InvoiceCreated and never touched again (immutable per the
 * ERD deviation). Sole writer of both tables (conv-plan §2.15).
 */
class InvoiceProjector extends Projector
{
    public function onInvoiceCreated(InvoiceCreated $invoiceCreated): void
    {
        InvoiceReadModel::query()->create([
            'id' => $invoiceCreated->aggregateRootUuid(),
            'company_id' => $invoiceCreated->companyId,
            'subscription_id' => $invoiceCreated->subscriptionId,
            'invoice_number' => $invoiceCreated->invoiceNumber,
            'status' => InvoiceStatus::Pending,
            'source' => $invoiceCreated->source,
            'amount_cents' => $invoiceCreated->amountCents,
            'currency' => $invoiceCreated->currency,
            'due_date' => $invoiceCreated->dueDate,
            'issued_at' => $invoiceCreated->issuedAt,
            'recipient_name' => $invoiceCreated->recipientName,
            'recipient_email' => $invoiceCreated->recipientEmail,
            'recipient_billing_address' => $invoiceCreated->recipientBillingAddress,
            'created_by' => $invoiceCreated->createdBy,
        ]);

        foreach ($invoiceCreated->lineItems as $item) {
            $this->insertLineItem($invoiceCreated, $item);
        }
    }

    public function onInvoicePaid(InvoicePaid $invoicePaid): void
    {
        InvoiceReadModel::query()->findOrFail($invoicePaid->aggregateRootUuid())
            ->update([
                'status' => InvoiceStatus::Paid,
                'paid_at' => $invoicePaid->paidAt,
                'payhere_transaction_id' => $invoicePaid->payHereTransactionId,
            ]);
    }

    public function onInvoiceRefunded(InvoiceRefunded $invoiceRefunded): void
    {
        InvoiceReadModel::query()->findOrFail($invoiceRefunded->aggregateRootUuid())
            ->update([
                'status' => InvoiceStatus::Refunded,
                'refunded_at' => $invoiceRefunded->refundedAt,
                'refund_amount_cents' => $invoiceRefunded->refundAmountCents,
                'payhere_refund_transaction_id' => $invoiceRefunded->payHereRefundTransactionId,
                'refund_source' => $invoiceRefunded->source,
                'refund_reason' => $invoiceRefunded->reason,
            ]);
    }

    public function onInvoiceVoided(InvoiceVoided $invoiceVoided): void
    {
        InvoiceReadModel::query()->findOrFail($invoiceVoided->aggregateRootUuid())
            ->update([
                'status' => InvoiceStatus::Voided,
                'voided_at' => $invoiceVoided->voidedAt,
                'voided_by' => $invoiceVoided->voidedBy,
                'void_reason' => $invoiceVoided->reason,
                'void_source' => $invoiceVoided->source,
            ]);
    }

    public function onInvoiceDisputeFiled(InvoiceDisputeFiled $invoiceDisputeFiled): void
    {
        // Modifier — no state transition; dispute-resolution events clear the
        // flag in the dispute slice (s133 F8; UC-1-120 disputed filter + UC-1-121 F7 block).
        InvoiceReadModel::query()->findOrFail($invoiceDisputeFiled->aggregateRootUuid())
            ->update(['has_dispute' => true]);
    }

    public function onInvoicePaymentFailed(InvoicePaymentFailed $invoicePaymentFailed): void
    {
        $invoice = InvoiceReadModel::query()->findOrFail($invoicePaymentFailed->aggregateRootUuid());

        $invoice->update([
            'status' => InvoiceStatus::Failed,
            'failed_at' => $invoicePaymentFailed->failedAt,
            'failure_count' => $invoice->failure_count + 1,
            'last_failure_code' => $invoicePaymentFailed->failureCode,
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    protected function insertLineItem(InvoiceCreated $invoiceCreated, array $item): void
    {
        InvoiceLineItem::query()->create([
            'company_id' => $invoiceCreated->companyId,
            'invoice_id' => $invoiceCreated->aggregateRootUuid(),
            'description' => $item['description'],
            'quantity' => $item['quantity'],
            'unit_price_cents' => $item['unitPriceCents'],
            'amount_cents' => $item['amountCents'],
            'currency' => $invoiceCreated->currency,
            'line_type' => $item['lineType'],
            'reference_id' => $item['referenceId'] ?? null,
            'reference_type' => $item['referenceType'] ?? null,
            'period_start' => $item['periodStart'] ?? null,
            'period_end' => $item['periodEnd'] ?? null,
            'sort_order' => $item['sortOrder'],
        ]);
    }
}
