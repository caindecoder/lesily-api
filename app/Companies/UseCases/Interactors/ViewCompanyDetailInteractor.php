<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\UseCases\Commands\ViewCompanyDetailCommand;

class ViewCompanyDetailInteractor
{
    public function execute(ViewCompanyDetailCommand $viewCompanyDetailCommand, User $platformAdmin, RequestOrigin $requestOrigin): Company
    {
        return DB::transaction(function () use ($viewCompanyDetailCommand, $platformAdmin, $requestOrigin): Company {
            $company = Company::query()
                ->with(['memberships.user:id,name,email', 'memberships.role:id,code,name'])
                ->whereKey($viewCompanyDetailCommand->company->getKey())
                ->sole();
            $company->setRelation('memberships', $company->memberships->sortBy([['user.name', 'asc'], ['user.email', 'asc']])->values());

            $this->recordView($company, $platformAdmin, $requestOrigin);

            return $company;
        });
    }

    protected function recordView(Company $company, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $company->getKey(),
            'event_class' => 'CompanyViewed',
            'subject_type' => AuditSubjectType::Company,
            'subject_id' => $company->getKey(),
            'action' => AuditAction::CompanyViewed,
            'description' => 'Platform admin viewed a company.',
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
