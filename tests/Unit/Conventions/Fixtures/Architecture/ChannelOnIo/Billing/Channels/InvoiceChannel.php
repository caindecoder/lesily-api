<?php

namespace Tests\Unit\Conventions\Fixtures\Architecture\ChannelOnIo\Billing\Channels;

use Tests\Unit\Conventions\Fixtures\Architecture\ChannelOnIo\Billing\IO\Http\Resources\InvoiceResource;

class InvoiceChannel
{
    public function handle(InvoiceResource $dependency): void {}
}
