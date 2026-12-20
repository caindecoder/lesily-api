<?php

namespace App\Billing\Invoices\Entities;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Immutable invoice line item (ERD-1-04) — inserted with its parent invoice by
 * InvoiceProjector on InvoiceCreated, never updated (corrections = void + new
 * invoice). created_at only; amount_cents is signed (proration credits).
 *
 * @property string $id
 * @property string $company_id
 * @property string $invoice_id
 * @property string $description
 * @property numeric-string $quantity
 * @property int<0, max> $unit_price_cents
 * @property int $amount_cents
 * @property string $currency
 * @property string $line_type
 * @property ?string $reference_id
 * @property ?string $reference_type
 * @property ?CarbonImmutable $period_start
 * @property ?CarbonImmutable $period_end
 * @property int<0, max> $sort_order
 * @property ?Carbon $created_at
 */
class InvoiceLineItem extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'id',
        'company_id',
        'invoice_id',
        'description',
        'quantity',
        'unit_price_cents',
        'amount_cents',
        'currency',
        'line_type',
        'reference_id',
        'reference_type',
        'period_start',
        'period_end',
        'sort_order',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price_cents' => 'integer',
        'amount_cents' => 'integer',
        'sort_order' => 'integer',
        'period_start' => 'immutable_datetime',
        'period_end' => 'immutable_datetime',
    ];
}
