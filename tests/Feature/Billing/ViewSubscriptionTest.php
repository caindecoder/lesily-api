<?php

namespace Tests\Feature\Billing;

use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Billing\Enums\Addon;
use App\Foundation\Billing\Enums\BillingPlan;
use PHPUnit\Framework\Attributes\DataProvider;

class ViewSubscriptionTest extends BillingTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    public function when_guest_requests_subscription_then_unauthenticated(): void
    {
        // Given no authenticated user

        // When the subscription is requested without a token
        $response = $this->viewSubscriptionAsGuest();

        // Then the request is rejected as unauthenticated
        $this->assertUnauthenticated($response);
    }

    #[Test]
    #[DataProvider('provideDeniedRoles')]
    public function when_role_lacks_billing_view_then_subscription_is_refused(string $roleCode): void
    {
        // Given a company member whose role lacks billing.view
        $member = $this->memberWithRole($roleCode);

        // When they request the subscription state
        $response = $this->viewSubscriptionAs($member, $this->company);

        // Then the request is refused naming the missing grant
        $this->assertRoleInsufficient($response, 'billing.view');
    }

    // The company-scope gate runs before the permission gate, so the owner's own grants never help
    #[Test]
    public function when_company_context_is_foreign_then_access_is_denied(): void
    {
        // Given an owner of Company A and a foreign Company B
        $foreignCompany = Company::factory()->create();

        // When they request the subscription state under Company B's context
        $response = $this->viewSubscriptionAs($this->owner, $foreignCompany);

        // Then company access is denied
        $this->assertCompanyAccessDenied($response);
    }

    // Edge
    // The plan stays null until the company chooses one; it is never guessed
    #[Test]
    public function when_company_is_in_trial_then_plan_is_null_with_trial_countdown(): void
    {
        // Given an owner of a trial company, 30 days from expiry, no plan chosen
        $this->travelTo('2026-06-01 00:00:00');
        $company = Company::factory()->withoutPlan()->create();
        $owner = $this->aCompanyMember($company, 'owner');
        $subscription = $this->aTrialSubscriptionFor($company, CarbonImmutable::now()->addDays(30));

        // When they request the subscription state
        $response = $this->viewSubscriptionAs($owner, $company);

        // Then the trial state is reported with a null plan and the exact countdown
        $this->assertExactSubscriptionContract($response, [
            'id' => $subscription->getKey(),
            'status' => 'trial',
            'plan' => null,
            'trial_ends_at' => '2026-07-01T00:00:00.000000Z',
            'add_ons' => [],
            'cancelled_at' => null,
            'ended_source' => null,
            'billing_cycle' => null,
            'period_start' => null,
            'period_end' => null,
            'next_charge_at' => null,
            'payment_method_summary' => null,
            'past_due_status' => null,
        ]);
    }

    // The only state today in which cancelled_at and ended_source carry real values
    #[Test]
    public function when_company_settled_on_free_after_trial_then_cancellation_is_reported(): void
    {
        // Given an owner of a Free-plan company whose trial expired yesterday
        $this->travelTo('2026-06-01 00:00:00');
        $company = Company::factory()->onPlan(BillingPlan::Free)->create();
        $owner = $this->aCompanyMember($company, 'owner');
        $subscription = $this->anEndedTrialSubscriptionFor($company, CarbonImmutable::now()->subDay());

        // When they request the subscription state
        $response = $this->viewSubscriptionAs($owner, $company);

        // Then the Free plan is reported alongside the expired trial's cancellation
        $this->assertExactSubscriptionContract($response, [
            'id' => $subscription->getKey(),
            'status' => 'cancelled',
            'plan' => 'free',
            'trial_ends_at' => '2026-05-31T00:00:00.000000Z',
            'add_ons' => [],
            'cancelled_at' => '2026-06-01T00:00:00.000000Z',
            'ended_source' => 'trial-expired',
            'billing_cycle' => null,
            'period_start' => null,
            'period_end' => null,
            'next_charge_at' => null,
            'payment_method_summary' => null,
            'past_due_status' => null,
        ]);
    }

    // The ready-made company's row exists first, so an unscoped fetch would return it instead
    #[Test]
    public function when_user_belongs_to_multiple_companies_then_only_context_company_is_reported(): void
    {
        // Given a user owning trial Company A and the ready-made Company B (B's subscription projected first)
        $this->travelTo('2026-06-01 00:00:00');
        $otherCompany = Company::factory()->withoutPlan()->create();
        $otherCompany->users()->attach($this->owner, ['role_id' => $this->seededRole('owner')->getKey()]);
        $this->aConsentRecordedBy($this->owner, $otherCompany);
        $otherSubscription = $this->aTrialSubscriptionFor($otherCompany, CarbonImmutable::now()->addDays(10));

        // When they request the subscription state under Company A's context
        $response = $this->viewSubscriptionAs($this->owner, $otherCompany);

        // Then only Company A's subscription state is reported
        $this->assertExactSubscriptionContract($response, [
            'id' => $otherSubscription->getKey(),
            'status' => 'trial',
            'plan' => null,
            'trial_ends_at' => '2026-06-11T00:00:00.000000Z',
            'add_ons' => [],
            'cancelled_at' => null,
            'ended_source' => null,
            'billing_cycle' => null,
            'period_start' => null,
            'period_end' => null,
            'next_charge_at' => null,
            'payment_method_summary' => null,
            'past_due_status' => null,
        ]);
    }

    // Happy
    #[Test]
    #[DataProvider('provideViewingRoles')]
    public function when_viewing_role_requests_subscription_then_billing_state_is_returned(string $roleCode): void
    {
        // Given a company member whose seeded role holds billing.view
        $member = $this->memberWithRole($roleCode);

        // When they request the subscription state
        $response = $this->viewSubscriptionAs($member, $this->company);

        // Then the full 13-key contract shape is returned
        $this->assertSubscriptionShapeReturned($response);
    }

    // An exact payload match, so no future payment field or admin-only column can leak
    #[Test]
    public function when_owner_views_pro_company_with_addon_then_full_billing_contract_returned(): void
    {
        // Given an owner of a Pro company holding the Template Engine add-on, mid-trial
        $this->travelTo('2026-06-01 00:00:00');
        $company = Company::factory()->onPlan(BillingPlan::Pro)->withAddon(Addon::TemplateEngine)->create();
        $owner = $this->aCompanyMember($company, 'owner');
        $subscription = $this->aTrialSubscriptionFor($company, CarbonImmutable::now()->addDays(12));

        // When they request the subscription state
        $response = $this->viewSubscriptionAs($owner, $company);

        // Then the exact 13-key contract is returned
        $this->assertExactSubscriptionContract($response, [
            'id' => $subscription->getKey(),
            'status' => 'trial',
            'plan' => 'pro',
            'trial_ends_at' => '2026-06-13T00:00:00.000000Z',
            'add_ons' => ['template_engine'],
            'cancelled_at' => null,
            'ended_source' => null,
            'billing_cycle' => null,
            'period_start' => null,
            'period_end' => null,
            'next_charge_at' => null,
            'payment_method_summary' => null,
            'past_due_status' => null,
        ]);
    }
}
