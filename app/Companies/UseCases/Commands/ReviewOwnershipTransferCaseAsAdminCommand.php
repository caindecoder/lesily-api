<?php

namespace App\Companies\UseCases\Commands;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;
use App\Companies\Entities\OwnershipTransferCase;

class ReviewOwnershipTransferCaseAsAdminCommand extends Data
{
    public function __construct(
        #[WithCast(ModelCast::class, OwnershipTransferCase::class)]
        public OwnershipTransferCase $case,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
