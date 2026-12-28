<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnEntity\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnEntity\Billing\Entities\Invoice;

class IssueInvoiceInteractor
{
    public function handle(Invoice $dependency): void {}
}
