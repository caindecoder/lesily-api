<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EntityOnEntity\Billing\Entities;

use Tests\Unit\Conventions\Fixtures\Architecture\EntityOnEntity\Billing\Entities\Exceptions\InvoiceNotReadyException;

class Invoice
{
    public function handle(InvoiceNotReadyException $dependency): void {}
}
