<?php

namespace Tests\Feature\Billing\StaffConsole;

use RuntimeException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use App\Billing\Invoices\Entities\Invoice;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Billing\Invoices\UseCases\Commands\ListCompanyInvoicesAsAdminCommand;
use App\Billing\Invoices\UseCases\Interactors\ListCompanyInvoicesAsAdminInteractor;

class ListCompanyInvoicesAsAdminTest extends BillingStaffConsoleTestCase
{
    protected const array OCTOBER_PAID_BY_AMOUNT = [
        'status' => 'paid',
        'within' => '2026-09-15,2026-10-15',
        'min_amount' => 10000,
        'max_amount' => 100000,
        'sort' => 'amount',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    public function when_the_company_is_unknown_then_nothing_is_listed_and_no_view_is_recorded(): void
    {
        // Given a company id no company has

        // When staff list that company's invoices
        try {
            ListCompanyInvoicesAsAdminCommand::validateAndCreate(['company' => (string) Str::uuid()]);
            $this->fail('An unknown company was accepted.');
        } catch (ModelNotFoundException) {
            // Then nothing is listed, and nothing is recorded beyond what Contoso's creation wrote
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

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

    // Edge
    #[Test]
    public function when_the_company_has_no_invoices_then_the_list_is_empty_and_the_view_is_recorded(): void
    {
        // Given Contoso as it is made, with no invoice

        // When staff list Contoso's invoices
        $invoices = $this->listCompanyInvoices([]);

        // Then nothing is listed, and the view is recorded against Contoso as an empty first page
        $this->assertListed($invoices, []);
        $this->assertListViewRecorded(['filters' => [], 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_another_company_has_invoices_then_only_this_companys_invoices_are_listed(): void
    {
        // Given two invoices of Contoso's, and a newer company the ready-made admin owns with an invoice of its own
        $this->anInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000101', 60000);
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000102', 60000);
        $this->anInvoiceOfAnotherCompany();

        // When staff list Contoso's invoices
        $invoices = $this->listCompanyInvoices([]);

        // Then only Contoso's two are listed, newest first, and the view is recorded against Contoso
        $this->assertListed($invoices, ['INV-2026-000102', 'INV-2026-000101']);
        $this->assertListViewRecorded(['filters' => [], 'result_count' => 2, 'page' => 1]);
    }

    #[Test]
    public function when_staff_open_the_second_page_then_the_rest_are_listed_and_the_page_is_recorded(): void
    {
        // Given a full page of Contoso's invoices and one issued before them all
        $this->aFullPageOfInvoicesIssuedOn(self::MIDDLE_ON);
        $this->anInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000100', 60000);

        // When staff open the second page
        $invoices = $this->listCompanyInvoices(['page' => 2]);

        // Then only the oldest is listed, and the second page is recorded
        $this->assertListed($invoices, ['INV-2026-000100']);
        $this->assertListViewRecorded(['filters' => [], 'result_count' => 1, 'page' => 2]);
    }

    // Happy
    #[Test]
    public function when_staff_filter_and_sort_the_list_then_only_matching_invoices_are_listed_and_the_filters_are_recorded(): void
    {
        // Given two paid invoices in October, a paid one in September and a pending one in October
        $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000301', 70000);
        $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000302', 50000);
        $this->aPaidInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000303', 60000);
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000304', 60000);

        // When staff list Contoso's paid invoices issued in October between LKR 100 and 1,000, the smallest first
        $invoices = $this->listCompanyInvoices(self::OCTOBER_PAID_BY_AMOUNT);

        // Then the two paid October invoices are listed, smallest first, and every filter is recorded
        $this->assertListed($invoices, ['INV-2026-000302', 'INV-2026-000301']);
        $this->assertListViewRecorded(['filters' => self::OCTOBER_PAID_BY_AMOUNT, 'result_count' => 2, 'page' => 1]);
    }

    #[Test]
    public function when_staff_list_a_companys_invoices_then_they_see_them_newest_first_and_the_view_is_recorded(): void
    {
        // Given three of Contoso's invoices, issued in an order their dates do not follow
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000102', 60000);
        $this->anInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000101', 60000);
        $this->anInvoiceIssuedOn(self::NEWEST_ON, 'INV-2026-000103', 60000);

        // When staff list Contoso's invoices
        $invoices = $this->listCompanyInvoices([]);

        // Then all three are listed, the most recently issued first, and the view is recorded against Contoso
        $this->assertListed($invoices, ['INV-2026-000103', 'INV-2026-000102', 'INV-2026-000101']);
        $this->assertListViewRecorded(['filters' => [], 'result_count' => 3, 'page' => 1]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return LengthAwarePaginator<int, Invoice>
     */
    protected function listCompanyInvoices(array $input): LengthAwarePaginator
    {
        return app(ListCompanyInvoicesAsAdminInteractor::class)->execute(
            ListCompanyInvoicesAsAdminCommand::validateAndCreate(['company' => $this->company->getKey(), ...$input]),
            $this->platformAdmin,
            new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }

    /**
     * @param  LengthAwarePaginator<int, Invoice>  $invoices
     * @param  list<string>  $expectedNumbers
     */
    protected function assertListed(LengthAwarePaginator $invoices, array $expectedNumbers): void
    {
        $this->assertCount(count($expectedNumbers), $invoices->items());
        $this->assertSame($expectedNumbers, collect($invoices->items())->pluck('invoice_number')->all());
    }

    /**
     * @param  array<string, mixed>  $expectedMetadata
     */
    protected function assertListViewRecorded(array $expectedMetadata): void
    {
        $this->assertReadRecorded(AuditAction::InvoiceListViewed, AuditSubjectType::Company, $this->company);
        $this->assertDatabaseHas('audit_trail', ['event_class' => 'InvoiceListViewed', 'description' => 'Platform admin viewed a company\'s invoice list.', 'actor_label' => $this->platformAdmin->name]);
        $this->assertEquals($expectedMetadata, AuditEntry::query()->where('action', AuditAction::InvoiceListViewed)->sole()->metadata);
    }

    protected function anInvoiceOfAnotherCompany(): void
    {
        $otherCompany = $this->aCompanyOwnedByTheAdmin();
        $subscription = $this->aTrialSubscriptionFor($otherCompany, CarbonImmutable::parse(self::NEWEST_ON)->addMonth());
        $this->travelTo(self::NEWEST_ON);
        $this->anIssuedInvoiceFor($otherCompany, $subscription, ['invoiceNumber' => 'INV-2026-000901']);
        $this->travelBack();
    }
}
