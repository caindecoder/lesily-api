<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\UseCaseWithAnIoSubfolder\Billing\UseCases\IO;

use Tests\Unit\Conventions\Fixtures\Architecture\UseCaseWithAnIoSubfolder\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceFormat
{
    public function handle(InvoiceResource $invoiceResource): void {}
}
