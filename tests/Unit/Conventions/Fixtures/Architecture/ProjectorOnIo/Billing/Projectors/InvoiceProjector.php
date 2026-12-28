<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ProjectorOnIo\Billing\Projectors;

use Tests\Unit\Conventions\Fixtures\Architecture\ProjectorOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceProjector
{
    public function handle(InvoiceResource $dependency): void {}
}
