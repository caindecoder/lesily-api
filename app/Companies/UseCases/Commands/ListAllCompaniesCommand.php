<?php

namespace App\Companies\UseCases\Commands;

use Illuminate\Validation\Rule;
use App\Companies\Enums\CompanyStatus;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Foundation\UseCases\Commands\QueryCommand;
use App\Foundation\UseCases\Attributes\OpaqueString;
use Spatie\LaravelData\Support\Validation\ValidationContext;

class ListAllCompaniesCommand extends QueryCommand
{
    /**
     * @var list<string>
     */
    protected const array QUERY_KEY_WHITELIST = ['plan', 'status', 'country', 'search', 'page', 'per_page'];

    public ?BillingPlan $plan = null;

    public ?CompanyStatus $status = null;

    #[OpaqueString('an open set - the seeded countries')]
    public ?string $country = null;

    public ?string $search = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...parent::rules($context),
            'plan' => ['filled', 'sometimes', 'string', Rule::enum(BillingPlan::class)],
            'status' => ['filled', 'sometimes', 'string', Rule::enum(CompanyStatus::class)],
            'country' => ['filled', 'sometimes', 'string', Rule::exists('countries', 'code')],
            'search' => ['filled', 'sometimes', 'string', 'max:255'],
        ];
    }
}
