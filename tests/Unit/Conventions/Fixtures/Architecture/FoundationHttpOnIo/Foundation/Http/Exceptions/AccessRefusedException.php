<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\FoundationHttpOnIo\Foundation\Http\Exceptions;

use Tests\Unit\Conventions\Fixtures\Architecture\FoundationHttpOnIo\Billing\IO\Http\Resources\InvoiceResource;

class AccessRefusedException
{
    public function handle(InvoiceResource $dependency): void {}
}
