<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\EntityOnAnIoEnum\Billing\Entities;

use Tests\Unit\Conventions\Fixtures\Architecture\EntityOnAnIoEnum\Billing\IO\Http\Enums\InvoiceSort;

class Invoice
{
    public function sortedBy(InvoiceSort $invoiceSort): void {}
}
