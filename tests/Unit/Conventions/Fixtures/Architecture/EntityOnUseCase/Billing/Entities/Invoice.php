<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EntityOnUseCase\Billing\Entities;

use Tests\Unit\Conventions\Fixtures\Architecture\EntityOnUseCase\Billing\UseCases\Interactors\IssueInvoiceInteractor;

class Invoice
{
    public function handle(IssueInvoiceInteractor $dependency): void {}
}
