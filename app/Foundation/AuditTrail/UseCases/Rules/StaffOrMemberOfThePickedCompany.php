<?php

namespace App\Foundation\AuditTrail\UseCases\Rules;

use Closure;
use App\Companies\Entities\Company;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use App\Foundation\RolesPermissions\Services\PlatformAdminAllowlist;

/**
 * Who acted, as the staff page offers it: all Lesily staff, one of them, or a member of the picked company.
 */
class StaffOrMemberOfThePickedCompany implements DataAwareRule, ValidationRule
{
    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! in_array($value, $this->offeredIds(), true)) {
            $fail("The {$attribute} filter must be all Lesily staff, one of them, or a member of the picked company.");
        }
    }

    /**
     * @return list<string>
     */
    protected function offeredIds(): array
    {
        $staffIds = [MemberOrLesilySupport::LESILY_SUPPORT, ...app(PlatformAdminAllowlist::class)->userIds()];
        $companyId = $this->data['company'] ?? null;

        return is_string($companyId) ? [...$staffIds, ...array_keys(Company::memberNamesOf($companyId))] : $staffIds;
    }
}
