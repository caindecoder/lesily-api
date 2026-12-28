<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedInANew\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedInANew\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function shown(): object
    {
        return new InvoiceResource;
    }
}
