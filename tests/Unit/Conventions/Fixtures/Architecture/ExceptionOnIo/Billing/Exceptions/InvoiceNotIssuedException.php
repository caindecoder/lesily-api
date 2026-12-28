<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ExceptionOnIo\Billing\Exceptions;

use Tests\Unit\Conventions\Fixtures\Architecture\ExceptionOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceNotIssuedException
{
    public function handle(InvoiceResource $dependency): void {}
}
