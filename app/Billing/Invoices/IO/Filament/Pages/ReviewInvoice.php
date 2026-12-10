<?php

namespace App\Billing\Invoices\IO\Filament\Pages;

use Filament\Pages\Page;

class ReviewInvoice extends Page
{
    protected static ?string $slug = 'invoices/{invoice}';

    protected static bool $shouldRegisterNavigation = false;
}
