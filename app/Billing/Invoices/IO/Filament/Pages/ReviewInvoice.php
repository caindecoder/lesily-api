<?php

namespace App\Billing\Invoices\IO\Filament\Pages;

use Filament\Pages\Page;
use Illuminate\Support\Str;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Filament\Schemas\Components\Section;
use App\Billing\Invoices\Entities\Invoice;
use Filament\Infolists\Components\TextEntry;
use App\Billing\Invoices\Entities\InvoiceLineItem;
use Filament\Infolists\Components\RepeatableEntry;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Foundation\AuditTrail\IO\Filament\Pages\ListAuditTrail;
use App\Billing\Invoices\UseCases\Commands\ReviewInvoiceAsAdminCommand;
use App\Foundation\Auth\IO\Filament\Concerns\ActsAsTheSignedInStaffMember;
use App\Billing\Invoices\UseCases\Interactors\ReviewInvoiceAsAdminInteractor;

class ReviewInvoice extends Page
{
    use ActsAsTheSignedInStaffMember;

    protected const array NOT_BUILT_YET = [
        'paymentAttempts' => 'Payment attempts',
        'nextRetry' => 'Next retry',
        'disputeTimeline' => 'Dispute timeline',
        'legalHold' => 'Legal hold',
        'companyDeleted' => 'Company deleted',
    ];

    protected static ?string $slug = 'invoices/{invoice}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $invoiceId;

    /** @var array<string, int|string|null> */
    #[Locked]
    public array $header;

    /** @var array<string, string|null> */
    #[Locked]
    public array $payment;

    /** @var array<string, int|string|null> */
    #[Locked]
    public array $failure;

    /** @var array<string, string|null> */
    #[Locked]
    public array $void;

    /** @var array<string, string|null> */
    #[Locked]
    public array $refund;

    /** @var array<string, string|null> */
    #[Locked]
    public array $billedTo;

    /** @var array<int, array<string, int|string|null>> */
    #[Locked]
    public array $lines;

    /** @var array<string, string|null> */
    #[Locked]
    public array $company;

    public function mount(string $invoice): void
    {
        $reviewInvoiceAsAdminCommand = ReviewInvoiceAsAdminCommand::validateAndCreate(['invoice' => $invoice]);
        $reviewedInvoice = app(ReviewInvoiceAsAdminInteractor::class)
            ->execute($reviewInvoiceAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());

        $this->invoiceId = $reviewedInvoice->getKey();
        $this->header = $this->headerOf($reviewedInvoice);
        $this->payment = $this->paymentOf($reviewedInvoice);
        $this->failure = $this->failureOf($reviewedInvoice);
        $this->void = $this->voidOf($reviewedInvoice);
        $this->refund = $this->refundOf($reviewedInvoice);
        $this->billedTo = $this->billedToOf($reviewedInvoice);
        $this->lines = $this->linesOf($reviewedInvoice);
        $this->company = $this->companyOf($reviewedInvoice);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->invoiceSection(),
            $this->sectionOf('Payment', $this->payment, ['paidOn' => 'Paid', 'payhereTransactionId' => 'PayHere transaction id']),
            $this->sectionOf('Payment failure', $this->failure, ['failedAt' => 'Failed at', 'failureCount' => 'Failures', 'lastFailureCode' => 'Last failure code']),
            $this->sectionOf('Voided', $this->void, ['voidedAt' => 'Voided at', 'voidedBy' => 'Voided by', 'voidReason' => 'Reason', 'voidSource' => 'Source']),
            $this->sectionOf('Refund', $this->refund, ['refundedAt' => 'Refunded at', 'refundAmount' => 'Amount', 'payhereRefundTransactionId' => 'PayHere refund id', 'refundReason' => 'Reason', 'refundSource' => 'Source']),
            $this->sectionOf('Billed to', $this->billedTo, ['name' => 'Name', 'email' => 'Email', 'address' => 'Address']),
            Section::make('Lines')->schema([
                RepeatableEntry::make('lines')
                    ->hiddenLabel()
                    ->state($this->lines)
                    ->schema([
                        TextEntry::make('description'),
                        TextEntry::make('quantity'),
                        TextEntry::make('unitPrice')->label('Unit price'),
                        TextEntry::make('amount'),
                        TextEntry::make('periodStart')->label('Period start')->placeholder('—'),
                        TextEntry::make('periodEnd')->label('Period end')->placeholder('—'),
                    ]),
            ]),
            Section::make('Company')->schema([
                TextEntry::make('companyName')->label('Name')->state($this->company['name'])
                    ->url(ViewCompanyDetail::getUrl(['company' => $this->company['id']])),
                TextEntry::make('brNumber')->label('BR number')->state($this->company['brNumber']),
                TextEntry::make('epfNumber')->label('EPF number')->state($this->company['epfNumber']),
                TextEntry::make('plan')->state($this->company['plan'])->placeholder('—'),
                TextEntry::make('companyStatus')->label('Status')->state($this->company['status']),
            ]),
            Section::make('Not built yet')->schema(collect(self::NOT_BUILT_YET)
                ->map(fn (string $label, string $key): TextEntry => TextEntry::make($key)->label($label)->state('Not available yet'))
                ->values()
                ->all()),
        ]);
    }

    protected function invoiceSection(): Section
    {
        return Section::make('Invoice')->schema([
            ...$this->entriesOf($this->header, ['number' => 'Number', 'status' => 'Status', 'issuedOn' => 'Issued', 'dueOn' => 'Due', 'amount' => 'Amount', 'source' => 'Source', 'disputed' => 'Disputed']),
            TextEntry::make('auditTrail')->label('Audit trail')->state('Audit trail for this invoice')
                ->url(ListAuditTrail::getUrl(['filters' => [
                    'who' => ['company' => $this->company['id']],
                    'subjectType' => ['value' => AuditSubjectType::Invoice->value],
                    'subjectId' => ['subjectId' => $this->invoiceId],
                ]])),
        ]);
    }

    /**
     * @param  array<string, int|string|null>  $values
     * @param  array<string, string>  $labels
     */
    protected function sectionOf(string $heading, array $values, array $labels): Section
    {
        return Section::make($heading)
            ->visible($values !== [])
            ->schema($this->entriesOf($values, $labels));
    }

    /**
     * @param  array<string, int|string|null>  $values
     * @param  array<string, string>  $labels
     * @return array<int, TextEntry>
     */
    protected function entriesOf(array $values, array $labels): array
    {
        return collect($labels)
            ->map(fn (string $label, string $key): TextEntry => TextEntry::make($key)->label($label)->state($values[$key] ?? null)->placeholder('—'))
            ->values()
            ->all();
    }

    /**
     * @return array<string, int|string|null>
     */
    protected function headerOf(Invoice $invoice): array
    {
        return [
            'number' => $invoice->invoice_number,
            'status' => Str::ucfirst($invoice->status->value),
            'issuedOn' => $invoice->issued_at->format('Y-m-d'),
            'dueOn' => $invoice->due_date->format('Y-m-d'),
            'amount' => $invoice->amountInCurrency($invoice->amount_cents),
            'source' => $invoice->source,
            'disputed' => $invoice->has_dispute ? 'Yes' : 'No',
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function paymentOf(Invoice $invoice): array
    {
        return [
            'paidOn' => $invoice->paid_at?->format('Y-m-d'),
            'payhereTransactionId' => $invoice->payhere_transaction_id,
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    protected function failureOf(Invoice $invoice): array
    {
        return $invoice->failed_at === null ? [] : [
            'failedAt' => $invoice->failed_at->format('Y-m-d'),
            'failureCount' => $invoice->failure_count,
            'lastFailureCode' => $invoice->last_failure_code,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function voidOf(Invoice $invoice): array
    {
        return $invoice->voided_at === null ? [] : [
            'voidedAt' => $invoice->voided_at->format('Y-m-d'),
            'voidedBy' => $invoice->voided_by,
            'voidReason' => $invoice->void_reason,
            'voidSource' => $invoice->void_source,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function refundOf(Invoice $invoice): array
    {
        if ($invoice->refunded_at === null) {
            return [];
        }

        /** @var int $refundAmountCents */
        $refundAmountCents = $invoice->refund_amount_cents;

        return [
            'refundedAt' => $invoice->refunded_at->format('Y-m-d'),
            'refundAmount' => $invoice->amountInCurrency($refundAmountCents),
            'payhereRefundTransactionId' => $invoice->payhere_refund_transaction_id,
            'refundReason' => $invoice->refund_reason,
            'refundSource' => $invoice->refund_source,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    protected function billedToOf(Invoice $invoice): array
    {
        return [
            'name' => $invoice->recipient_name,
            'email' => $invoice->recipient_email,
            'address' => $invoice->recipient_billing_address === null ? null : implode(', ', $invoice->recipient_billing_address),
        ];
    }

    /**
     * @return array<int, array<string, int|string|null>>
     */
    protected function linesOf(Invoice $invoice): array
    {
        return $invoice->lineItems
            ->map(fn (InvoiceLineItem $invoiceLineItem): array => [
                'description' => $invoiceLineItem->description,
                'quantity' => $invoiceLineItem->quantity,
                'unitPrice' => $invoice->amountInCurrency($invoiceLineItem->unit_price_cents),
                'amount' => $invoice->amountInCurrency($invoiceLineItem->amount_cents),
                'periodStart' => $invoiceLineItem->period_start?->format('Y-m-d'),
                'periodEnd' => $invoiceLineItem->period_end?->format('Y-m-d'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, string|null>
     */
    protected function companyOf(Invoice $invoice): array
    {
        $invoicedCompany = $invoice->company;

        return [
            'id' => $invoicedCompany->getKey(),
            'name' => $invoicedCompany->name,
            'brNumber' => $invoicedCompany->br_number,
            'epfNumber' => $invoicedCompany->epf_number,
            'plan' => $invoicedCompany->current_billing_plan?->label(),
            'status' => $invoicedCompany->status->label(),
        ];
    }
}
