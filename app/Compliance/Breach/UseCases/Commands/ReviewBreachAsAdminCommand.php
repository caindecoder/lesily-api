<?php

namespace App\Compliance\Breach\UseCases\Commands;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;
use App\Compliance\Breach\Entities\BreachIncidentRecord;

class ReviewBreachAsAdminCommand extends Data
{
    public function __construct(
        #[WithCast(ModelCast::class, BreachIncidentRecord::class)]
        public BreachIncidentRecord $breachIncident,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
