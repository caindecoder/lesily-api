<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ActionOnIo\Billing\Actions;

use Tests\Unit\Conventions\Fixtures\Architecture\ActionOnIo\Billing\IO\Http\Resources\InvoiceResource;

class CheckInvoices
{
    public function handle(InvoiceResource $dependency): void {}
}
