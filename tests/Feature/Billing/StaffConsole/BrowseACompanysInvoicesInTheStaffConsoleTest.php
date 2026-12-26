<?php

namespace Tests\Feature\Billing\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Billing\Invoices\IO\Filament\Pages\ReviewInvoice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Billing\Invoices\Entities\Invoice as InvoiceReadModel;
use App\Billing\Invoices\IO\Filament\Pages\ListCompanyInvoices;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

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

        // When staff filter the list on an issue date range with only its start
        $testable = $this->filterTheInvoiceList(['issued' => ['from' => '2026-09-15']]);

        // Then the refusal is shown and no invoice is listed
        $this->assertRefusalShown($testable);
    }

    #[Test]
    public function when_a_part_rupee_amount_reaches_the_page_then_staff_see_the_refusal_and_no_invoices(): void
    {
        // Given one of Contoso's invoices
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When staff type an amount with cents, as the browser sends it
        $testable = $this->filterTheInvoiceList(['amount' => ['min' => '1500.75']]);

        // Then the refusal is shown and no invoice is listed
        $testable->assertNotified('The min amount field must be an integer.');
        $testable->assertCountTableRecords(0);
    }

    #[Test]
    public function when_the_list_is_tampered_to_hold_another_company_then_the_change_is_refused(): void
    {
        // Given Contoso's invoice list is open, and another company the ready-made admin owns
        $testable = $this->browseTheInvoices();
        $otherCompany = $this->aCompanyOwnedByTheAdmin();

        // When a request rewrites the company the list holds
        try {
            $testable->set('companyId', $otherCompany->getKey());
            $this->fail('The list let its company be rewritten.');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, and only Contoso's view is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        }
    }

    #[Test]
    #[DataProvider('provideUnreadableInvoiceListStates')]
    public function when_the_invoice_list_is_sent_state_it_cannot_read_then_staff_see_the_refusal_and_no_invoices(string $statePath, mixed $value): void
    {
        // Given one of Contoso's invoices, listed on the open invoice list
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);
        $testable = $this->browseTheInvoices();

        // When a request sets the list's table state in a shape it cannot read
        $testable->set($statePath, $value);

        // Then staff see the refusal, no invoice is shown, and only the opening's view is recorded
        $this->assertTableStateRefused($testable, AuditAction::InvoiceListViewed);
    }

    // Edge
    #[Test]
    public function when_staff_clear_an_amount_box_then_the_amount_does_not_filter(): void
    {
        // Given one of Contoso's invoices
        $invoice = $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When staff empty the minimum amount box, as the browser sends it
        $testable = $this->filterTheInvoiceList(['amount' => ['min' => '']]);

        // Then nothing is refused and the invoice is still shown
        $testable->assertNotNotified();
        $this->assertOnlyInvoicesShown($testable, [$invoice]);
    }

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

        // Then only the oldest invoice is shown, on pages of 15, the only size offered
        $this->assertOnlyInvoicesShown($testable, [$oldestInvoice]);
        $this->assertPagesOfFifteenOnly($testable);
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
        $testable->assertCountTableRecords(3);
    }

    #[Test]
    public function when_staff_filter_on_the_page_then_only_the_matching_invoices_are_shown(): void
    {
        // Given a paid LKR 600 invoice issued on 1 October, and five more each outside exactly one bound
        $matchingInvoice = $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000401', 60000);
        $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000402', 60000);
        $this->aPaidInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000403', 60000);
        $this->aPaidInvoiceIssuedOn(self::NEWEST_ON, 'INV-2026-000404', 60000);
        $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000405', 30000);
        $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000406', 90000);

        // When staff filter to paid invoices issued 15 September to 15 October, of exactly LKR 600
        $testable = $this->filterTheInvoiceList([
            'status' => 'paid',
            'issued' => ['from' => '2026-09-15', 'until' => '2026-10-15'],
            'amount' => ['min' => '600', 'max' => '600'],
        ]);

        // Then only the matching invoice is shown, under a status filter that names the status in words
        $this->assertOnlyInvoicesShown($testable, [$matchingInvoice]);
        $testable->assertTableFilterExists('status', fn (SelectFilter $selectFilter): bool => $selectFilter->getOptions()['paid'] === 'Paid');
    }

    #[Test]
    public function when_staff_click_an_invoice_then_its_review_opens(): void
    {
        // Given one of Contoso's invoices
        $invoice = $this->anInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When staff click it in the list
        $link = $this->invoiceRowLinkOf($invoice);

        // Then its review page opens
        $this->assertSame(ReviewInvoice::getUrl(['invoice' => $invoice->getKey()]), $link);
    }

    #[Test]
    public function when_staff_open_the_invoice_list_then_each_invoice_shows_its_details_and_the_view_is_recorded(): void
    {
        // Given a pending LKR 300 invoice issued on 1 September and a paid LKR 600 one issued on 1 October
        $this->anInvoiceIssuedOn(self::OLDEST_ON, 'INV-2026-000101', 30000);
        $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000102', 60000);

        // And staff are on a known device
        $this->fromADevice();

        // When staff open Contoso's invoice list
        $response = $this->openTheInvoiceListAs($this->platformAdmin, $this->company->getKey());

        // Then the page names Contoso and shows each invoice's details, newest first, and the view is recorded as theirs
        $this->assertInvoicesShown($response);
        $this->assertViewRecordedFromThePage($response);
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
        $testable->assertNotified('The within filter must be two ISO-8601 (YYYY-MM-DD) dates separated by a comma.');
        $testable->assertCountTableRecords(0);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideUnreadableInvoiceListStates(): array
    {
        return [
            'page as text' => ['paginators.page', 'abc'],
            'filters cleared' => ['tableFilters', null],
            'issued as a word' => ['tableFilters.issued', '2026-09-15'],
            'issued start as a list' => ['tableFilters.issued.from', ['2026-09-15']],
            'amount as a word' => ['tableFilters.amount', '1500'],
            'status value as a list' => ['tableFilters.status.value', ['paid']],
        ];
    }

    /**
     * @param  list<InvoiceReadModel>  $shownInvoices
     */
    protected function assertOnlyInvoicesShown(Testable $testable, array $shownInvoices): void
    {
        $testable->assertCanSeeTableRecords($shownInvoices);
        $component = $testable->instance();
        $this->assertInstanceOf(ListCompanyInvoices::class, $component);
        $invoices = $component->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $invoices);
        $this->assertCount(count($shownInvoices), $invoices->items());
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

    protected function invoiceRowLinkOf(InvoiceReadModel $invoice): ?string
    {
        $component = $this->browseTheInvoices()->instance();
        if (! $component instanceof ListCompanyInvoices) {
            $this->fail('The invoice page is not the invoice list.');
        }

        return $component->getTable()->getRecordUrl($invoice);
    }

    protected function assertInvoicesShown(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder(['From', 'Until', 'Min amount (LKR)', 'Max amount (LKR)']);
        $response->assertSeeTextInOrder([
            'Contoso — Invoices',
            'INV-2026-000102', '2026-10-01', '2026-10-15', 'Paid', 'LKR 600.00',
            'INV-2026-000101', '2026-09-01', '2026-09-15', 'Pending', 'LKR 300.00',
        ]);
    }

    protected function assertViewRecordedFromThePage(TestResponse $response): void
    {
        $this->assertDatabaseHas('audit_trail', [
            'action' => 'invoice_list_viewed',
            'company_id' => $this->company->getKey(),
            'actor_user_id' => $this->platformAdmin->getKey(),
        ]);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }
}
