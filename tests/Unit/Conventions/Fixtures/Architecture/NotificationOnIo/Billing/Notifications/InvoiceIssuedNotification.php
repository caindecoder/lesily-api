<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\NotificationOnIo\Billing\Notifications;

use Tests\Unit\Conventions\Fixtures\Architecture\NotificationOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceIssuedNotification
{
    public function handle(InvoiceResource $dependency): void {}
}
