<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NamedInAnInstanceofCheck\Billing\UseCases\Interactors;

use Tests\Unit\Conventions\Fixtures\Architecture\NamedInAnInstanceofCheck\Billing\IO\Http\Resources\InvoiceResource;

class IssueInvoiceInteractor
{
    public function shown(object $candidate): bool
    {
        return $candidate instanceof InvoiceResource;
    }
}
