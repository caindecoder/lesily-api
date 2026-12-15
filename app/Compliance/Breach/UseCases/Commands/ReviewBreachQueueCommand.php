<?php

namespace App\Compliance\Breach\UseCases\Commands;

use Illuminate\Validation\Rule;
use App\Compliance\Breach\Enums\BreachStage;
use Spatie\LaravelData\Attributes\MapInputName;
use App\Foundation\UseCases\Commands\QueryCommand;
use App\Foundation\UseCases\Attributes\OpaqueString;
use Spatie\LaravelData\Support\Validation\ValidationContext;

class ReviewBreachQueueCommand extends QueryCommand
{
    /**
     * @var list<string>
     */
    protected const array QUERY_KEY_WHITELIST = ['stage', 'company_id', 'page', 'per_page'];

    public ?BreachStage $stage = null;

    #[MapInputName('company_id')]
    #[OpaqueString('a list filter; an unknown value yields an empty list')]
    public ?string $companyId = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...parent::rules($context),
            'stage' => ['filled', 'sometimes', 'string', Rule::enum(BreachStage::class)],
            'company_id' => ['filled', 'sometimes', 'uuid'],
        ];
    }
}
