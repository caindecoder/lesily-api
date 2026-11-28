<?php

namespace App\Companies\UseCases\Audit;

use App\Companies\Entities\Company;
use App\Companies\Enums\ResettableSetting;
use App\Companies\Entities\CompanySettings;
use App\Companies\Events\CompanySettingReset;
use App\Companies\Events\CompanyDetailsUpdated;
use App\Companies\Events\CompanySettingsUpdated;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Values\FieldChanges;
use App\Companies\Events\CompanyDataProtectionOfficerSet;
use App\Companies\Events\CompanyDataProtectionOfficerRemoved;

/**
 * One kind of change a company update made — its details, its own settings, or one
 * setting put back on the country default — with the event that recorded it.
 */
readonly class CompanyChange
{
    /** @param class-string $eventClass */
    private function __construct(
        public Company $company,
        public AuditAction $auditAction,
        public string $eventClass,
        public FieldChanges $fieldChanges,
        public ?ResettableSetting $resettableSetting = null,
    ) {}

    public static function detailsOf(Company $company, FieldChanges $fieldChanges): self
    {
        return new self($company, AuditAction::CompanyDetailsUpdated, CompanyDetailsUpdated::class, $fieldChanges);
    }

    public static function settingsOf(Company $company, FieldChanges $fieldChanges): self
    {
        return new self($company, AuditAction::CompanySettingsUpdated, CompanySettingsUpdated::class, $fieldChanges);
    }

    public static function dataProtectionOfficerSetOf(Company $company, FieldChanges $fieldChanges): self
    {
        return new self($company, AuditAction::DataProtectionOfficerSet, CompanyDataProtectionOfficerSet::class, $fieldChanges);
    }

    public static function dataProtectionOfficerRemovedOf(Company $company, FieldChanges $fieldChanges): self
    {
        return new self($company, AuditAction::DataProtectionOfficerRemoved, CompanyDataProtectionOfficerRemoved::class, $fieldChanges);
    }

    /**
     * A setting put back on its country's default: its own value → the country's.
     */
    public static function resetOf(Company $company, CompanySettings $companySettings, ResettableSetting $resettableSetting): self
    {
        return new self($company, AuditAction::CompanySettingReset, CompanySettingReset::class, FieldChanges::between(
            [$resettableSetting->value => $companySettings->getAttribute($resettableSetting->value)],
            [$resettableSetting->value => $companySettings->countryDefault($resettableSetting->value)],
        ), $resettableSetting);
    }
}
