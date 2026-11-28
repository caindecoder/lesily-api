<?php

namespace App\Companies\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\Entities\CompanySettings;
use App\Companies\Aggregates\SettingsBaseline;
use App\Companies\UseCases\Audit\CompanyAudit;
use App\Companies\UseCases\Audit\CompanyChange;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\UseCases\Commands\ResetCompanySettingCommand;

/**
 * Reset one company setting to its country's default (UC-1-058).
 */
class ResetCompanySettingInteractor
{
    public function __construct(protected readonly CompanyAudit $companyAudit) {}

    public function execute(ResetCompanySettingCommand $resetCompanySettingCommand, RequestOrigin $requestOrigin): void
    {
        /** @var string $resetBy users are UUID-keyed (HasUuids) */
        $resetBy = $resetCompanySettingCommand->resetBy->getKey();

        DB::transaction(function () use ($resetCompanySettingCommand, $resetBy, $requestOrigin): void {
            $companySettings = CompanySettings::query()
                ->where('company_id', $resetCompanySettingCommand->company->getKey())
                ->lockForUpdate()
                ->sole();
            $settingsBaseline = SettingsBaseline::of($companySettings);

            CompanyAggregate::retrieve($resetCompanySettingCommand->company->getKey())
                ->resetSetting($resetCompanySettingCommand->setting, $settingsBaseline, $resetBy)
                ->persist();

            if ($settingsBaseline->hasOwnValue($resetCompanySettingCommand->setting)) {
                $this->companyAudit->changed(CompanyChange::resetOf($resetCompanySettingCommand->company, $companySettings, $resetCompanySettingCommand->setting), $resetCompanySettingCommand->resetBy, $requestOrigin);
            }
        });
    }
}
