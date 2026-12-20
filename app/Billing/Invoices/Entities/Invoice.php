<?php

namespace App\Billing\Invoices\Entities;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection;
use App\Billing\Invoices\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Invoice read model (ERD-1-04), written exclusively by InvoiceProjector — the
 * full Invoice is the event-sourced aggregate (cd-invoices, App\Billing\Invoices\
 * Aggregates\Invoice). No SoftDeletes: status is the source of truth for a gone
 * invoice (voided/refunded are terminal); rows are never physically deleted
 * (Companies Act 10-yr retention, anonymized on Company hard-delete per R-038).
 *
 * @property-read Company $company company_id is NOT NULL + restrictOnDelete —
 * @property string $id
 * @property string $company_id
 * @property string $subscription_id
 * @property string $invoice_number
 * @property InvoiceStatus $status
 * @property string $source
 * @property bool $has_dispute
 * @property int<0, max> $amount_cents
 * @property string $currency
 * @property CarbonImmutable $due_date
 * @property CarbonImmutable $issued_at
 * @property ?CarbonImmutable $paid_at
 * @property ?string $payhere_transaction_id
 * @property ?CarbonImmutable $failed_at
 * @property int<0, max> $failure_count
 * @property ?string $last_failure_code
 * @property ?CarbonImmutable $voided_at
 * @property ?string $voided_by
 * @property ?string $void_reason
 * @property ?string $void_source
 * @property ?CarbonImmutable $refunded_at
 * @property int<0, max>|null $refund_amount_cents
 * @property ?string $payhere_refund_transaction_id
 * @property ?string $refund_reason
 * @property ?string $refund_source
 * @property string $recipient_name
 * @property string $recipient_email
 * @property array<string, mixed>|null $recipient_billing_address
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?string $created_by
 * @property ?string $updated_by
 *                               the owning tenant always exists
 * @property-read Collection<int, InvoiceLineItem> $lineItems
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The entity lives outside the Database\Factories<->App\Models naming
     * convention, so the factory is bound explicitly (UC-1-017 precedent).
     */
    protected static function newFactory(): InvoiceFactory
    {
        return InvoiceFactory::new();
    }

    /**
     * @return HasMany<InvoiceLineItem, $this>
     */
    public function lineItems(): HasMany
    {
        return $this->hasMany(InvoiceLineItem::class)->orderBy('sort_order');
    }

    /**
     * The owning tenant — the admin read (UC-1-122) presents its summary
     * alongside the invoice.
     *
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected $fillable = [
        'id',
        'company_id',
        'subscription_id',
        'invoice_number',
        'status',
        'source',
        'has_dispute',
        'amount_cents',
        'currency',
        'due_date',
        'issued_at',
        'paid_at',
        'payhere_transaction_id',
        'failed_at',
        'failure_count',
        'last_failure_code',
        'voided_at',
        'voided_by',
        'void_reason',
        'void_source',
        'refunded_at',
        'refund_amount_cents',
        'payhere_refund_transaction_id',
        'refund_reason',
        'refund_source',
        'recipient_name',
        'recipient_email',
        'recipient_billing_address',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'status' => InvoiceStatus::class,
        'has_dispute' => 'boolean',
        'amount_cents' => 'integer',
        'refund_amount_cents' => 'integer',
        'failure_count' => 'integer',
        'due_date' => 'immutable_date',
        'issued_at' => 'immutable_datetime',
        'paid_at' => 'immutable_datetime',
        'failed_at' => 'immutable_datetime',
        'voided_at' => 'immutable_datetime',
        'refunded_at' => 'immutable_datetime',
        'recipient_billing_address' => 'array',
    ];

    public function amountInCurrency(int $amountCents): string
    {
        return $this->currency.' '.number_format($amountCents / 100, 2);
    }
}
