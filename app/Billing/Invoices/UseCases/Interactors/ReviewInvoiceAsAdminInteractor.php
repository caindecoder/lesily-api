<?php

namespace App\Billing\Invoices\UseCases\Interactors;

use App\Models\User;
use App\Billing\Invoices\Entities\Invoice;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Billing\Invoices\UseCases\Repositories\InvoiceRepositoryInterface;

/**
 * The platform-admin cross-tenant invoice review (UC-1-122) — the thin use
 * case behind PlatformAdminInvoicesController@show: the deliberately unscoped
 * find, then the ONE append-only audit_trail row recording the read.
 *
 * Deliberate, bounded CQS exception (E04 §9 — a query performing a write):
 * the audit insert is an orthogonal access-log observation, not part of the
 * return contract; it is append-only (repeat calls surprise nobody) and fires
 * ONLY on the success path — the not-found throw happens first, so no row is
 * ever written for a read that did not happen (UC-1-122 error-flow 3a).
 */
class ReviewInvoiceAsAdminInteractor
{
    public function __construct(private readonly InvoiceRepositoryInterface $invoiceRepository) {}

    public function execute(string $invoiceId, User $platformAdmin, RequestOrigin $requestOrigin): Invoice
    {
        $invoice = $this->invoiceRepository->findById($invoiceId);

        if ($invoice === null) {
            throw new ModelNotFoundException;
        }

        $this->recordAdminReview($invoice, $platformAdmin, $requestOrigin);

        return $invoice;
    }

    /**
     * The cd-audit-trail Direct-write shape: stored_event_id NULL (a read
     * emits no domain event — B3), severity riding the DB default 'info'.
     * Immutable by convention — no update/delete path exists.
     */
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
            'recorded_at' => now(),
        ]);
    }
}
