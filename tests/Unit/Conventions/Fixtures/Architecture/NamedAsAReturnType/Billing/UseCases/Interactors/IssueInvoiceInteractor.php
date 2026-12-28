<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedAsAReturnType\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedAsAReturnType\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function shown(): ?InvoiceResource
    {
        return null;
    }
}
