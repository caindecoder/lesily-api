<?php

namespace App\Billing\Invoices\UseCases\Interactors;

use App\Models\User;
use App\Billing\Invoices\Entities\Invoice;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Billing\Invoices\UseCases\Commands\ReviewInvoiceAsAdminCommand;

/**
 * A read that also writes: each staff review of an invoice leaves one audit row.
 */
class ReviewInvoiceAsAdminInteractor
{
    public function execute(ReviewInvoiceAsAdminCommand $reviewInvoiceAsAdminCommand, User $platformAdmin, RequestOrigin $requestOrigin): Invoice
    {
        $invoice = $reviewInvoiceAsAdminCommand->invoice;

        $this->recordAdminReview($invoice, $platformAdmin, $requestOrigin);

        return $invoice;
    }

    protected function recordAdminReview(Invoice $invoice, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $invoice->company_id,
            'stored_event_id' => null,
            'event_class' => 'AdminInvoiceReviewed',
            'subject_type' => AuditSubjectType::Invoice,
            'subject_id' => $invoice->getKey(),
            'subject_label' => $invoice->invoice_number,
            'action' => AuditAction::AdminReviewed,
            'description' => "Platform admin reviewed invoice {$invoice->invoice_number}.",
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->boundedUserAgent(),
            'request_id' => $requestOrigin->boundedRequestId(),
            'metadata' => null,
            'severity' => 'info',
            'recorded_at' => now(),
        ]);
    }
}
