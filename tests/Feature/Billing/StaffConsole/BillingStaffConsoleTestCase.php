<?php

namespace Tests\Feature\Billing\StaffConsole;

use Tests\Feature\PlatformAdmin\PlatformAdminTestCase;
use App\Billing\Invoices\Entities\Invoice as InvoiceReadModel;

abstract class BillingStaffConsoleTestCase extends PlatformAdminTestCase
{
    protected const string OLDEST_ON = '2026-09-01 09:00:00';

    protected const string MIDDLE_ON = '2026-10-01 09:00:00';

    protected const string NEWEST_ON = '2026-11-01 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    protected function anInvoiceIssuedOn(string $issuedOn, string $invoiceNumber, int $amountCents): InvoiceReadModel
    {
        $this->travelTo($issuedOn);
        $invoice = $this->anIssuedInvoiceFor($this->company, $this->subscriptionOf($this->company), [
            'invoiceNumber' => $invoiceNumber,
            'amountCents' => $amountCents,
        ]);
        $this->travelBack();

        return $invoice;
    }
}
