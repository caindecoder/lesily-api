<?php

namespace Tests\Feature\Billing\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Billing\Invoices\Entities\Invoice as InvoiceReadModel;
use App\Billing\Invoices\IO\Filament\Pages\ListCompanyInvoices;

class BrowseACompanysInvoicesInTheStaffConsoleTest extends BillingStaffConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_the_invoice_list_then_nothing_is_found(): void
    {
        // Given Contoso's owner, who is not on the staff list

        // When they open Contoso's invoice list in the console
        $response = $this->openTheInvoiceListAs($this->owner, $this->company->getKey());

        // Then nothing is found, and no view is recorded
        $this->assertInvoiceListRefused($response);
    }

    #[Test]
    public function when_staff_open_the_invoice_list_of_an_unknown_company_then_nothing_is_found_and_no_view_is_recorded(): void
    {
        // Given a company id no company has

        // When staff open that company's invoice list
        $response = $this->openTheInvoiceListAs($this->platformAdmin, (string) Str::uuid());

        // Then nothing is found, and nothing is recorded beyond what Contoso's creation wrote
        $this->assertInvoiceListRefused($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_a_refused_filter_reaches_the_page_then_staff_see_the_refusal_and_no_invoices(): void
    {
        // Given one of Contoso's invoices
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When staff filter the list from an amount below zero
        $testable = $this->filterTheInvoiceList(['amount' => ['min' => -1]]);

        // Then the refusal is shown and no invoice is listed
        $this->assertRefusalShown($testable);
    }

    // Edge
    #[Test]
    public function when_the_company_has_no_invoices_then_the_page_says_so(): void
    {
        // Given Contoso as it is made, with no invoice

        // When staff open its invoice list
        $testable = $this->browseTheInvoices();

        // Then the page says there are no invoices
        $testable->assertSeeText('No invoices');
        $testable->assertCountTableRecords(0);
    }

    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_next_invoices_are_shown(): void
    {
        // Given a full page of Contoso's invoices and one issued before them all
        $this->aFullPageOfInvoicesIssuedOn(self::MIDDLE_ON);
        $oldestInvoice = $this->anInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000100', 60000);

        // When staff turn to the second page
        $testable = $this->browseTheInvoices()->call('gotoPage', 2);

        // Then only the oldest invoice is shown
        $this->assertOnlyInvoicesShown($testable, [$oldestInvoice]);
    }

    // Happy
    /**
     * @param  list<string>  $expectedNumbers
     */
    #[Test, DataProvider('provideSorts')]
    public function when_staff_sort_by_a_column_then_the_invoices_are_shown_in_that_order(string $column, string $direction, array $expectedNumbers): void
    {
        // Given three invoices whose issue order, amount order and insert order all differ
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000102', 90000);
        $this->anInvoiceIssuedOn(self::NEWEST_ON, 'INV-2026-000103', 30000);
        $this->anInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000101', 60000);

        // When staff sort the list by the column, in the direction
        $testable = $this->browseTheInvoices()->sortTable($column, $direction);

        // Then the invoices are shown in that order
        $testable->assertSeeTextInOrder($expectedNumbers);
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function provideSorts(): array
    {
        return [
            'issued, oldest first' => ['issued_at', 'asc', ['INV-2026-000101', 'INV-2026-000102', 'INV-2026-000103']],
            'amount, smallest first' => ['amount_cents', 'asc', ['INV-2026-000103', 'INV-2026-000101', 'INV-2026-000102']],
            'amount, largest first' => ['amount_cents', 'desc', ['INV-2026-000102', 'INV-2026-000101', 'INV-2026-000103']],
        ];
    }

    protected function openTheInvoiceListAs(User $user, string $companyId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/companies/'.$companyId.'/invoices'));
    }

    protected function assertInvoiceListRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'invoice_list_viewed']);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function filterTheInvoiceList(array $filters): Testable
    {
        $testable = $this->browseTheInvoices();
        foreach ($filters as $filter => $data) {
            $testable->filterTable($filter, $data);
        }

        return $testable;
    }

    protected function browseTheInvoices(): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ListCompanyInvoices::class, ['company' => $this->company->getKey()]);
    }

    protected function assertRefusalShown(Testable $testable): void
    {
        $testable->assertNotified('The min amount field must be at least 0.');
        $testable->assertCountTableRecords(0);
    }

    /**
     * @param  list<InvoiceReadModel>  $shownInvoices
     */
    protected function assertOnlyInvoicesShown(Testable $testable, array $shownInvoices): void
    {
        $testable->assertCanSeeTableRecords($shownInvoices);
        $component = $testable->instance();
        $this->assertInstanceOf(ListCompanyInvoices::class, $component);
        $this->assertCount(count($shownInvoices), $component->getTableRecords()->items());
    }
}
