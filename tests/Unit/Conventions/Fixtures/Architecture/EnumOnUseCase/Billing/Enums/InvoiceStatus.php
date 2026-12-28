<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EnumOnUseCase\Billing\Enums;

use Tests\Unit\Conventions\Fixtures\Architecture\EnumOnUseCase\Billing\UseCases\Interactors\IssueInvoiceInteractor;

enum InvoiceStatus: string
{
    case Issued = 'issued';

    public function issuedBy(): string
    {
        return IssueInvoiceInteractor::class;
    }
}
