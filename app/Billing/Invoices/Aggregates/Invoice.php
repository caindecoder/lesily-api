<?php

namespace App\Billing\Invoices\Aggregates;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use App\Billing\Invoices\Events\InvoicePaid;
use App\Foundation\EventStore\AggregateRoot;
use App\Billing\Invoices\Enums\InvoiceStatus;
use App\Billing\Invoices\Events\InvoiceVoided;
use App\Billing\Invoices\Events\InvoiceCreated;
use App\Billing\Invoices\Events\InvoiceRefunded;
use App\Billing\Invoices\Events\InvoiceDisputeFiled;
use App\Billing\Invoices\Events\InvoicePaymentFailed;
use App\Billing\Invoices\UseCases\Commands\VoidInvoiceCommand;
use App\Billing\Invoices\Exceptions\InvoiceNotPayableException;
use App\Billing\Invoices\UseCases\Commands\IssueInvoiceCommand;
use App\Billing\Invoices\Exceptions\InvoiceNotVoidableException;
use App\Billing\Invoices\UseCases\Commands\RefundInvoiceCommand;
use App\Billing\Invoices\Exceptions\InvoiceAlreadyIssuedException;
use App\Billing\Invoices\Exceptions\InvoiceNotRefundableException;
use App\Billing\Invoices\UseCases\Commands\FileInvoiceDisputeCommand;
use App\Billing\Invoices\Exceptions\InvoiceAmountNotPositiveException;
use App\Billing\Invoices\Exceptions\InvoiceDisputeNotAllowedException;
use App\Billing\Invoices\Exceptions\InvoiceLineItemsMismatchException;
use App\Billing\Invoices\UseCases\Commands\RecordPaymentFailedCommand;
use App\Billing\Invoices\Exceptions\InvoiceRefundAmountMismatchException;
use App\Billing\Invoices\UseCases\Commands\RecordPaymentSucceededCommand;
use App\Billing\Invoices\Exceptions\InvoicePaymentAmountMismatchException;

class Invoice extends AggregateRoot
{
    protected ?InvoiceStatus $invoiceStatus = null;

    /** @var array<int, string> */
    protected array $seenPayHereEventIds = [];

    protected int $amountCents = 0;

    protected bool $hasOpenDispute = false;

    public function issue(IssueInvoiceCommand $issueInvoiceCommand): static
    {
        if ($this->invoiceStatus !== null) {
            throw InvoiceAlreadyIssuedException::withId($this->uuid());
        }

        // SM-1-04 T1: an invoice is only ever issued for a positive amount.
        if ($issueInvoiceCommand->amountCents < 1) {
            throw InvoiceAmountNotPositiveException::forInvoice($this->uuid(), $issueInvoiceCommand->amountCents);
        }

        $lineItemsTotalCents = collect($issueInvoiceCommand->lineItems)->sum('amountCents');
        if ($lineItemsTotalCents !== $issueInvoiceCommand->amountCents) {
            throw InvoiceLineItemsMismatchException::forInvoice($this->uuid(), $issueInvoiceCommand->amountCents, $lineItemsTotalCents);
        }

        return $this->forCompany($issueInvoiceCommand->company->getKey())
            ->recordThat(new InvoiceCreated(
                invoiceId: $this->uuid(),
                subscriptionId: $issueInvoiceCommand->subscription->getKey(),
                companyId: $issueInvoiceCommand->company->getKey(),
                invoiceNumber: $issueInvoiceCommand->invoiceNumber,
                amountCents: $issueInvoiceCommand->amountCents,
                currency: $issueInvoiceCommand->currency->value,
                lineItems: $issueInvoiceCommand->lineItems,
                dueDate: $issueInvoiceCommand->dueDate,
                issuedAt: CarbonImmutable::now(),
                source: $issueInvoiceCommand->source->value,
                recipientName: $issueInvoiceCommand->recipientName,
                recipientEmail: $issueInvoiceCommand->recipientEmail,
                recipientBillingAddress: $issueInvoiceCommand->recipientBillingAddress,
                createdBy: $issueInvoiceCommand->createdBy?->getKey(),
            ));
    }

    public function recordPaymentSucceeded(RecordPaymentSucceededCommand $recordPaymentSucceededCommand): static
    {
        // Webhook replay (tier-1 idempotency): a seen PayHere event id is
        // absorbed without recording — replays produce no state changes (SM-1-04 §6).
        if (in_array($recordPaymentSucceededCommand->payHereEventId, $this->seenPayHereEventIds, true)) {
            return $this;
        }

        if (! in_array($this->invoiceStatus, [InvoiceStatus::Pending, InvoiceStatus::Failed], true)) {
            throw InvoiceNotPayableException::forInvoice($this->uuid(), $this->invoiceStatus->value ?? 'unissued');
        }

        if ($recordPaymentSucceededCommand->amountCents !== $this->amountCents) {
            throw InvoicePaymentAmountMismatchException::forInvoice($this->uuid(), $this->amountCents, $recordPaymentSucceededCommand->amountCents);
        }

        return $this->recordThat(new InvoicePaid(
            invoiceId: $this->uuid(),
            paidAt: CarbonImmutable::now(),
            amountCents: $recordPaymentSucceededCommand->amountCents,
            payHereTransactionId: $recordPaymentSucceededCommand->payHereTransactionId,
            payHereEventId: $recordPaymentSucceededCommand->payHereEventId,
            source: $this->invoiceStatus === InvoiceStatus::Failed ? 'retry-recovery' : 'first-attempt',
        ));
    }

    public function recordPaymentFailed(RecordPaymentFailedCommand $recordPaymentFailedCommand): static
    {
        // Webhook replay (tier-1 idempotency): a seen PayHere event id is
        // absorbed without recording — replays produce no state changes (SM-1-04 §6).
        // Order matters: absorption precedes the status guard so a redelivered
        // failure on a since-recovered (paid) invoice stays a silent no-op.
        if (in_array($recordPaymentFailedCommand->payHereEventId, $this->seenPayHereEventIds, true)) {
            return $this;
        }

        if (! in_array($this->invoiceStatus, [InvoiceStatus::Pending, InvoiceStatus::Failed], true)) {
            throw InvoiceNotPayableException::forInvoice($this->uuid(), $this->invoiceStatus->value ?? 'unissued');
        }

        return $this->recordThat(new InvoicePaymentFailed(
            invoiceId: $this->uuid(),
            failedAt: CarbonImmutable::now(),
            amountCents: $this->amountCents,
            payHereEventId: $recordPaymentFailedCommand->payHereEventId,
            failureCode: $recordPaymentFailedCommand->failureCode,
            failureMessage: $recordPaymentFailedCommand->failureMessage,
            attemptNumber: $recordPaymentFailedCommand->attemptNumber,
        ));
    }

    public function refund(RefundInvoiceCommand $refundInvoiceCommand): static
    {
        if (! in_array($this->invoiceStatus, [InvoiceStatus::Paid, InvoiceStatus::Failed], true)) {
            throw InvoiceNotRefundableException::forInvoice($this->uuid(), $this->invoiceStatus->value ?? 'unissued');
        }

        // Chunk-1 MVP: full refunds only (SM-1-04 OQ#6 — partial refunds deferred).
        if ($refundInvoiceCommand->refundAmountCents !== $this->amountCents) {
            throw InvoiceRefundAmountMismatchException::forInvoice($this->uuid(), $this->amountCents, $refundInvoiceCommand->refundAmountCents);
        }

        return $this->recordThat(new InvoiceRefunded(
            invoiceId: $this->uuid(),
            refundedAt: CarbonImmutable::now(),
            refundAmountCents: $refundInvoiceCommand->refundAmountCents,
            payHereRefundTransactionId: $refundInvoiceCommand->payHereRefundTransactionId,
            source: $refundInvoiceCommand->source->value,
            reason: $refundInvoiceCommand->reason,
        ));
    }

    public function void(VoidInvoiceCommand $voidInvoiceCommand): static
    {
        if (! in_array($this->invoiceStatus, [InvoiceStatus::Pending, InvoiceStatus::Failed], true)) {
            throw InvoiceNotVoidableException::forInvoice($this->uuid(), $this->invoiceStatus->value ?? 'unissued');
        }

        return $this->recordThat(new InvoiceVoided(
            invoiceId: $this->uuid(),
            voidedAt: CarbonImmutable::now(),
            voidedBy: $voidInvoiceCommand->voidedBy->getKey(),
            reason: $voidInvoiceCommand->reason,
            source: $voidInvoiceCommand->source->value,
        ));
    }

    public function fileDispute(FileInvoiceDisputeCommand $fileInvoiceDisputeCommand): static
    {
        if ($this->hasOpenDispute) {
            throw InvoiceDisputeNotAllowedException::alreadyOpen($this->uuid());
        }

        // Disputes attach to pending, failed or paid invoices only (SM-1-04 §4 note).
        if (! in_array($this->invoiceStatus, [InvoiceStatus::Pending, InvoiceStatus::Failed, InvoiceStatus::Paid], true)) {
            throw InvoiceDisputeNotAllowedException::forStatus($this->uuid(), $this->invoiceStatus->value ?? 'unissued');
        }

        return $this->recordThat(new InvoiceDisputeFiled(
            invoiceId: $this->uuid(),
            disputeId: Str::uuid()->toString(),
            filedAt: CarbonImmutable::now(),
            reason: $fileInvoiceDisputeCommand->reason,
            filedBy: $fileInvoiceDisputeCommand->filedBy->getKey(),
        ));
    }

    protected function applyInvoiceCreated(InvoiceCreated $invoiceCreated): void
    {
        $this->invoiceStatus = InvoiceStatus::Pending;
        $this->amountCents = $invoiceCreated->amountCents;
    }

    protected function applyInvoicePaid(InvoicePaid $invoicePaid): void
    {
        $this->invoiceStatus = InvoiceStatus::Paid;
        $this->seenPayHereEventIds[] = $invoicePaid->payHereEventId;
    }

    protected function applyInvoicePaymentFailed(InvoicePaymentFailed $invoicePaymentFailed): void
    {
        $this->invoiceStatus = InvoiceStatus::Failed;
        $this->seenPayHereEventIds[] = $invoicePaymentFailed->payHereEventId;
    }

    protected function applyInvoiceRefunded(InvoiceRefunded $invoiceRefunded): void
    {
        $this->invoiceStatus = InvoiceStatus::Refunded;
    }

    protected function applyInvoiceVoided(InvoiceVoided $invoiceVoided): void
    {
        $this->invoiceStatus = InvoiceStatus::Voided;
    }

    protected function applyInvoiceDisputeFiled(InvoiceDisputeFiled $invoiceDisputeFiled): void
    {
        $this->hasOpenDispute = true;
    }
}
