<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EnumOnIo\Billing\Enums;

use Tests\Unit\Conventions\Fixtures\Architecture\EnumOnIo\Billing\IO\Http\Controllers\InvoicesController;

enum InvoiceStatus
{
    public function handle(InvoicesController $dependency): void {}
}
