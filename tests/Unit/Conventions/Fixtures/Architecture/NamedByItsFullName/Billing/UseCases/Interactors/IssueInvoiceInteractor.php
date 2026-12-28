<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedByItsFullName\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedByItsFullName\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function handle(InvoiceResource $invoiceResource): void {}
}
