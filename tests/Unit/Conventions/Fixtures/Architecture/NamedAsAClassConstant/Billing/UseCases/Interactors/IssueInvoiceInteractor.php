<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedAsAClassConstant\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedAsAClassConstant\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function shown(): string
    {
        return InvoiceResource::class;
    }
}
