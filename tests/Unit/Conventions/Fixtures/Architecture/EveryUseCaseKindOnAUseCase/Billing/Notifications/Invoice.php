<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EveryUseCaseKindOnAUseCase\Billing\Notifications;

use Tests\Unit\Conventions\Fixtures\Architecture\EveryUseCaseKindOnAUseCase\Billing\UseCases\Interactors\IssueInvoiceInteractor;

class Invoice
{
    public function handle(IssueInvoiceInteractor $issueInvoiceInteractor): void {}
}
