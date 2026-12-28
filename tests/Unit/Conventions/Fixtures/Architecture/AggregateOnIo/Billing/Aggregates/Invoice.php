<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\AggregateOnIo\Billing\Aggregates;

use Tests\Unit\Conventions\Fixtures\Architecture\AggregateOnIo\Billing\IO\Http\Resources\InvoiceResource;

class Invoice
{
    public function handle(InvoiceResource $dependency): void {}
}
