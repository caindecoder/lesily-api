<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnIo\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnIo\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function handle(InvoiceResource $dependency): void {}
}
