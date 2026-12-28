<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EventOnUseCase\Billing\Events;

use Tests\Unit\Conventions\Fixtures\Architecture\EventOnUseCase\Billing\UseCases\Interactors\IssueInvoiceInteractor;

class InvoiceIssued
{
    public function handle(IssueInvoiceInteractor $dependency): void {}
}
