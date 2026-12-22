<?php

namespace App\Companies\UseCases\Commands;

use Illuminate\Validation\Rule;
use Spatie\LaravelData\Attributes\MapInputName;
use App\Foundation\UseCases\Commands\QueryCommand;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Foundation\UseCases\Attributes\OpaqueString;
use Spatie\LaravelData\Support\Validation\ValidationContext;

class ReviewOwnershipTransferCaseQueueCommand extends QueryCommand
{
    /**
     * @var list<string>
     */
    protected const array QUERY_KEY_WHITELIST = ['status', 'company_id', 'page', 'per_page'];

    public ?OwnershipTransferCaseStatus $status = null;

    #[MapInputName('company_id')]
    #[OpaqueString('a list filter; an unknown value yields an empty list')]
    public ?string $companyId = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(ValidationContext $context): array
    {
        // filled: an empty string skips every non-implicit rule (OQ-1-163) —
        // only an implicit rule can refuse '' at this seam. Listed first so
        // its removal stays test-visible and the empty-value message leads.
        return [
            ...parent::rules($context),
            'status' => ['filled', 'sometimes', 'string', Rule::enum(OwnershipTransferCaseStatus::class)],
            'company_id' => ['filled', 'sometimes', 'uuid'],
        ];
    }
}
