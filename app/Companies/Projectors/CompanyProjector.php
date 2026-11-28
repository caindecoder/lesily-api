<?php

namespace App\Companies\Projectors;

use App\Companies\Enums\CompanyStatus;
use App\Companies\Entities\CompanyUser;
use App\Companies\Events\CompanyCreated;
use App\Companies\Events\CompanyTrialExpired;
use App\Companies\Events\CompanyDetailsUpdated;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Companies\Events\CompanyOwnershipTransferred;
use App\Companies\Entities\Company as CompanyReadModel;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * Mirrors the Company aggregate's lifecycle events into the `companies` read
 * model (ERD-1-02). A new company opens a 30-day trial with no plan yet — the
 * plan is set later, on CompanySubscribed (CD-1-02).
 */
class CompanyProjector extends Projector
{
    public function onCompanyCreated(CompanyCreated $companyCreated): void
    {
        $company = CompanyReadModel::query()->create([
            'id' => $companyCreated->aggregateRootUuid(),
            'name' => $companyCreated->name,
            'br_number' => $companyCreated->brNumber,
            'epf_number' => $companyCreated->epfNumber,
            'country' => $companyCreated->country,
            'owner_id' => $companyCreated->ownerUserId,
            'status' => CompanyStatus::Trial,
            'trial_ends_at' => $companyCreated->trialEndsAt,
        ]);

        // The owner's membership pivot lands with the company genesis: the FK
        // chain (users → companies → company_user) makes CompanyCreated — which
        // carries ownerUserId — the earliest event where both ends exist (slice
        // C1/C4 placement confirmed at the #04 pre-flight). The 'owner' role comes
        // from the seeded UC-1-136 catalog (deploy precondition).
        $company->users()->attach($companyCreated->ownerUserId, [
            'role_id' => Role::query()->where('code', 'owner')->sole()->getKey(),
        ]);
    }

    public function onCompanyTrialExpired(CompanyTrialExpired $companyTrialExpired): void
    {
        CompanyReadModel::query()->findOrFail($companyTrialExpired->aggregateRootUuid())
            ->update(['status' => CompanyStatus::TrialExpired]);
    }

    public function onCompanyDetailsUpdated(CompanyDetailsUpdated $companyDetailsUpdated): void
    {
        CompanyReadModel::query()->whereKey($companyDetailsUpdated->aggregateRootUuid())
            ->update(['name' => $companyDetailsUpdated->name]);
    }

    /**
     * The dual-representation swap in ONE arm (spec §4): the owner column and
     * both company_user role rows move together, so they can never diverge.
     * Roles resolved by seeded code (genesis parity); withTrashed for replay
     * fidelity (MembershipProjector parity).
     */
    public function onCompanyOwnershipTransferred(CompanyOwnershipTransferred $companyOwnershipTransferred): void
    {
        $companyId = $companyOwnershipTransferred->aggregateRootUuid();

        CompanyReadModel::query()->whereKey($companyId)
            ->update(['owner_id' => $companyOwnershipTransferred->newOwnerUserId]);

        CompanyUser::withTrashed()
            ->where('company_id', $companyId)
            ->where('user_id', $companyOwnershipTransferred->previousOwnerUserId)
            ->update(['role_id' => Role::query()->where('code', 'admin')->sole()->getKey()]);

        CompanyUser::withTrashed()
            ->where('company_id', $companyId)
            ->where('user_id', $companyOwnershipTransferred->newOwnerUserId)
            ->update(['role_id' => Role::query()->where('code', 'owner')->sole()->getKey()]);
    }
}
