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
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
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
        'auditSummary' => 'Audit summary',
        'legalHold' => 'Legal hold',
        'companyDeleted' => 'Company deleted',
    ];

    protected static ?string $slug = 'invoices/{invoice}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $invoiceId;

    /** @var array<string, string|null> */
    public array $failure;

    /** @var array<string, string|null> */
    public array $void;

    /** @var array<string, string|null> */
    public array $refund;

    /** @var array<string, string|null> */
    public array $company;

    /** @var array<string, string|null> */
    public array $header;

    /** @var array<string, string|null> */
    public array $payment;

    /** @var array<string, string|null> */
    public array $billedTo;

    /** @var array<int, array<string, string|null>> */
    public array $lines;

    public function mount(string $invoice): void
    {
        $reviewInvoiceAsAdminCommand = ReviewInvoiceAsAdminCommand::validateAndCreate(['invoice' => $invoice]);
        $reviewedInvoice = app(ReviewInvoiceAsAdminInteractor::class)
            ->execute($reviewInvoiceAsAdminCommand, $this->platformAdmin(), $this->requestOrigin());

        $this->invoiceId = $reviewedInvoice->getKey();
        $this->header = [
            'number' => $reviewedInvoice->invoice_number,
            'status' => Str::ucfirst($reviewedInvoice->status->value),
            'issuedOn' => $reviewedInvoice->issued_at->format('Y-m-d'),
            'dueOn' => $reviewedInvoice->due_date->format('Y-m-d'),
            'amount' => $this->amountOf($reviewedInvoice, $reviewedInvoice->amount_cents),
            'source' => $reviewedInvoice->source,
            'disputed' => $reviewedInvoice->has_dispute ? 'Yes' : 'No',
        ];
        $this->payment = [
            'paidOn' => $reviewedInvoice->paid_at?->format('Y-m-d'),
            'payhereTransactionId' => $reviewedInvoice->payhere_transaction_id,
        ];
        $this->billedTo = [
            'name' => $reviewedInvoice->recipient_name,
            'email' => $reviewedInvoice->recipient_email,
            'address' => $reviewedInvoice->recipient_billing_address === null ? null : implode(', ', $reviewedInvoice->recipient_billing_address),
        ];
        $this->lines = $reviewedInvoice->lineItems
            ->map(fn (InvoiceLineItem $invoiceLineItem): array => [
                'description' => $invoiceLineItem->description,
                'quantity' => (string) $invoiceLineItem->quantity,
                'unitPrice' => $this->amountOf($reviewedInvoice, $invoiceLineItem->unit_price_cents),
                'amount' => $this->amountOf($reviewedInvoice, $invoiceLineItem->amount_cents),
                'period' => $invoiceLineItem->period_start === null ? null : $invoiceLineItem->period_start->format('Y-m-d').' – '.$invoiceLineItem->period_end?->format('Y-m-d'),
            ])
            ->values()
            ->all();
        $invoicedCompany = $reviewedInvoice->company;
        $this->company = [
            'id' => $invoicedCompany->getKey(),
            'name' => $invoicedCompany->name,
            'brNumber' => $invoicedCompany->br_number,
            'epfNumber' => $invoicedCompany->epf_number,
            'plan' => $invoicedCompany->current_billing_plan?->label(),
            'status' => $invoicedCompany->status->label(),
        ];
        $this->failure = $reviewedInvoice->failure_count > 0 ? [
            'failedAt' => $reviewedInvoice->failed_at?->format('Y-m-d'),
            'failureCount' => (string) $reviewedInvoice->failure_count,
            'lastFailureCode' => $reviewedInvoice->last_failure_code,
        ] : [];
        $this->void = $reviewedInvoice->voided_at === null ? [] : [
            'voidedAt' => $reviewedInvoice->voided_at->format('Y-m-d'),
            'voidedBy' => $reviewedInvoice->voided_by,
            'voidReason' => $reviewedInvoice->void_reason,
            'voidSource' => $reviewedInvoice->void_source,
        ];
        $this->refund = $reviewedInvoice->refunded_at === null ? [] : [
            'refundedAt' => $reviewedInvoice->refunded_at->format('Y-m-d'),
            'refundAmount' => $this->amountOf($reviewedInvoice, (int) $reviewedInvoice->refund_amount_cents),
            'payhereRefundTransactionId' => $reviewedInvoice->payhere_refund_transaction_id,
            'refundReason' => $reviewedInvoice->refund_reason,
            'refundSource' => $reviewedInvoice->refund_source,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->sectionOf('Invoice', $this->header, ['number' => 'Number', 'status' => 'Status', 'issuedOn' => 'Issued', 'dueOn' => 'Due', 'amount' => 'Amount', 'source' => 'Source', 'disputed' => 'Disputed']),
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
                        TextEntry::make('period')->placeholder('—'),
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

    /**
     * @param  array<string, string|null>  $values
     * @param  array<string, string>  $labels
     */
    protected function sectionOf(string $heading, array $values, array $labels): Section
    {
        return Section::make($heading)
            ->visible($values !== [])
            ->schema(collect($labels)
                ->map(fn (string $label, string $key): TextEntry => TextEntry::make($key)->label($label)->state($values[$key] ?? null)->placeholder('—'))
                ->values()
                ->all());
    }

    protected function amountOf(Invoice $invoice, int $amountCents): string
    {
        return $invoice->currency.' '.number_format($amountCents / 100, 2);
    }
}
