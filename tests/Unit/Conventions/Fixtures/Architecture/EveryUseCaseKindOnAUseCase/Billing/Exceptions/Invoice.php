<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EveryUseCaseKindOnAUseCase\Billing\Exceptions;

use Tests\Unit\Conventions\Fixtures\Architecture\EveryUseCaseKindOnAUseCase\Billing\UseCases\Interactors\IssueInvoiceInteractor;

class Invoice
{
    public function handle(IssueInvoiceInteractor $issueInvoiceInteractor): void {}
}
