<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ReactorOnIo\Billing\Reactors;

use Tests\Unit\Conventions\Fixtures\Architecture\ReactorOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceReactor
{
    public function handle(InvoiceResource $dependency): void {}
}
