<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\IoOnEntity\Billing\IO\Http\Controllers;

use Tests\Unit\Conventions\Fixtures\Architecture\IoOnEntity\Billing\Entities\Invoice;

class InvoicesController
{
    public function handle(Invoice $dependency): void {}
}
