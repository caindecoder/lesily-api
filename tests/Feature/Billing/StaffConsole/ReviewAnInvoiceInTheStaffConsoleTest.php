<?php

namespace Tests\Feature\Billing\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Billing\Enums\BillingPlan;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Billing\Invoices\IO\Filament\Pages\ReviewInvoice;
use App\Billing\Invoices\Entities\Invoice as InvoiceReadModel;
use App\Foundation\AuditTrail\IO\Filament\Pages\ListAuditTrail;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class ReviewAnInvoiceInTheStaffConsoleTest extends BillingStaffConsoleTestCase
{
    protected const array SECTION_LABELS = ['Failed at', 'Voided at', 'Refunded at'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_an_invoice_then_nothing_is_found(): void
    {
        // Given one of Contoso's paid invoices and Contoso's owner, who is not on the staff list
        $invoice = $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When the owner opens the invoice in the console
        $response = $this->openTheInvoiceReviewAs($this->owner, $invoice->getKey());

        // Then nothing is found, and no review is recorded
        $this->assertReviewRefused($response);
    }

    #[Test]
    public function when_staff_open_an_unknown_invoice_then_nothing_is_found_and_no_review_is_recorded(): void
    {
        // Given an invoice id no invoice has

        // When staff open it
        $response = $this->openTheInvoiceReviewAs($this->platformAdmin, (string) Str::uuid());

        // Then nothing is found, and nothing is recorded beyond what Contoso's creation wrote
        $this->assertReviewRefused($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    #[DataProvider('provideInvoiceFields')]
    public function when_the_page_is_sent_back_what_it_shows_then_the_change_is_refused(string $field): void
    {
        // Given one of Contoso's paid invoices open on its page, and what the page shows in the field
        $testable = $this->reviewTheInvoice($this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000));
        $shownValue = $testable->get($field);

        // When a request sends that value back to the page
        try {
            $testable->set($field, $shownValue);
            $this->fail("The page let {$field} be rewritten.");
        } catch (CannotUpdateLockedPropertyException $cannotUpdateLockedPropertyException) {
            // Then the change is refused, naming the locked property
            $this->assertSame($field, $cannotUpdateLockedPropertyException->property);
        }
    }

    // Edge
    #[Test, DataProvider('provideInvoiceSections')]
    public function when_the_invoice_has_a_section_of_its_own_then_the_page_shows_it(string $state, string $shownSection): void
    {
        // Given one of Contoso's invoices in the state
        $invoice = $this->anInvoiceInState($state, $this->subscriptionOf($this->company));

        // When staff open it
        $testable = $this->reviewTheInvoice($invoice);

        // Then its own section is shown with its values, and the other two are not
        $this->assertSectionShownAlone($testable, $invoice, $shownSection);
    }

    #[Test]
    public function when_the_invoice_is_disputed_then_the_page_says_so(): void
    {
        // Given one of Contoso's invoices under a dispute
        $invoice = $this->anInvoiceInState('disputed', $this->subscriptionOf($this->company));

        // When staff open it in the console
        $response = $this->openTheInvoiceReviewAs($this->platformAdmin, $invoice->getKey());

        // Then the page marks it disputed
        $response->assertOk();
        $this->assertSame('Yes', $this->reviewPageStateFrom($response)['header'][0]['disputed']);
    }

    #[Test]
    public function when_the_company_is_on_its_trial_then_the_summary_shows_no_plan(): void
    {
        // Given one of Contoso's paid invoices, and Contoso back on its trial with no plan
        $invoice = $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);
        $this->putOnTrial($this->company, CarbonImmutable::parse(self::NEWEST_ON));

        // When staff open the invoice
        $testable = $this->reviewTheInvoice($invoice);

        // Then the company summary shows no plan
        $testable->assertSeeTextInOrder(['Company', 'Contoso', 'Plan', '—', 'Status']);
    }

    // Happy
    #[Test]
    public function when_staff_click_the_company_then_its_page_opens(): void
    {
        // Given one of Contoso's paid invoices
        $invoice = $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When staff open the invoice
        $testable = $this->reviewTheInvoice($invoice);

        // Then the company's name links to Contoso's page in the console
        $testable->assertSeeHtml('href="'.ViewCompanyDetail::getUrl(['company' => $this->company->getKey()]).'"');
    }

    #[Test]
    public function when_staff_click_the_audit_trail_for_the_invoice_then_it_opens_filtered_to_the_invoice(): void
    {
        // Given one of Contoso's paid invoices
        $invoice = $this->aPaidInvoiceIssuedOn(self::MIDDLE_ON, 'INV-2026-000101', 60000);

        // When staff open the invoice
        $testable = $this->reviewTheInvoice($invoice);

        // Then its audit trail links to the console's audit trail filtered to Contoso and the invoice, and no audit summary waits to be built
        $testable->assertSeeHtml('href="'.e(ListAuditTrail::getUrl(['filters' => [
            'who' => ['company' => $this->company->getKey()],
            'subjectType' => ['value' => 'invoice'],
            'subjectId' => ['subjectId' => $invoice->getKey()],
        ]])).'"');
        $testable->assertSeeTextInOrder(['Invoice', 'Audit trail', 'Audit trail for this invoice', 'Company']);
        $testable->assertDontSeeText('Audit summary');
    }

    #[Test]
    public function when_staff_open_an_invoice_then_its_details_are_shown_and_the_review_is_recorded(): void
    {
        // Given Contoso on Pro, with a paid invoice issued on 1 October to a billing address, its two lines each over its own period
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $invoice = $this->aFullyDescribedPaidInvoice();

        // When staff open it in the console
        $response = $this->openTheInvoiceReviewAs($this->platformAdmin, $invoice->getKey());

        // Then every detail is shown, the parts not built yet are marked so, and the review is recorded as theirs
        $this->assertHeaderAndPaymentShown($response, $invoice);
        $this->assertBilledToAndLinesShown($response);
        $this->assertCompanyAndUnbuiltShown($response);
        $this->assertReviewRecordedFromThePage($invoice, $response);
    }

    protected function openTheInvoiceReviewAs(User $user, string $invoiceId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/invoices/'.$invoiceId));
    }

    protected function assertReviewRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'admin_reviewed']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideInvoiceFields(): array
    {
        return [
            'the header' => ['header'],
            'the payment' => ['payment'],
            'the failure' => ['failure'],
            'the void' => ['void'],
            'the refund' => ['refund'],
            'who it is billed to' => ['billedTo'],
            'the lines' => ['lines'],
            'the company' => ['company'],
        ];
    }

    protected function reviewTheInvoice(InvoiceReadModel $invoice): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ReviewInvoice::class, ['invoice' => $invoice->getKey()]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideInvoiceSections(): array
    {
        return [
            'failed' => ['failed', 'Failed at'],
            'voided' => ['voided', 'Voided at'],
            'refunded' => ['refunded', 'Refunded at'],
        ];
    }

    protected function assertSectionShownAlone(Testable $testable, InvoiceReadModel $invoice, string $shownSection): void
    {
        $testable->assertSeeTextInOrder([$shownSection, ...$this->sectionValuesOf($invoice, $shownSection)]);
        foreach (array_diff(self::SECTION_LABELS, [$shownSection]) as $absentSection) {
            $testable->assertDontSeeText($absentSection);
        }
    }

    /**
     * @return list<string>
     */
    protected function sectionValuesOf(InvoiceReadModel $invoice, string $section): array
    {
        return match ($section) {
            'Failed at' => [$invoice->failed_at?->format('Y-m-d') ?? '', 'Failures', (string) $invoice->failure_count, 'Last failure code', (string) $invoice->last_failure_code],
            'Voided at' => [$invoice->voided_at?->format('Y-m-d') ?? '', 'Voided by', (string) $invoice->voided_by, 'Reason', (string) $invoice->void_reason, 'Source', (string) $invoice->void_source],
            default => [$invoice->refunded_at?->format('Y-m-d') ?? '', 'Amount', $invoice->amountInCurrency((int) $invoice->refund_amount_cents), 'PayHere refund id', (string) $invoice->payhere_refund_transaction_id, 'Reason', (string) $invoice->refund_reason, 'Source', (string) $invoice->refund_source],
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function reviewPageStateFrom(TestResponse $response): array
    {
        $content = $response->getContent();
        $this->assertIsString($content);
        preg_match_all('/wire:snapshot="([^"]+)"/', $content, $matches);
        foreach ($matches[1] as $encodedSnapshot) {
            $snapshot = json_decode(html_entity_decode($encodedSnapshot), true);
            if (is_array($snapshot) && $snapshot['memo']['name'] === ReviewInvoice::class) {
                $this->assertIsArray($snapshot['data']);

                return $snapshot['data'];
            }
        }

        $this->fail('The review page sent no state.');
    }

    protected function aFullyDescribedPaidInvoice(): InvoiceReadModel
    {
        $this->travelTo(self::MIDDLE_ON);
        $invoice = $this->aPaidInvoiceFor($this->company, $this->subscriptionOf($this->company), [
            'invoiceNumber' => 'INV-2026-000101',
            'amountCents' => 110000,
            'recipientBillingAddress' => ['line1' => '12 Galle Road', 'line2' => 'Colombo 03'],
            'lineItems' => [
                ['description' => 'Pro Plan — Monthly', 'quantity' => 1, 'unitPriceCents' => 125000, 'amountCents' => 125000, 'lineType' => 'plan_subscription', 'sortOrder' => 0, 'periodStart' => '2026-10-01', 'periodEnd' => '2026-10-31'],
                ['description' => 'Proration credit — unused Starter days', 'quantity' => -1, 'unitPriceCents' => 15000, 'amountCents' => -15000, 'lineType' => 'proration_credit', 'sortOrder' => 1, 'periodStart' => '2026-10-01', 'periodEnd' => '2026-10-14'],
            ],
        ]);
        $this->travelBack();

        return $invoice;
    }

    protected function assertHeaderAndPaymentShown(TestResponse $response, InvoiceReadModel $invoice): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder(['INV-2026-000101', 'Paid', '2026-10-01', '2026-10-15', 'LKR 1,100.00', 'subscribe', 'No']);
        $response->assertSeeTextInOrder(['Payment', '2026-10-01', 'txn_'.$invoice->getKey()]);
        $header = $this->reviewPageStateFrom($response)['header'][0];
        $this->assertIsArray($header);
        $this->assertSame(['LKR 1,100.00', 'No'], [$header['amount'], $header['disputed']]);
    }

    protected function assertBilledToAndLinesShown(TestResponse $response): void
    {
        $response->assertSeeTextInOrder(['Billed to', 'ACME (Pvt) Ltd', 'billing@acme.example', '12 Galle Road, Colombo 03']);
        $response->assertSeeTextInOrder([
            'Pro Plan — Monthly', '1', 'LKR 1,250.00', 'LKR 1,250.00', '2026-10-01', '2026-10-31',
            'Proration credit — unused Starter days', '-1', 'LKR 150.00', 'LKR -150.00', '2026-10-01', '2026-10-14',
        ]);
    }

    protected function assertCompanyAndUnbuiltShown(TestResponse $response): void
    {
        $response->assertSeeTextInOrder(['Company', 'Contoso', $this->company->br_number, $this->company->epf_number, BillingPlan::Pro->label(), $this->company->status->label()]);
        $response->assertSeeTextInOrder([
            'Not built yet',
            'Payment attempts', 'Not available yet', 'Next retry', 'Not available yet', 'Dispute timeline', 'Not available yet',
            'Legal hold', 'Not available yet', 'Company deleted', 'Not available yet',
        ]);
    }

    protected function assertReviewRecordedFromThePage(InvoiceReadModel $invoice, TestResponse $response): void
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $this->assertSame($correlationId, AuditEntry::query()->where('action', AuditAction::AdminReviewed)->sole()->request_id);
        $this->assertDatabaseHas('audit_trail', [
            'action' => 'admin_reviewed',
            'subject_id' => $invoice->getKey(),
            'company_id' => $this->company->getKey(),
            'actor_user_id' => $this->platformAdmin->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Symfony',
        ]);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }
}
