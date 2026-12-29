<?php

namespace App\Companies\Memberships\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\Entities\CompanyUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\DeadlockException;
use App\Foundation\Database\LockContention;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Memberships\Aggregates\UserMembership;
use App\Companies\Memberships\UseCases\Audit\RoleChange;
use App\Companies\Memberships\UseCases\Audit\MembershipAudit;
use App\Companies\Memberships\Exceptions\MembershipContentionException;
use App\Companies\Memberships\Exceptions\OwnerTransferRequiredException;
use App\Companies\Memberships\Exceptions\SelfRoleChangeBlockedException;
use App\Companies\Memberships\UseCases\Commands\ChangeMembershipRoleCommand;

/**
 * Change a membership's role (UC-1-023). Guards live here at the interactor
 * seam (the aggregate is guardless — cd-users §5, s112 rulings): the
 * company-scoped lookup hides unknown/cross-tenant/removed ids as 404, the
 * self and owner-target checks reject with their 422 codes, and the role-code
 * whitelist already ran at the command boundary (R-D). The lookup locks the
 * pivot row inside the transaction so the owner-guard decides against live
 * state, not a snapshot a concurrent owner-writer can invalidate (OQ-1-158).
 */
class ChangeMembershipRoleInteractor
{
    public function __construct(protected readonly MembershipAudit $membershipAudit) {}

    public function execute(ChangeMembershipRoleCommand $changeMembershipRoleCommand, RequestOrigin $requestOrigin): CompanyUser
    {
        try {
            return $this->executeLocked($changeMembershipRoleCommand, $requestOrigin);
        } catch (DeadlockException $deadlockException) {
            throw new MembershipContentionException($deadlockException);
        } catch (QueryException $queryException) {
            throw LockContention::caused($queryException)
                ? new MembershipContentionException($queryException)
                : $queryException;
        }
    }

    protected function executeLocked(ChangeMembershipRoleCommand $changeMembershipRoleCommand, RequestOrigin $requestOrigin): CompanyUser
    {
        return DB::transaction(function () use ($changeMembershipRoleCommand, $requestOrigin): CompanyUser {
            $companyUser = CompanyUser::query()
                ->where('company_id', $changeMembershipRoleCommand->company->getKey())
                ->whereKey($changeMembershipRoleCommand->membershipId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($companyUser->user_id === $changeMembershipRoleCommand->changedBy->getKey()) {
                throw new SelfRoleChangeBlockedException;
            }

            if ($companyUser->role()->where('code', 'owner')->exists()) {
                throw new OwnerTransferRequiredException;
            }

            $toRole = Role::query()->where('code', $changeMembershipRoleCommand->roleCode)->sole();
            /** @var string $toRoleId roles are UUID-keyed (HasUuids) */
            $toRoleId = $toRole->getKey();

            if ($companyUser->role_id === $toRoleId) {
                return $companyUser;
            }

            $fromRoleCode = $companyUser->role()->sole()->code;

            UserMembership::retrieve($companyUser->getKey())
                ->changeRole($changeMembershipRoleCommand, $companyUser->role_id, $toRoleId)
                ->persist();

            $this->membershipAudit->roleChanged(new RoleChange($companyUser, $fromRoleCode, $companyUser->getKey()), $changeMembershipRoleCommand->changedBy, $requestOrigin);

            return $companyUser;
        });
    }
}
