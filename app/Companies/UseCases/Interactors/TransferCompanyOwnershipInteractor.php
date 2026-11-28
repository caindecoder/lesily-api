<?php

namespace App\Companies\UseCases\Interactors;

use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Companies\Entities\CompanyUser;
use App\Companies\Enums\TransferSource;
use Illuminate\Database\QueryException;
use Illuminate\Database\DeadlockException;
use App\Foundation\Database\LockContention;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Exceptions\StaleOwnershipException;
use App\Companies\Exceptions\TargetNotMemberException;
use App\Companies\Memberships\UseCases\Audit\RoleChange;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\Exceptions\SelfTransferBlockedException;
use App\Companies\Memberships\UseCases\Audit\MembershipAudit;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\UseCases\Commands\TransferCompanyOwnershipCommand;

/**
 * Owns the ownership-transfer transaction (UC-1-028 + the UC-1-093 admin
 * dispatch / spec §4): row locks first, live re-validation under them, then
 * the event-sourced swap. Guards live here at the interactor seam — the
 * aggregate is guardless (T2/cd-users precedent), and the company-scoped
 * locked lookup decides against live state, not a snapshot a concurrent
 * owner-writer can invalidate (OQ-1-158). Both guards compare against the
 * caller-declared EXPECTED owner: the routine path expects its own actor,
 * the admin path expects the owner the case was opened about — never the
 * acting admin.
 */
class TransferCompanyOwnershipInteractor
{
    public function __construct(protected readonly MembershipAudit $membershipAudit) {}

    public function execute(TransferCompanyOwnershipCommand $transferCompanyOwnershipCommand, string $expectedOwnerUserId, RequestOrigin $requestOrigin): CompanyUser
    {
        if ($transferCompanyOwnershipCommand->newOwnerUserId === $expectedOwnerUserId) {
            throw new SelfTransferBlockedException;
        }

        try {
            return $this->executeLocked($transferCompanyOwnershipCommand, $expectedOwnerUserId, $requestOrigin);
        } catch (DeadlockException $deadlockException) {
            throw new OwnershipTransferContentionException($deadlockException);
        } catch (QueryException $queryException) {
            throw LockContention::caused($queryException)
                ? new OwnershipTransferContentionException($queryException)
                : $queryException;
        }
    }

    protected function executeLocked(TransferCompanyOwnershipCommand $transferCompanyOwnershipCommand, string $expectedOwnerUserId, RequestOrigin $requestOrigin): CompanyUser
    {
        $company = $transferCompanyOwnershipCommand->company;

        return DB::transaction(function () use ($company, $transferCompanyOwnershipCommand, $expectedOwnerUserId, $requestOrigin): CompanyUser {
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedCompany->owner_id !== $expectedOwnerUserId) {
                throw new StaleOwnershipException;
            }

            $memberships = $this->lockedMemberships($company, [$lockedCompany->owner_id, $transferCompanyOwnershipCommand->newOwnerUserId]);
            $targetCompanyUser = $memberships[$transferCompanyOwnershipCommand->newOwnerUserId] ?? null;

            if ($targetCompanyUser === null) {
                throw new TargetNotMemberException;
            }

            $outgoingCompanyUser = $memberships[$lockedCompany->owner_id];
            $outgoingRoleCode = $outgoingCompanyUser->role()->sole()->code;
            $targetRoleCode = $targetCompanyUser->role()->sole()->code;

            CompanyAggregate::retrieve($company->getKey())
                ->transferOwnership($transferCompanyOwnershipCommand, $lockedCompany->owner_id)
                ->persist();

            $actorRoleCode = $transferCompanyOwnershipCommand->source === TransferSource::Admin ? AuditEntry::STAFF_ROLE_CODE : $outgoingRoleCode;
            $roleChanges = [
                new RoleChange($outgoingCompanyUser, $outgoingRoleCode, $company->getKey(), $actorRoleCode),
                new RoleChange($targetCompanyUser, $targetRoleCode, $company->getKey(), $actorRoleCode),
            ];

            foreach ($roleChanges as $roleChange) {
                $this->membershipAudit->roleChanged($roleChange, $transferCompanyOwnershipCommand->transferredBy, $requestOrigin);
            }

            return $targetCompanyUser->refresh();
        });
    }

    /**
     * Lock the pivot rows in ascending user-id order (the s169 lock-order
     * rule). Same-company transfers are already serialized by the companies
     * row lock above; the deterministic order removes any reliance on that —
     * insurance for future writers that skip the companies lock.
     *
     * @param  array<int, string>  $userIds
     * @return array<string, CompanyUser> keyed by user_id
     */
    protected function lockedMemberships(Company $company, array $userIds): array
    {
        $memberships = [];

        foreach (collect($userIds)->sort()->values() as $userId) {
            $companyUser = CompanyUser::query()
                ->where('company_id', $company->getKey())
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($companyUser !== null) {
                $memberships[$userId] = $companyUser;
            }
        }

        return $memberships;
    }
}
