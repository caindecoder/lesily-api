<?php

namespace App\Foundation\AuditTrail\UseCases\Commands;

use Illuminate\Validation\Rule;
use App\Companies\Entities\Company;
use Spatie\LaravelData\Attributes\WithCast;
use App\Foundation\UseCases\Casts\ModelCast;
use Spatie\LaravelData\Casts\BuiltinTypeCast;
use App\Foundation\UseCases\Attributes\OpaqueString;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Spatie\LaravelData\Support\Validation\ValidationContext;
use App\Foundation\AuditTrail\UseCases\Rules\StaffOrMemberOfThePickedCompany;

class ListAuditTrailAsAdminCommand extends ListAuditTrailCommand
{
    #[WithCast(ModelCast::class, Company::class)]
    public ?Company $company = null;

    #[WithCast(BuiltinTypeCast::class, 'bool')]
    public ?bool $platformOnly = null;

    #[OpaqueString('lesily_support, a staff member or a member of the picked company; anyone else is refused')]
    public ?string $actor = null;

    #[OpaqueString('names a row of any subject type; an id with no rows lists nothing')]
    public ?string $subjectId = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...parent::rules($context),
            'company' => ['prohibited_if:platformOnly,true', 'filled', 'sometimes', 'uuid', Rule::exists('companies', 'id')],
            'platformOnly' => ['filled', 'sometimes', Rule::in(['true', 'false'])],
            'actor' => ['filled', 'sometimes', 'bail', 'string', new StaffOrMemberOfThePickedCompany],
            // No 'sometimes': it would skip an absent subject type, so required_with could never fire.
            'subject_type' => ['required_with:subjectId', 'filled', 'string', Rule::enum(AuditSubjectType::class)],
            'subjectId' => ['filled', 'sometimes', 'uuid'],
        ];
    }
}
