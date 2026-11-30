<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use App\Companies\Enums\CompanyStatus;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Foundation\Billing\Enums\BillingPlan;

class ListMyCompaniesTest extends AuthTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    public function when_request_has_no_token_then_unauthenticated(): void
    {
        // Given no authenticated token

        // When the companies list is requested
        $response = $this->getJson('/api/v1/me/companies');

        // Then the Sanctum guard rejects it
        $this->assertUnauthenticated($response);
    }

    // Edge
    // SoftDeletes does not reach pivot-table reads, so the query must filter deleted_at itself
    #[Test]
    public function when_membership_was_removed_then_that_company_absent_from_list(): void
    {
        // Given the employee, live in Contoso, with a removed membership in Beta
        $this->aRemovedMembership(Company::factory()->named('Beta')->create(), $this->member);

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then only Contoso is listed — the removed Beta membership is absent
        $this->assertCompaniesListed($response, ['Contoso']);
    }

    // An account-level read has no company context, so own-only is the tenant boundary
    #[Test]
    public function when_other_users_have_companies_then_only_my_memberships_listed(): void
    {
        // Given the employee of Contoso, and the admin, who is also a member of Theirs
        $this->attachMember(Company::factory()->named('Theirs')->create(), $this->admin, $this->seededRole('employee'));

        // When the employee lists their companies
        $response = $this->listCompanies($this->member);

        // Then only the employee's membership is listed — the admin's other company is absent
        $this->assertCompaniesListed($response, ['Contoso']);
    }

    // The roster's invited-row union is deliberately not replicated: the switcher reads live pivots
    #[Test]
    public function when_only_a_pending_invitation_exists_then_that_company_absent_from_list(): void
    {
        // Given the employee of Contoso, who is merely invited to Beta
        $this->anInvitationRowFor(Company::factory()->named('Beta')->create(), $this->member->email);

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then only Contoso is listed — the invited-only Beta is absent
        $this->assertCompaniesListed($response, ['Contoso']);
    }

    // The client renders the read-only and expired screens from this status
    #[Test]
    public function when_a_company_is_trial_expired_then_listed_with_its_status(): void
    {
        // Given the employee of Contoso, whose trial has expired
        $this->company->update(['status' => CompanyStatus::TrialExpired, 'current_billing_plan' => null]);

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then the company is listed carrying its status
        $this->assertCompaniesListed($response, ['Contoso']);
        $response->assertJsonPath('data.0.status', 'trial_expired');
    }

    // Hiding the switcher for one company is a client concern, never a server-side gate
    #[Test]
    public function when_user_belongs_to_one_company_then_single_row_returned(): void
    {
        // Given the employee, whose one live membership is Contoso

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then the single membership is returned
        $this->assertCompaniesListed($response, ['Contoso']);
    }

    // There is no server-side minimum-membership gate; the exact envelope rules out pagination
    #[Test]
    public function when_user_has_no_live_memberships_then_empty_list_returned(): void
    {
        // Given the employee, whose only membership — Contoso — was removed
        $this->softDeleteMembership($this->company, $this->member);

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then the list is empty
        $response->assertOk();
        $response->assertExactJson(['data' => []]);
    }

    // companies.name has no unique constraint, so the time-ordered membership id breaks the tie
    #[Test]
    public function when_two_companies_share_a_name_then_join_order_breaks_the_tie(): void
    {
        // Given the employee of Contoso, who then joined a second company also named Contoso
        $secondCompany = Company::factory()->named('Contoso')->create();
        $this->attachMember($secondCompany, $this->member, $this->seededRole('employee'));

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then the earlier-joined membership leads
        $this->assertCompaniesListed($response, ['Contoso', 'Contoso']);
        $this->assertSame([$this->company->getKey(), $secondCompany->getKey()], $response->json('data.*.id'));
    }

    #[Test]
    public function when_onboarding_was_skipped_in_a_planless_company_then_row_reflects_both(): void
    {
        // Given the employee of Contoso, now planless on its trial, who skipped the onboarding wizard
        $this->putOnTrial($this->company, CarbonImmutable::now()->addDays(30));
        $this->skippedOnboardingIn($this->company, $this->member);

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then the row carries the null plan and the skipped flag
        $response->assertJsonPath('data.0.plan', null);
        $response->assertJsonPath('data.0.onboarding', ['completed' => false, 'skipped' => true]);
    }

    // The stale users.default_company_id value is harmless and needs no cleanup job
    #[Test]
    public function when_the_default_membership_was_removed_then_no_row_flagged_default(): void
    {
        // Given the employee, a member of Contoso and Beta, whose default Beta membership was then removed
        $betaCompany = Company::factory()->named('Beta')->create();
        $this->attachMember($betaCompany, $this->member, $this->seededRole('employee'));
        $this->setDefaultCompany($this->member, ['companyId' => $betaCompany->getKey()]);
        $this->softDeleteMembership($betaCompany, $this->member);

        // When they list their companies
        $response = $this->listCompanies($this->member);

        // Then the removed row is absent and no remaining row is flagged default
        $this->assertCompaniesListed($response, ['Contoso']);
        $this->assertListFlagsDefault($this->member, null);
    }

    // Happy
    // Zeta is attached first so the name ordering has teeth
    #[Test]
    public function when_user_belongs_to_multiple_companies_then_all_live_memberships_returned_name_ordered(): void
    {
        // Given a user who joined Zeta (Pro, admin, onboarded) before Acme (Free, employee)
        $this->travelTo(CarbonImmutable::parse('2026-07-08 10:00:00'));
        $user = $this->aRegisteredUser();
        $zetaCompany = Company::factory()->named('Zeta')->onPlan(BillingPlan::Pro)->create();
        $acmeCompany = Company::factory()->named('Acme')->onPlan(BillingPlan::Free)->create();
        $this->attachMember($zetaCompany, $user, $this->seededRole('admin'));
        $this->completedOnboardingIn($zetaCompany, $user);
        $this->attachMember($acmeCompany, $user, $this->seededRole('employee'));

        // When they list their companies
        $response = $this->listCompanies($user);

        // Then both memberships return name-ordered with the exact B4 row shape
        $response->assertExactJson([
            'data' => [
                $this->expectedCompanyRow($acmeCompany, 'employee'),
                $this->expectedCompanyRow($zetaCompany, 'admin', onboarded: true),
            ],
        ]);
    }

    /**
     * The list responded with exactly the expected companies, in order: 200, one
     * row per expected name, data.*.name matching $expectedNames verbatim.
     */
    protected function assertCompaniesListed(TestResponse $response, array $expectedNames): void
    {
        $response->assertOk();
        $response->assertJsonCount(count($expectedNames), 'data');
        $this->assertSame($expectedNames, $response->json('data.*.name'));
    }

    /**
     * Mark the user's membership in $company as having skipped the onboarding
     * wizard — the counterpart flag to completedOnboardingIn.
     */
    protected function skippedOnboardingIn(Company $company, User $user): void
    {
        CompanyUser::query()
            ->where('company_id', $company->getKey())
            ->where('user_id', $user->getKey())
            ->update(['onboarding_skipped' => true]);
    }

    /**
     * Mark the user's membership in $company as having completed onboarding —
     * the wizard flag the switcher row surfaces (company_user pivot).
     */
    protected function completedOnboardingIn(Company $company, User $user): void
    {
        CompanyUser::query()
            ->where('company_id', $company->getKey())
            ->where('user_id', $user->getKey())
            ->update(['onboarding_completed' => true]);
    }

    /**
     * The exact B4 switcher row expected for $company: identity, the member's
     * role (seeded catalog), plan/status, the T1 is_default:false pin, the
     * onboarding flags and the frozen-clock join date.
     *
     * @return array<string, mixed>
     */
    protected function expectedCompanyRow(Company $company, string $roleCode, bool $onboarded = false): array
    {
        $company->refresh();

        return [
            'id' => $company->getKey(),
            'name' => $company->name,
            'role' => [
                'code' => $roleCode,
                'name' => $this->seededRole($roleCode)->name,
            ],
            'plan' => $company->current_billing_plan?->value,
            'status' => $company->status->value,
            'is_default' => false,
            'onboarding' => [
                'completed' => $onboarded,
                'skipped' => false,
            ],
            'joined_at' => now()->toISOString(),
        ];
    }
}
