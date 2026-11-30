<?php

namespace Tests\Feature\Companies;

use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use App\Companies\Enums\CompanyStatus;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Billing\Enums\BillingPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\CountryConfig\Entities\Country;

/**
 * UC-1-032 View Company Details + the R8 CompanyContextResolver route-param
 * extension (slice-companies Task 5). GET /api/v1/companies/{companyId} —
 * param-first company resolution, membership + permission gated, exact
 * CompanyResource contract (B7 deferrals locked out by shape).
 */
class ViewCompanyDetailsTest extends CompaniesTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();

        // Error-path tests must exercise the production render path (the
        // bootstrap catch-all behaves differently under debug — amendment M).
        config(['app.debug' => false]);
    }

    // Sad
    #[Test]
    public function when_unauthenticated_then_company_details_request_rejected(): void
    {
        // Given an existing company and no authenticated session

        // When a guest requests its details
        $response = $this->viewCompanyDetailsAsGuest($this->company->getKey());

        // Then the request is rejected as unauthenticated
        $this->assertUnauthenticated($response);
    }

    // The URL company is authoritative; a resolver honouring the header would answer for the wrong one
    #[Test]
    public function when_member_requests_another_companys_details_then_company_access_denied(): void
    {
        // Given a member of Company A holding a foreign Company B's id
        $otherCompany = Company::factory()->create();

        // When they request Company B's details under their own company context
        $response = $this->viewCompanyDetails($this->member, $otherCompany->getKey(), context: $this->company->getKey());

        // Then company access is denied
        $this->assertCompanyAccessDenied($response);
    }

    // A valid context header cannot rescue an unknown URL company, and existence is not leaked
    #[Test]
    #[DataProvider('provideUnknownCompanyIds')]
    public function when_requested_company_is_unknown_then_resource_not_found(string $companyId): void
    {
        // Given a member of a real company

        // When they request details for an unknown company id under their own context
        $response = $this->viewCompanyDetails($this->member, $companyId, context: $this->company->getKey());

        // Then the resource is not found
        $this->assertResourceNotFound($response);
    }

    // Manager is the only seeded role without companies.view
    #[Test]
    public function when_manager_requests_company_details_then_role_insufficient(): void
    {
        // Given a manager-role member of a company
        $actor = $this->aCompanyMember($this->company, 'manager');

        // When they request their own company's details
        $response = $this->viewCompanyDetails($actor, $this->company->getKey());

        // Then the read is refused for the missing companies.view grant
        $this->assertRoleInsufficient($response, 'companies.view');
    }

    // Edge
    // A switcher can leave a stale context header behind; the URL company still wins
    #[Test]
    public function when_company_context_disagrees_with_requested_company_then_requested_company_returned(): void
    {
        // Given a member of Company B only, still carrying Company A's context header
        $otherCompany = Company::factory()->create();

        // When they request Company B's details under Company A's stale context
        $response = $this->viewCompanyDetails($this->member, $this->company->getKey(), context: $otherCompany->getKey());

        // Then Company B's details are returned
        $response->assertOk();
        $response->assertJsonPath('data.id', $this->company->getKey());
    }

    // Routes with the company in the URL need no context header
    #[Test]
    public function when_no_company_context_accompanies_the_request_then_requested_company_returned(): void
    {
        // Given a member of a company

        // When they request its details with no context header
        $response = $this->viewCompanyDetails($this->member, $this->company->getKey());

        // Then the company's details are returned
        $response->assertOk();
        $response->assertJsonPath('data.id', $this->company->getKey());
    }

    #[Test]
    public function when_the_country_value_changes_then_a_following_company_shows_the_new_value(): void
    {
        // Given the owner of a company that follows Sri Lanka, whose working week becomes six days
        Country::query()->where('code', 'LK')->update(['working_days_per_week' => 6]);

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then the company shows Sri Lanka's new working week
        $response->assertOk();
        $response->assertJsonPath('data.settings.working_days_per_week', 6);
    }

    #[Test]
    public function when_the_company_is_in_another_country_then_the_details_show_that_countrys_values(): void
    {
        // Given the owner of a company that follows a stored country other than Sri Lanka
        $country = Country::factory()->create();
        $this->company->update(['country' => $country->code]);

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then the settings are that country's
        $response->assertOk();
        $response->assertJsonPath('data.settings.timezone', $country->timezone);
        $response->assertJsonPath('data.settings.currency', $country->currency);
    }

    #[Test]
    public function when_the_company_has_its_own_value_then_the_details_show_it_rather_than_the_country_value(): void
    {
        // Given the owner of a company with its own six-day week, while Sri Lanka's becomes four days
        $this->giveOwnSettings($this->company);
        Country::query()->where('code', 'LK')->update(['working_days_per_week' => 4]);

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then the company's own values are shown
        $response->assertOk();
        $response->assertJsonPath('data.settings.working_days_per_week', 6);
        $response->assertJsonPath('data.settings.timezone', 'Asia/Singapore');
    }

    #[Test]
    public function when_the_companys_country_has_no_row_then_the_following_settings_are_empty(): void
    {
        // Given the owner of a following company whose country row is removed
        Country::query()->delete();

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then every setting is empty
        $this->assertDetailsShowSettings($response, [
            'timezone' => null,
            'currency' => null,
            'locale_default' => null,
            'fiscal_year_start_month' => null,
            'working_days_per_week' => null,
            'default_work_hours_per_day' => null,
        ]);
    }

    // A trial-expired company is read-only, yet its details must stay viewable
    #[Test]
    public function when_owner_views_a_trial_expired_company_then_details_carry_no_plan(): void
    {
        // Given the owner of a trial-expired company
        $this->company->update(['status' => CompanyStatus::TrialExpired, 'current_billing_plan' => null]);

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then the details render with no plan and no trial expiry
        $response->assertExactJson(['data' => $this->expectedCompanyDetails($this->company)]);
        $response->assertJsonPath('data.plan', null);
    }

    // Happy
    // Owner is left out here; the exact-contract test covers it
    #[Test]
    #[DataProvider('provideViewingRoles')]
    public function when_role_holds_companies_view_then_company_details_returned(string $roleCode): void
    {
        // Given a member under a companies.view-holding role
        $member = $this->memberWithRole($roleCode);

        // When they request their company's details
        $response = $this->viewCompanyDetails($member, $this->company->getKey());

        // Then the details are returned
        $response->assertOk();
        $response->assertJsonPath('data.id', $this->company->getKey());
    }

    // The exact match keeps employee_count, legal_hold and owner_id off the wire
    #[Test]
    public function when_owner_views_company_details_then_complete_details_returned(): void
    {
        // Given the owner of a Pro company mid-trial
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->company->update(['name' => 'Acme Pvt Ltd', 'trial_ends_at' => now()->addDays(12)->toImmutable()]);

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then the complete details are returned — and nothing more
        $response->assertExactJson(['data' => $this->expectedCompanyDetails($this->company)]);
    }

    #[Test]
    public function when_the_company_follows_its_country_then_the_details_show_the_country_values(): void
    {
        // Given the owner of a Sri Lankan company that follows its country

        // When they view the company details
        $response = $this->viewCompanyDetails($this->owner, $this->company->getKey());

        // Then the settings are Sri Lanka's
        $this->assertDetailsShowSettings($response, [
            'timezone' => 'Asia/Colombo',
            'currency' => 'LKR',
            'locale_default' => 'en',
            'fiscal_year_start_month' => 4,
            'working_days_per_week' => 5,
            'default_work_hours_per_day' => 8,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnknownCompanyIds(): array
    {
        return [
            'nonexistent uuid' => ['0193abcd-0000-7000-8000-000000000000'],
            'garbage string' => ['not-a-company-id'],
            'numeric value' => ['12345'],
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function assertDetailsShowSettings(TestResponse $response, array $settings): void
    {
        $response->assertOk();
        $this->assertSame($settings, $response->json('data.settings'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideViewingRoles(): array
    {
        return [
            'admin' => ['admin'],
            'hr officer' => ['hr_officer'],
            'payroll officer' => ['payroll_officer'],
            'auditor' => ['auditor'],
            'employee' => ['employee'],
        ];
    }
}
