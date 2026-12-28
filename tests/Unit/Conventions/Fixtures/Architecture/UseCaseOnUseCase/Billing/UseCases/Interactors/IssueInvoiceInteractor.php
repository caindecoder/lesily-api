<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnUseCase\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnUseCase\Billing\Aggregates\Invoice;

class IssueInvoiceInteractor
{
    public function handle(Invoice $dependency): void {}
}
