<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedThroughAnAlias\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedThroughAnAlias\Billing\IO\Http\Resources\InvoiceResource as Shown;

class IssueInvoiceInteractor
{
    public function handle(Shown $shown): void {}
}
