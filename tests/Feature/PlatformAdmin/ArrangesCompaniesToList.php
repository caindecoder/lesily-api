<?php

namespace Tests\Feature\PlatformAdmin;

use App\Companies\Entities\Company;
use App\Companies\Enums\CompanyStatus;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Foundation\CountryConfig\Entities\Country;

trait ArrangesCompaniesToList
{
    protected const int PAGE_SIZE = 15;

    protected const string OTHER_COMPANY_NAME = 'Fabrikam';

    /**
     * @return array<string, list<string>>
     */
    public static function provideFilteredFields(): array
    {
        return [
            'plan' => ['plan'],
            'status' => ['status'],
            'country' => ['country'],
        ];
    }

    protected function aCompanyOwnedByTheAdmin(): Company
    {
        $this->travelTo(now()->addDay());
        $company = Company::factory()->named(self::OTHER_COMPANY_NAME)->onTrial()->ownedBy($this->admin)->create();
        $this->attachMember($company, $this->admin, $this->seededRole('owner'));
        $this->travelBack();

        return $company;
    }

    protected function contosoAloneMatching(string $filteredField): string
    {
        return match ($filteredField) {
            'plan' => $this->enterpriseContosoBesideATrial(),
            'status' => $this->expiredContosoBesideATrial(),
            default => $this->contosoBesideAnotherCountry(),
        };
    }

    protected function enterpriseContosoBesideATrial(): string
    {
        $this->company->update(['current_billing_plan' => BillingPlan::Enterprise]);
        Company::factory()->onTrial()->create();

        return BillingPlan::Enterprise->value;
    }

    protected function expiredContosoBesideATrial(): string
    {
        $this->company->update(['status' => CompanyStatus::TrialExpired]);
        Company::factory()->onTrial()->create();

        return CompanyStatus::TrialExpired->value;
    }

    protected function contosoBesideAnotherCountry(): string
    {
        Company::factory()->inCountry(Country::factory()->create())->create();

        return $this->company->country;
    }
}
