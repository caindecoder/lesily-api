<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\MailOnIo\Billing\Mail;

use Tests\Unit\Conventions\Fixtures\Architecture\MailOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceMail
{
    public function handle(InvoiceResource $dependency): void {}
}
