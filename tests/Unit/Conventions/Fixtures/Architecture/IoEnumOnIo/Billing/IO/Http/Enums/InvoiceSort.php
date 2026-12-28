<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\IoEnumOnIo\Billing\IO\Http\Enums;

use Tests\Unit\Conventions\Fixtures\Architecture\IoEnumOnIo\Billing\IO\Http\Controllers\InvoicesController;

enum InvoiceSort: string
{
    case Newest = 'newest';

    public function controller(): string
    {
        return InvoicesController::class;
    }
}
