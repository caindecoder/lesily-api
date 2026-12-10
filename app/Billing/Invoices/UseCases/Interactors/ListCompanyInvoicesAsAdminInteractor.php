<?php

namespace App\Billing\Invoices\UseCases\Interactors;

use App\Models\User;
use Carbon\CarbonPeriod;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use App\Billing\Invoices\Entities\Invoice;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Billing\Invoices\UseCases\Repositories\InvoiceRepositoryInterface;
use App\Billing\Invoices\UseCases\Commands\ListCompanyInvoicesAsAdminCommand;

class ListCompanyInvoicesAsAdminInteractor
{
    public function __construct(private readonly InvoiceRepositoryInterface $invoiceRepository) {}

    /**
     * @return LengthAwarePaginator<int, Invoice>
     */
    public function execute(ListCompanyInvoicesAsAdminCommand $listCompanyInvoicesAsAdminCommand, User $platformAdmin, RequestOrigin $requestOrigin): LengthAwarePaginator
    {
        return DB::transaction(function () use ($listCompanyInvoicesAsAdminCommand, $platformAdmin, $requestOrigin): LengthAwarePaginator {
            $company = $listCompanyInvoicesAsAdminCommand->company;
            $invoices = $this->invoiceRepository->listForCompany($company->getKey(), $listCompanyInvoicesAsAdminCommand);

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
                'metadata' => [
                    'filters' => $this->filtersOf($listCompanyInvoicesAsAdminCommand),
                    'result_count' => count($invoices->items()),
                    'page' => $invoices->currentPage(),
                ],
                'severity' => 'info',
                'recorded_at' => now(),
            ]);

            return $invoices;
        });
    }

    /**
     * @return array<string, int|string>
     */
    protected function filtersOf(ListCompanyInvoicesAsAdminCommand $listCompanyInvoicesAsAdminCommand): array
    {
        return array_filter([
            'status' => $listCompanyInvoicesAsAdminCommand->status?->value,
            'within' => $this->withinOf($listCompanyInvoicesAsAdminCommand->within),
            'min_amount' => $listCompanyInvoicesAsAdminCommand->minAmount,
            'max_amount' => $listCompanyInvoicesAsAdminCommand->maxAmount,
            'sort' => $listCompanyInvoicesAsAdminCommand->sort,
        ], fn (int|string|null $value): bool => $value !== null);
    }

    protected function withinOf(?CarbonPeriod $carbonPeriod): ?string
    {
        if ($carbonPeriod === null) {
            return null;
        }

        /** @var CarbonInterface $endDate */
        $endDate = $carbonPeriod->getEndDate();

        return $carbonPeriod->getStartDate()->format('Y-m-d').','.$endDate->format('Y-m-d');
    }
}
