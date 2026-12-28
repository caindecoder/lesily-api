<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\WiringOutsideTheLaw\Billing;

use Tests\Unit\Conventions\Fixtures\Architecture\WiringOutsideTheLaw\Billing\IO\Http\Resources\InvoiceResource;
use Tests\Unit\Conventions\Fixtures\Architecture\WiringOutsideTheLaw\Billing\UseCases\Interactors\IssueInvoiceInteractor;

class BillingFixtureServiceProvider
{
    public function register(IssueInvoiceInteractor $issueInvoiceInteractor, InvoiceResource $invoiceResource): void {}
}
