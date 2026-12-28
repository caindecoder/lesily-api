<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ProvidersFolderNotWiring\Billing\UseCases\DataProviders;

use Tests\Unit\Conventions\Fixtures\Architecture\ProvidersFolderNotWiring\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceSource
{
    public function handle(InvoiceResource $invoiceResource): void {}
}
