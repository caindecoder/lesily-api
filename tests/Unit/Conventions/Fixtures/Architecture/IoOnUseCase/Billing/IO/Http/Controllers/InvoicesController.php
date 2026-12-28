<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\IoOnUseCase\Billing\IO\Http\Controllers;

use Tests\Unit\Conventions\Fixtures\Architecture\IoOnUseCase\Billing\UseCases\Interactors\IssueInvoiceInteractor;

class InvoicesController
{
    public function handle(IssueInvoiceInteractor $dependency): void {}
}
