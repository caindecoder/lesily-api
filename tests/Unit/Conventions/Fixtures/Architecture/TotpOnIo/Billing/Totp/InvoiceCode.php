<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\TotpOnIo\Billing\Totp;

use Tests\Unit\Conventions\Fixtures\Architecture\TotpOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceCode
{
    public function handle(InvoiceResource $dependency): void {}
}
