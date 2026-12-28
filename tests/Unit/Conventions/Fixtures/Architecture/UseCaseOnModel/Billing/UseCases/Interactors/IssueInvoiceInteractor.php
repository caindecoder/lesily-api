<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnModel\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnModel\Models\Invoice;

class IssueInvoiceInteractor
{
    public function handle(Invoice $invoice): void {}
}
