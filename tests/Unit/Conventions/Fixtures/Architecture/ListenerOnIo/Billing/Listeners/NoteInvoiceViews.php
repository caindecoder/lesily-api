<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ListenerOnIo\Billing\Listeners;

use Tests\Unit\Conventions\Fixtures\Architecture\ListenerOnIo\Billing\IO\Http\Resources\InvoiceResource;

class NoteInvoiceViews
{
    public function handle(InvoiceResource $dependency): void {}
}
