<?php

namespace App\Billing\Invoices\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Billing\Invoices\UseCases\Commands\ListCompanyInvoicesAsAdminCommand;

class ListCompanyInvoicesAsAdminInteractor
{
    /**
     * @return LengthAwarePaginator<int, mixed>
     */
    public function execute(ListCompanyInvoicesAsAdminCommand $listCompanyInvoicesAsAdminCommand, User $platformAdmin, RequestOrigin $requestOrigin): LengthAwarePaginator
    {
        return DB::transaction(function () use ($listCompanyInvoicesAsAdminCommand, $platformAdmin, $requestOrigin): LengthAwarePaginator {
            $company = $listCompanyInvoicesAsAdminCommand->company;

            AuditEntry::query()->create([
                'company_id' => $company->getKey(),
                'event_class' => 'InvoiceListViewed',
                'subject_type' => AuditSubjectType::Company,
                'subject_id' => $company->getKey(),
                'action' => AuditAction::InvoiceListViewed,
                'description' => 'Platform admin viewed a company\'s invoice list.',
                'actor_user_id' => $platformAdmin->getKey(),
                'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
                'actor_label' => $platformAdmin->name,
                'ip_address' => $requestOrigin->ip,
                'user_agent' => $requestOrigin->boundedUserAgent(),
                'request_id' => $requestOrigin->boundedRequestId(),
                'severity' => 'info',
                'recorded_at' => now(),
            ]);

            return new LengthAwarePaginator([], 0, 15);
        });
    }
}
