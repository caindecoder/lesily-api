<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\CompanyUser;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\UseCases\Commands\RevealOwnerEmergencyContactCommand;
use App\Companies\Memberships\UseCases\Repositories\CompanyUserRepositoryInterface;

class RevealOwnerEmergencyContactInteractor
{
    public function __construct(protected CompanyUserRepositoryInterface $companyUserRepository) {}

    public function execute(RevealOwnerEmergencyContactCommand $revealOwnerEmergencyContactCommand, User $platformAdmin, RequestOrigin $requestOrigin): CompanyUser
    {
        $company = $revealOwnerEmergencyContactCommand->company;

        return DB::transaction(function () use ($company, $platformAdmin, $requestOrigin): CompanyUser {
            $companyUser = $this->companyUserRepository->findWithEmergencyContact($company->getKey(), $company->owner_id)
                ?? throw (new ModelNotFoundException)->setModel(CompanyUser::class);

            $this->recordReveal($companyUser, $platformAdmin, $requestOrigin);

            return $companyUser;
        });
    }

    protected function recordReveal(CompanyUser $companyUser, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $companyUser->company_id,
            'event_class' => 'EmergencyContactViewed',
            'subject_type' => AuditSubjectType::User,
            'subject_id' => $companyUser->user_id,
            'action' => AuditAction::EmergencyContactViewed,
            'description' => 'Platform admin viewed the owner\'s emergency contact.',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->boundedUserAgent(),
            'request_id' => $requestOrigin->boundedRequestId(),
            'metadata' => null,
            'severity' => 'info',
            'recorded_at' => now(),
        ]);
    }
}
