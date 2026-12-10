<?php

namespace Tests\Feature\Billing\StaffConsole;

use RuntimeException;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Billing\Invoices\UseCases\Commands\ListCompanyInvoicesAsAdminCommand;
use App\Billing\Invoices\UseCases\Interactors\ListCompanyInvoicesAsAdminInteractor;

class ListCompanyInvoicesAsAdminTest extends BillingStaffConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    public function when_the_view_cannot_be_recorded_then_nothing_is_listed(): void
    {
        // Given one of Contoso's invoices, and an audit trail that fails after its row is inserted — only the read's transaction can take it back
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff list Contoso's invoices
        try {
            $this->listCompanyInvoices([]);
            $this->fail('The invoices were listed although their view could not be recorded.');
        } catch (RuntimeException $runtimeException) {
            // Then the failure surfaces and the view's row is taken back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function listCompanyInvoices(array $input): LengthAwarePaginator
    {
        return app(ListCompanyInvoicesAsAdminInteractor::class)->execute(
            ListCompanyInvoicesAsAdminCommand::validateAndCreate(['company' => $this->company->getKey(), ...$input]),
            $this->platformAdmin,
            new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }
}
