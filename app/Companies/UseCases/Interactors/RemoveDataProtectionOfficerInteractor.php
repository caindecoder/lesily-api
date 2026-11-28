<?php

namespace App\Companies\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\UseCases\Audit\CompanyAudit;
use App\Companies\UseCases\Audit\CompanyChange;
use App\Foundation\AuditTrail\Values\FieldChanges;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Entities\CompanyDataProtectionOfficer;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\UseCases\Commands\RemoveDataProtectionOfficerCommand;

/**
 * The owner or an admin removes the company's data protection officer (UC-1-146
 * alt 3c); with none recorded nothing is recorded (alt 3d).
 */
class RemoveDataProtectionOfficerInteractor
{
    public function __construct(protected readonly CompanyAudit $companyAudit) {}

    public function execute(RemoveDataProtectionOfficerCommand $removeDataProtectionOfficerCommand, RequestOrigin $requestOrigin): void
    {
        $companyId = $removeDataProtectionOfficerCommand->company->getKey();
        /** @var string $removedBy users are UUID-keyed (HasUuids) */
        $removedBy = $removeDataProtectionOfficerCommand->removedBy->getKey();

        DB::transaction(function () use ($removeDataProtectionOfficerCommand, $companyId, $removedBy, $requestOrigin): void {
            $companyDataProtectionOfficer = CompanyDataProtectionOfficer::query()->where('company_id', $companyId)->lockForUpdate()->first();

            if ($companyDataProtectionOfficer === null) {
                return;
            }

            CompanyAggregate::retrieve($companyId)->removeDataProtectionOfficer($removedBy)->persist();

            $contact = $companyDataProtectionOfficer->contact();
            $fieldChanges = FieldChanges::between($contact, array_map(static fn (): null => null, $contact), array_keys($contact));
            $this->companyAudit->changed(CompanyChange::dataProtectionOfficerRemovedOf($removeDataProtectionOfficerCommand->company, $fieldChanges), $removeDataProtectionOfficerCommand->removedBy, $requestOrigin);
        });
    }
}
