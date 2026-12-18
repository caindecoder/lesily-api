<?php

namespace App\Foundation\AuditTrail\UseCases\Commands;

use Illuminate\Validation\Rule;
use App\Companies\Entities\Company;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;
use Spatie\LaravelData\Casts\BuiltinTypeCast;
use Spatie\LaravelData\Support\Validation\ValidationContext;

class ListAuditTrailAsAdminCommand extends ListAuditTrailCommand
{
    #[WithCast(ModelCast::class, Company::class)]
    public ?Company $company = null;

    #[WithCast(BuiltinTypeCast::class, 'bool')]
    public ?bool $platformOnly = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...parent::rules($context),
            'company' => ['prohibited_if:platformOnly,true', 'filled', 'sometimes', 'uuid', Rule::exists('companies', 'id')],
            'platformOnly' => ['filled', 'sometimes', Rule::in(['true', 'false'])],
        ];
    }
}
