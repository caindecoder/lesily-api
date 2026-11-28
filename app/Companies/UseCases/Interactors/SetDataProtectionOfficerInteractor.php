<?php

namespace App\Companies\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\UseCases\Audit\CompanyAudit;
use App\Companies\UseCases\Audit\CompanyChange;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Entities\CompanyDataProtectionOfficer;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\UseCases\Commands\SetDataProtectionOfficerCommand;

/**
 * The owner or an admin records or replaces the company's data protection officer
 * (UC-1-146); the same values again record nothing.
 */
class SetDataProtectionOfficerInteractor
{
    public function __construct(protected readonly CompanyAudit $companyAudit) {}

    public function execute(SetDataProtectionOfficerCommand $setDataProtectionOfficerCommand, RequestOrigin $requestOrigin): CompanyDataProtectionOfficer
    {
        $companyId = $setDataProtectionOfficerCommand->company->getKey();
        /** @var string $setBy users are UUID-keyed (HasUuids) */
        $setBy = $setDataProtectionOfficerCommand->setBy->getKey();

        DB::transaction(function () use ($setDataProtectionOfficerCommand, $companyId, $setBy, $requestOrigin): void {
            $companyDataProtectionOfficer = CompanyDataProtectionOfficer::query()->where('company_id', $companyId)->lockForUpdate()->first();
            $fieldChanges = $setDataProtectionOfficerCommand->changesFrom($companyDataProtectionOfficer);

            if ($fieldChanges->isEmpty()) {
                return;
            }

            CompanyAggregate::retrieve($companyId)->setDataProtectionOfficer($setDataProtectionOfficerCommand, $setBy)->persist();

            $this->companyAudit->changed(CompanyChange::dataProtectionOfficerSetOf($setDataProtectionOfficerCommand->company, $fieldChanges), $setDataProtectionOfficerCommand->setBy, $requestOrigin);
        });

        return CompanyDataProtectionOfficer::query()->where('company_id', $companyId)->sole();
    }
}
