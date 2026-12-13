<?php

namespace App\Compliance\Dsar\UseCases\Commands;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;
use App\Compliance\Dsar\Entities\DsarRequestRecord;

class ReviewDsarRequestAsAdminCommand extends Data
{
    public function __construct(
        #[WithCast(ModelCast::class, DsarRequestRecord::class)]
        public DsarRequestRecord $dsarRequest,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
