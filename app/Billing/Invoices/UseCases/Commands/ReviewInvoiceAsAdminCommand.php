<?php

namespace App\Billing\Invoices\UseCases\Commands;

use Spatie\LaravelData\Data;
use App\Billing\Invoices\Entities\Invoice;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;

class ReviewInvoiceAsAdminCommand extends Data
{
    public function __construct(
        #[WithCast(ModelCast::class, Invoice::class)]
        public Invoice $invoice,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
