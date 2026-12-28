<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedInACatch\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedInACatch\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function shown(): void
    {
        try {
        } catch (InvoiceResource $invoiceResource) {
        }
    }
}
