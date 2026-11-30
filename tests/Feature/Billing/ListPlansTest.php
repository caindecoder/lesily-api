<?php

namespace Tests\Feature\Billing;

use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * UC-1-042 (partial — plan-picker read, slice-plans-billing T1).
 * GET /api/v1/plans — permission-gated (billing.view), enum-derived static
 * catalog, non-paginated {data: [...]} shape, no minimums (R9).
 */
class ListPlansTest extends BillingTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        // Error-path tests must exercise the production render path (the
        // bootstrap catch-all behaves differently under debug — amendment M).
        config(['app.debug' => false]);

        $this->makeFreeTierCompany();
    }

    // Sad
    // payroll_officer is listed because an older seed wrongly granted it billing.view
    #[Test]
    #[DataProvider('provideDeniedRoles')]
    public function when_role_without_billing_view_requests_plans_then_role_insufficient(string $roleCode): void
    {
        // Given a company member whose role lacks billing.view
        $member = $this->memberWithRole($roleCode);

        // When they request the plan catalog
        $response = $this->viewPlansAs($member, $this->company);

        // Then the request is refused naming the missing grant
        $this->assertRoleInsufficient($response, 'billing.view');
    }

    // The plan catalog is deliberately not public, unlike LeaveDates
    #[Test]
    public function when_request_has_no_token_then_unauthenticated(): void
    {
        // Given an existing company and no authenticated session
        // When a guest requests the plan catalog
        $response = $this->getJson('/api/v1/plans', ['X-Company-Context' => $this->company->getKey()]);

        // Then the request is rejected as unauthenticated
        $this->assertUnauthenticated($response);
    }

    // The company-scope gate runs before the permission gate, so the owner's own grants do not help
    #[Test]
    public function when_actor_uses_foreign_company_context_then_company_access_denied(): void
    {
        // Given an owner of Company A and a foreign Company B
        $foreignCompany = Company::factory()->create();

        // When they request the plan catalog under Company B's context
        $response = $this->viewPlansAs($this->owner, $foreignCompany);

        // Then company access is denied
        $this->assertCompanyAccessDenied($response);
    }

    // Edge
    // The trial company is the catalog's main consumer, and its billing plan is null during the trial
    #[Test]
    public function when_member_of_trial_company_requests_plans_then_catalog_returned(): void
    {
        // Given the owner of the company, put on trial (no billing plan set)
        $this->putOnTrial($this->company, CarbonImmutable::now()->addDays(30));

        // When they request the plan catalog
        $response = $this->viewPlansAs($this->owner, $this->company);

        // Then the SAME full-priced catalog a paid company sees is returned
        // (payload identity, not just shape — pr-test-analyzer 4a)
        $this->assertFullCatalogWithPrices($response);
    }

    // Happy
    #[Test]
    #[DataProvider('provideViewingRoles')]
    public function when_role_with_billing_view_requests_plans_then_catalog_returned(string $roleCode): void
    {
        // Given a company member whose seeded role holds billing.view
        $member = $this->memberWithRole($roleCode);

        // When they request the plan catalog
        $response = $this->viewPlansAs($member, $this->company);

        // Then the full four-tier catalog is returned
        $this->assertCatalogReturned($response);
    }

    // The five-user minimum lives only in the terms, so the exact JSON proves it is never advertised
    #[Test]
    public function when_owner_requests_plans_then_full_catalog_with_prices_returned(): void
    {
        // Given an owner of a company
        // When they request the plan catalog
        $response = $this->viewPlansAs($this->owner, $this->company);

        // Then the exact four-tier contract is returned
        $this->assertFullCatalogWithPrices($response);
    }

    /**
     * The catalog matches the designed contract exactly — nothing extra leaks
     * (no minimums, no pagination meta), every price is the §10 figure in
     * LKR integer cents, annual is null where no annual option exists.
     */
    protected function assertFullCatalogWithPrices(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertExactJson(['data' => [
            [
                'code' => 'free',
                'label' => 'Free',
                'features' => [],
                'monthly_price_cents' => 0,
                'annual_price_cents' => null,
                'currency' => 'LKR',
            ],
            [
                'code' => 'starter',
                'label' => 'Starter',
                'features' => ['employee_directory', 'google_oauth'],
                'monthly_price_cents' => 35000,
                'annual_price_cents' => null,
                'currency' => 'LKR',
            ],
            [
                'code' => 'pro',
                'label' => 'Pro',
                'features' => ['employee_directory', 'google_oauth', 'two_factor_auth', 'audit_log_search'],
                'monthly_price_cents' => 60000,
                'annual_price_cents' => 51000,
                'currency' => 'LKR',
            ],
            [
                'code' => 'enterprise',
                'label' => 'Enterprise',
                'features' => ['employee_directory', 'google_oauth', 'two_factor_auth', 'audit_log_search', 'audit_log_export'],
                'monthly_price_cents' => 75000,
                'annual_price_cents' => 60000,
                'currency' => 'LKR',
            ],
        ]]);
    }
}
