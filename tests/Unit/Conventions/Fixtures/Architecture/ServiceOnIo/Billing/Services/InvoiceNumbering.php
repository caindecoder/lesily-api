<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ServiceOnIo\Billing\Services;

use Tests\Unit\Conventions\Fixtures\Architecture\ServiceOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceNumbering
{
    public function handle(InvoiceResource $dependency): void {}
}
