<?php

namespace App\Companies\UseCases\Interactors;

use Closure;
use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Companies\Enums\CompanyStatus;
use Illuminate\Database\QueryException;
use App\Companies\Values\PlatformCounts;
use App\Foundation\Billing\Enums\BillingPlan;

class ViewPlatformDashboardInteractor
{
    public function execute(): PlatformCounts
    {
        $viewedAt = CarbonImmutable::now();
        $signups = $this->countOrNothing('signups', fn (): array => $this->signups($viewedAt));

        return new PlatformCounts(
            $signups['signups'] ?? null,
            $signups['recent'] ?? null,
            $this->countOrNothing('companies by status', fn (): array => $this->companiesByStatus()),
            $this->countOrNothing('companies by plan', fn (): array => $this->companiesByPlan()),
            $this->countOrNothing('people in a company', fn (): int => DB::table('company_user')->whereNull('deleted_at')->distinct()->count('user_id')),
            $this->countOrNothing('accounts', fn (): int => User::query()->count()),
            $this->countOrNothing('trials ending soon', fn (): int => $this->trialsEndingSoon($viewedAt)),
        );
    }

    protected function countOrNothing(string $figure, Closure $read): mixed
    {
        try {
            return $read();
        } catch (QueryException $queryException) {
            report(new RuntimeException("Platform count {$figure} could not be read.", previous: $queryException));

            return null;
        }
    }

    /**
     * @return array{signups: int, recent: int}
     */
    protected function signups(CarbonImmutable $viewedAt): array
    {
        /** @var object{signups: int, recent: string|null} $stdClass */
        $stdClass = Company::query()->toBase()
            ->selectRaw('count(*) as signups, sum(case when created_at >= ? then 1 else 0 end) as recent', [$viewedAt->subDays(30)])
            ->sole();

        // MySQL returns a sum as a decimal string, and null over no rows.
        return ['signups' => $stdClass->signups, 'recent' => (int) $stdClass->recent];
    }

    /**
     * @return array<string, int>
     */
    protected function companiesByStatus(): array
    {
        /** @var array<string, int> $companiesPerStatus */
        $companiesPerStatus = Company::query()->toBase()->groupBy('status')->selectRaw('status, count(*) as companies')->pluck('companies', 'status')->all();

        return collect(CompanyStatus::cases())
            ->mapWithKeys(fn (CompanyStatus $companyStatus): array => [$companyStatus->value => $companiesPerStatus[$companyStatus->value] ?? 0])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    protected function companiesByPlan(): array
    {
        /** @var array<string, int> $companiesPerPlan */
        $companiesPerPlan = Company::query()->toBase()->groupBy('current_billing_plan')->selectRaw('current_billing_plan, count(*) as companies')->pluck('companies', 'current_billing_plan')->all();

        // pluck() keys a null plan as ''.
        return ['none' => $companiesPerPlan[''] ?? 0] + collect(BillingPlan::cases())
            ->mapWithKeys(fn (BillingPlan $billingPlan): array => [$billingPlan->value => $companiesPerPlan[$billingPlan->value] ?? 0])
            ->all();
    }

    protected function trialsEndingSoon(CarbonImmutable $viewedAt): int
    {
        return Company::query()
            ->where('status', CompanyStatus::Trial)
            ->where('trial_ends_at', '>', $viewedAt)
            ->where('trial_ends_at', '<=', $viewedAt->addDays(7))
            ->count();
    }
}
