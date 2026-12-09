<?php

namespace App\Companies\UseCases\Commands;

use Spatie\LaravelData\Data;
use App\Companies\Entities\Company;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;

class RevealOwnerEmergencyContactCommand extends Data
{
    public function __construct(
        #[WithCast(ModelCast::class, Company::class)]
        public Company $company,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
