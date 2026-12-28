<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnFoundationHttp\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\UseCaseOnFoundationHttp\Foundation\Http\Exceptions\RoleInsufficientException;

class IssueInvoiceInteractor
{
    public function handle(RoleInsufficientException $dependency): void {}
}
