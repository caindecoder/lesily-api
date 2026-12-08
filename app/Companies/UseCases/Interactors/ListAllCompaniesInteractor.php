<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Companies\Enums\CompanyStatus;
use Illuminate\Database\Eloquent\Builder;
use App\Foundation\Billing\Enums\BillingPlan;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\UseCases\Commands\ListAllCompaniesCommand;

class ListAllCompaniesInteractor
{
    /**
     * @return LengthAwarePaginator<int, Company>
     */
    public function execute(ListAllCompaniesCommand $listAllCompaniesCommand, User $platformAdmin, RequestOrigin $requestOrigin): LengthAwarePaginator
    {
        return DB::transaction(function () use ($listAllCompaniesCommand, $platformAdmin, $requestOrigin): LengthAwarePaginator {
            $companies = Company::query()
                ->with('ownerAccount:id,name,email')
                ->when($listAllCompaniesCommand->plan, fn (Builder $builder, BillingPlan $billingPlan) => $builder->where('current_billing_plan', $billingPlan))
                ->when($listAllCompaniesCommand->status, fn (Builder $builder, CompanyStatus $companyStatus) => $builder->where('status', $companyStatus))
                ->when($listAllCompaniesCommand->country, fn (Builder $builder, string $country) => $builder->where('country', $country))
                ->when($listAllCompaniesCommand->search, fn (Builder $builder, string $search) => $this->matching($builder, $search))
                ->latest()
                ->orderByDesc('id')
                ->paginate(perPage: $listAllCompaniesCommand->perPage ?? 15, page: $listAllCompaniesCommand->page ?? 1);

            $this->recordView($this->queryContextOf($listAllCompaniesCommand, $companies), $platformAdmin, $requestOrigin);

            return $companies;
        });
    }

    /**
     * @param  Builder<Company>  $companies
     */
    protected function matching(Builder $companies, string $search): void
    {
        $pattern = '%'.addcslashes($search, '%_\\').'%';

        $companies->where(fn (Builder $builder) => $builder
            ->where('name', 'like', $pattern)
            ->orWhere('br_number', 'like', $pattern)
            ->orWhere('epf_number', 'like', $pattern)
            ->orWhereHas('ownerAccount', fn (Builder $builder) => $builder->where('email', 'like', $pattern)));
    }

    /**
     * @param  LengthAwarePaginator<int, Company>  $companies
     * @return array<string, mixed>
     */
    protected function queryContextOf(ListAllCompaniesCommand $listAllCompaniesCommand, LengthAwarePaginator $companies): array
    {
        return array_filter([
            'filters' => array_filter([
                'plan' => $listAllCompaniesCommand->plan?->value,
                'status' => $listAllCompaniesCommand->status?->value,
                'country' => $listAllCompaniesCommand->country,
            ], fn (?string $value): bool => $value !== null),
            'search' => $listAllCompaniesCommand->search,
            'result_count' => count($companies->items()),
            'page' => $companies->currentPage(),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $queryContext
     */
    protected function recordView(array $queryContext, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'event_class' => 'CompanyListViewed',
            'subject_type' => AuditSubjectType::CompanyList,
            'action' => AuditAction::CompanyListViewed,
            'description' => 'Platform admin viewed a page of the company list.',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->boundedUserAgent(),
            'request_id' => $requestOrigin->boundedRequestId(),
            'metadata' => $queryContext,
            'severity' => 'info',
            'recorded_at' => now(),
        ]);
    }
}
