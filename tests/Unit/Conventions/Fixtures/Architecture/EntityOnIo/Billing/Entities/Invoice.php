<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EntityOnIo\Billing\Entities;

use Tests\Unit\Conventions\Fixtures\Architecture\EntityOnIo\Billing\IO\Http\Controllers\InvoicesController;

class Invoice
{
    public function handle(InvoicesController $dependency): void {}
}
