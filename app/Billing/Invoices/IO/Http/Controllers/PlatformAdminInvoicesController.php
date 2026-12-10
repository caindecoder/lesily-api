<?php

namespace App\Billing\Invoices\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Billing\Invoices\IO\Http\Resources\InvoiceAdminResource;
use App\Billing\Invoices\UseCases\Commands\ReviewInvoiceAsAdminCommand;
use App\Billing\Invoices\UseCases\Interactors\ReviewInvoiceAsAdminInteractor;

/**
 * The platform-admin cross-tenant invoice read (UC-1-122) — behind
 * auth:sanctum + platform.admin (the staff list; 404 no-info-leak),
 * deliberately NO auth.company.
 */
class PlatformAdminInvoicesController
{
    public function show(string $invoiceId, Request $request, ReviewInvoiceAsAdminInteractor $reviewInvoiceAsAdminInteractor): InvoiceAdminResource
    {
        /** @var User $platformAdmin */
        $platformAdmin = $request->user();
        $reviewInvoiceAsAdminCommand = ReviewInvoiceAsAdminCommand::validateAndCreate(['invoice' => $invoiceId]);

        return new InvoiceAdminResource(
            $reviewInvoiceAsAdminInteractor->execute($reviewInvoiceAsAdminCommand, $platformAdmin, RequestOrigin::fromRequest($request))
        );
    }
}
