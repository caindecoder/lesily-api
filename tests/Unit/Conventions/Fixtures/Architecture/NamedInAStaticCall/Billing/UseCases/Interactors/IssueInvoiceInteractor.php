<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedInAStaticCall\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedInAStaticCall\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function shown(): mixed
    {
        return InvoiceResource::collection([]);
    }
}
