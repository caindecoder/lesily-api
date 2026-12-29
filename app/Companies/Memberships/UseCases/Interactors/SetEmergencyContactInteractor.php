<?php

namespace App\Companies\Memberships\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\Entities\CompanyUser;
use Illuminate\Database\Eloquent\Builder;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\Auth\Aggregates\User as UserAggregate;
use App\Companies\Memberships\UseCases\Audit\MembershipAudit;
use App\Companies\Memberships\UseCases\Commands\UpdateEmergencyContactCommand;

/**
 * The owner replaces their emergency contact for one company (UC-1-029).
 */
class SetEmergencyContactInteractor
{
    public function __construct(protected readonly MembershipAudit $membershipAudit) {}

    public function execute(UpdateEmergencyContactCommand $updateEmergencyContactCommand, RequestOrigin $requestOrigin): CompanyUser
    {
        DB::transaction(function () use ($updateEmergencyContactCommand, $requestOrigin): void {
            $companyUser = $this->membershipOf($updateEmergencyContactCommand)->lockForUpdate()->sole();
            $setEmergencyContactCommand = $updateEmergencyContactCommand->contact();
            $fieldChanges = $setEmergencyContactCommand->changesFrom($companyUser);

            if ($fieldChanges->isEmpty()) {
                return;
            }

            UserAggregate::retrieve($updateEmergencyContactCommand->setBy->getKey())
                ->setEmergencyContact($updateEmergencyContactCommand->company->getKey(), $setEmergencyContactCommand)
                ->persist();

            $this->membershipAudit->emergencyContactSet($companyUser, $fieldChanges, $requestOrigin);
        });

        return $this->membershipOf($updateEmergencyContactCommand)->sole();
    }

    /** @return Builder<CompanyUser> */
    protected function membershipOf(UpdateEmergencyContactCommand $updateEmergencyContactCommand): Builder
    {
        return CompanyUser::query()
            ->where('company_id', $updateEmergencyContactCommand->company->getKey())
            ->where('user_id', $updateEmergencyContactCommand->setBy->getKey());
    }
}
