<?php

namespace Tests\Feature\Companies;

use App\Models\User;
use Illuminate\Support\Arr;
use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanySettings;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\CountryConfig\Entities\Country;

/**
 * UC-1-056 (narrowed) + UC-1-057 — GET /api/v1/companies/{companyId}/settings:
 * the company's country and, per setting, the country default, the company's
 * own value, the value that applies and whether it follows the country.
 */
class ViewCompanySettingsTest extends CompaniesTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();

        config(['app.debug' => false]);
    }

    // Sad
    #[Test]
    public function when_unauthenticated_then_the_settings_request_is_rejected(): void
    {
        // Given an existing company and no authenticated session

        // When a guest requests its settings
        $response = $this->viewCompanySettingsAsGuest($this->company->getKey());

        // Then the request is rejected as unauthenticated
        $this->assertUnauthenticated($response);
    }

    #[Test]
    public function when_a_member_requests_another_companys_settings_then_company_access_is_denied(): void
    {
        // Given a member of company A holding company B's id, B with its own settings
        $otherCompany = Company::factory()->withOwnSettings()->create();

        // When they request company B's settings
        $response = $this->viewCompanySettings($this->member, $otherCompany->getKey());

        // Then company access is denied and none of B's settings are shown
        $this->assertCompanyAccessDenied($response);
        $this->assertNoOwnSettingShown($response, $otherCompany);
    }

    #[Test]
    #[DataProvider('provideUnknownCompanyIds')]
    public function when_the_requested_company_is_unknown_then_the_settings_are_not_found(string $companyId): void
    {
        // Given a member of a real company

        // When they request the settings of an unknown company id
        $response = $this->viewCompanySettings($this->member, $companyId);

        // Then the resource is not found
        $this->assertResourceNotFound($response);
    }

    #[Test]
    public function when_a_manager_requests_the_settings_then_the_role_is_insufficient(): void
    {
        // Given a manager of the company — the one seeded role without companies.view
        $actor = $this->aCompanyMember($this->company, 'manager');

        // When they request the company's settings
        $response = $this->viewCompanySettings($actor, $this->company->getKey());

        // Then their role is insufficient for companies.view
        $this->assertRoleInsufficient($response, 'companies.view');
    }

    // Edge
    #[Test]
    public function when_the_companys_country_has_no_row_then_the_country_defaults_are_empty(): void
    {
        // Given the owner of a following company whose country row is removed
        Country::query()->delete();

        // When they view the company's settings
        $response = $this->viewCompanySettings($this->owner, $this->company->getKey());

        // Then the country has no name and every setting has no default to follow
        $response->assertExactJson(['data' => [
            'country' => ['code' => 'LK', 'name' => null],
            'settings' => array_fill_keys(CompanySettings::SETTINGS, $this->aFollowedSetting(null)),
        ]]);
    }

    #[Test]
    public function when_the_company_is_in_another_country_then_the_settings_show_that_countrys_defaults(): void
    {
        // Given the owner of a following company in a stored country other than Sri Lanka
        $country = Country::factory()->create();
        $this->company->update(['country' => $country->code]);

        // When they view the company's settings
        $response = $this->viewCompanySettings($this->owner, $this->company->getKey());

        // Then the country and its defaults are that country's
        $response->assertOk();
        $response->assertJsonPath('data.country', ['code' => $country->code, 'name' => $country->name]);
        $response->assertJsonPath('data.settings.timezone', $this->aFollowedSetting($country->timezone));
    }

    #[Test]
    public function when_the_company_has_its_own_value_then_it_applies_over_the_country_default(): void
    {
        // Given the owner of a Sri Lankan company that set its own six-day week
        $this->giveOwnSettings($this->company);

        // When they view the company's settings
        $response = $this->viewCompanySettings($this->owner, $this->company->getKey());

        // Then the own value applies over Sri Lanka's five days
        $this->assertSettingShows($response, 'working_days_per_week', [
            'country_default' => 5,
            'own_value' => 6,
            'applies' => 6,
            'is_following_country' => false,
        ]);
    }

    #[Test]
    public function when_the_country_default_changes_then_a_following_company_picks_it_up(): void
    {
        // Given the owner of a company that follows Sri Lanka, whose working week becomes six days
        Country::query()->where('code', 'LK')->update(['working_days_per_week' => 6]);

        // When they view the company's settings
        $response = $this->viewCompanySettings($this->owner, $this->company->getKey());

        // Then the company follows Sri Lanka's new six-day week
        $this->assertSettingShows($response, 'working_days_per_week', $this->aFollowedSetting(6));
    }

    #[Test]
    public function when_the_country_default_changes_to_the_own_value_then_the_company_keeps_its_own_value(): void
    {
        // Given the owner of a company with its own six-day week, and Sri Lanka's week becomes six days too
        $this->giveOwnSettings($this->company);
        Country::query()->where('code', 'LK')->update(['working_days_per_week' => 6]);

        // When they view the company's settings
        $response = $this->viewCompanySettings($this->owner, $this->company->getKey());

        // Then the six days are still the company's own, not followed
        $this->assertSettingShows($response, 'working_days_per_week', [
            'country_default' => 6,
            'own_value' => 6,
            'applies' => 6,
            'is_following_country' => false,
        ]);
    }

    // Happy
    #[Test]
    public function when_a_new_company_views_its_settings_then_every_setting_follows_the_country(): void
    {
        // Given an employee of a new Sri Lankan company that chose no own values

        // When they view the company's settings
        $response = $this->viewCompanySettings($this->member, $this->company->getKey());

        // Then every setting follows Sri Lanka's default
        $response->assertExactJson(['data' => [
            'country' => ['code' => 'LK', 'name' => 'Sri Lanka'],
            'settings' => [
                'timezone' => $this->aFollowedSetting('Asia/Colombo'),
                'currency' => $this->aFollowedSetting('LKR'),
                'locale_default' => $this->aFollowedSetting('en'),
                'fiscal_year_start_month' => $this->aFollowedSetting(4),
                'working_days_per_week' => $this->aFollowedSetting(5),
                'default_work_hours_per_day' => $this->aFollowedSetting(8),
            ],
        ]]);
    }

    #[Test]
    #[DataProvider('provideViewingRoles')]
    public function when_role_holds_companies_view_then_the_settings_are_returned(string $roleCode): void
    {
        // Given a member under a companies.view-holding role
        $member = $this->memberWithRole($roleCode);

        // When they view the company's settings
        $response = $this->viewCompanySettings($member, $this->company->getKey());

        // Then the settings are returned
        $response->assertOk();
        $response->assertJsonPath('data.country.code', 'LK');
    }

    protected function viewCompanySettingsAsGuest(string $companyId): TestResponse
    {
        return $this->getJson('/api/v1/companies/'.$companyId.'/settings');
    }

    protected function viewCompanySettings(User $user, string $companyId): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/v1/companies/'.$companyId.'/settings');
    }

    protected function assertNoOwnSettingShown(TestResponse $response, Company $company): void
    {
        $ownTimezone = CompanySettings::query()->where('company_id', $company->getKey())->sole()->timezone;
        $this->assertIsString($ownTimezone);
        $this->assertNotContains($ownTimezone, Arr::flatten($response->json()));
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
     * @return array{country_default: mixed, own_value: null, applies: mixed, is_following_country: true}
     */
    protected function aFollowedSetting(mixed $countryDefault): array
    {
        return [
            'country_default' => $countryDefault,
            'own_value' => null,
            'applies' => $countryDefault,
            'is_following_country' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    protected function assertSettingShows(TestResponse $response, string $setting, array $expected): void
    {
        $response->assertOk();
        $this->assertSame($expected, $response->json('data.settings.'.$setting));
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
