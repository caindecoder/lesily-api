<?php

namespace App\Companies\Projectors;

use App\Companies\Entities\CompanySettings;
use App\Companies\Events\CompanySettingReset;
use App\Companies\Events\CompanySettingsCreated;
use App\Companies\Events\CompanySettingsUpdated;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * Mirrors the settings events into the `company_settings` read model (ERD-1-02) —
 * a narrow listener, deliberately separate from CompanyProjector (CD-1-02).
 */
class CompanySettingsProjector extends Projector
{
    public function onCompanySettingsCreated(CompanySettingsCreated $companySettingsCreated): void
    {
        CompanySettings::query()->create([
            'id' => $companySettingsCreated->settingsId,
            'company_id' => $companySettingsCreated->companyId,
            'timezone' => $companySettingsCreated->timezone,
            'currency' => $companySettingsCreated->currency,
            'locale_default' => $companySettingsCreated->localeDefault,
            'fiscal_year_start_month' => $companySettingsCreated->fiscalYearStartMonth,
            'working_days_per_week' => $companySettingsCreated->workingDaysPerWeek,
            'default_work_hours_per_day' => $companySettingsCreated->defaultWorkHoursPerDay,
        ]);
    }

    public function onCompanySettingsUpdated(CompanySettingsUpdated $companySettingsUpdated): void
    {
        // Partial update: only the submitted (non-null) fields are written, so an
        // untouched setting keeps its value (the event carries null for the rest).
        $changes = array_filter([
            'timezone' => $companySettingsUpdated->timezone,
            'fiscal_year_start_month' => $companySettingsUpdated->fiscalYearStartMonth,
            'working_days_per_week' => $companySettingsUpdated->workingDaysPerWeek,
            'default_work_hours_per_day' => $companySettingsUpdated->defaultWorkHoursPerDay,
        ], static fn ($value): bool => $value !== null);

        CompanySettings::query()->where('company_id', $companySettingsUpdated->aggregateRootUuid())
            ->update($changes);
    }

    public function onCompanySettingReset(CompanySettingReset $companySettingReset): void
    {
        CompanySettings::query()->where('company_id', $companySettingReset->aggregateRootUuid())
            ->update([$companySettingReset->setting => null]);
    }
}
