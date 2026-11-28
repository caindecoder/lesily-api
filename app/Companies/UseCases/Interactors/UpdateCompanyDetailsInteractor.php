<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Companies\Entities\CompanySettings;
use App\Companies\Aggregates\SettingsBaseline;
use App\Companies\UseCases\Audit\CompanyAudit;
use App\Companies\UseCases\Audit\CompanyChange;
use App\Foundation\AuditTrail\Values\FieldChanges;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\UseCases\Commands\UpdateCompanyCommand;

/**
 * Update a company's editable details (UC-1-033). The delivery gates run upstream
 * (auth.company membership + permission:companies.update) and the command whitelist
 * already refused immutable/unknown fields. The settings row is read under its lock
 * so the aggregate decides against the company's current own values (UC-1-058).
 */
class UpdateCompanyDetailsInteractor
{
    public function __construct(protected readonly CompanyAudit $companyAudit) {}

    public function execute(UpdateCompanyCommand $updateCompanyCommand, User $actor, RequestOrigin $requestOrigin): Company
    {
        $company = $updateCompanyCommand->company;
        /** @var string $actorId users are UUID-keyed (HasUuids) */
        $actorId = $actor->getKey();

        DB::transaction(function () use ($company, $updateCompanyCommand, $actor, $actorId, $requestOrigin): void {
            $companySettings = CompanySettings::query()
                ->where('company_id', $company->getKey())
                ->lockForUpdate()
                ->sole();
            $settingsBaseline = SettingsBaseline::of($companySettings);
            $company->refresh();
            $changes = $this->changesOf($updateCompanyCommand, $companySettings, $settingsBaseline);

            CompanyAggregate::retrieve($company->getKey())
                ->updateDetails($updateCompanyCommand, $settingsBaseline, $actorId)
                ->persist();

            $company->refresh();

            foreach ($changes as $companyChange) {
                $this->companyAudit->changed($companyChange, $actor, $requestOrigin);
            }
        });

        return $company;
    }

    /**
     * Each kind of change with the values that applied before and after it.
     *
     * @return list<CompanyChange>
     */
    protected function changesOf(UpdateCompanyCommand $updateCompanyCommand, CompanySettings $companySettings, SettingsBaseline $settingsBaseline): array
    {
        $company = $updateCompanyCommand->company;
        $sent = $updateCompanyCommand->settingsSent();
        $ownValues = $settingsBaseline->ownValueChanges($sent);
        $changes = [
            CompanyChange::detailsOf($company, FieldChanges::between(
                ['name' => $company->name],
                $updateCompanyCommand->name === null ? [] : ['name' => $updateCompanyCommand->name],
            )),
            CompanyChange::settingsOf($company, FieldChanges::between(
                $this->valuesThatApplied($companySettings, array_keys($ownValues)),
                $ownValues,
            )),
        ];

        foreach ($settingsBaseline->settingsFollowingAgain($sent) as $resettableSetting) {
            $changes[] = CompanyChange::resetOf($company, $companySettings, $resettableSetting);
        }

        return $changes;
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    protected function valuesThatApplied(CompanySettings $companySettings, array $columns): array
    {
        $values = [];

        foreach ($columns as $column) {
            $values[$column] = $companySettings->valueThatApplies($column);
        }

        return $values;
    }
}
