<?php

namespace App\Companies\Memberships\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\Entities\CompanyUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\DeadlockException;
use App\Foundation\Database\LockContention;
use App\Foundation\Auth\UseCases\TokenRevoker;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Memberships\Aggregates\UserMembership;
use App\Companies\Memberships\UseCases\Audit\MembershipAudit;
use App\Companies\Memberships\Exceptions\SelfRemovalBlockedException;
use App\Companies\Memberships\Exceptions\OwnerRemovalBlockedException;
use App\Companies\Memberships\Exceptions\MembershipContentionException;
use App\Companies\Memberships\UseCases\Commands\RemoveUserFromCompanyCommand;

/**
 * Remove a member from the company (UC-1-024). Guards live here at the
 * interactor seam (the aggregate is guardless — cd-users §5): the company-scoped
 * lookup hides unknown/cross-tenant/removed ids as 404. The lookup locks the
 * pivot row inside the transaction so the owner-guard decides against live
 * state, not a snapshot a concurrent owner-writer can invalidate (OQ-1-158).
 */
class RemoveUserFromCompanyInteractor
{
    public function __construct(
        private TokenRevoker $tokenRevoker,
        protected readonly MembershipAudit $membershipAudit,
    ) {}

    public function execute(RemoveUserFromCompanyCommand $removeUserFromCompanyCommand, RequestOrigin $requestOrigin): void
    {
        try {
            $this->executeLocked($removeUserFromCompanyCommand, $requestOrigin);
        } catch (DeadlockException $deadlockException) {
            throw new MembershipContentionException($deadlockException);
        } catch (QueryException $queryException) {
            throw LockContention::caused($queryException)
                ? new MembershipContentionException($queryException)
                : $queryException;
        }
    }

    protected function executeLocked(RemoveUserFromCompanyCommand $removeUserFromCompanyCommand, RequestOrigin $requestOrigin): void
    {
        DB::transaction(function () use ($removeUserFromCompanyCommand, $requestOrigin): void {
            $companyUser = CompanyUser::query()
                ->where('company_id', $removeUserFromCompanyCommand->company->getKey())
                ->whereKey($removeUserFromCompanyCommand->membershipId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($companyUser->user_id === $removeUserFromCompanyCommand->removedBy->getKey()) {
                throw new SelfRemovalBlockedException;
            }

            if ($companyUser->role()->where('code', 'owner')->exists()) {
                throw new OwnerRemovalBlockedException;
            }

            UserMembership::retrieve($companyUser->getKey())
                ->remove($removeUserFromCompanyCommand)
                ->persist();

            // D6 coarse account-level session kill (inline in the tx): revoking
            // ALL the removed member's tokens logs them out everywhere — the
            // company-scoped token refinement is a declared future fix.
            $this->tokenRevoker->revokeAllForUserExcept($companyUser->user()->sole(), null);

            $this->membershipAudit->removed($companyUser, $removeUserFromCompanyCommand->removedBy, $requestOrigin);
        });
    }
}
