<?php

namespace Tests\Feature\Companies;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanySettings;
use App\Companies\Events\CompanySettingReset;
use App\Foundation\Billing\Enums\BillingPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Companies\Events\CompanySettingsUpdated;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * UC-1-033 Update Company Details (slice-companies Task 6). PUT /api/v1/companies/{companyId}
 * — Owner/Admin edit name + settings through the event-sourced Company aggregate
 * (two events: CompanyDetailsUpdated + CompanySettingsUpdated). Immutable fields
 * (br_number/epf_number/country) are refused by the whitelist guard.
 */
class UpdateCompanyTest extends CompaniesTestCase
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
    // A guest is refused before the company is resolved, so it learns nothing about the id.
    #[Test]
    public function when_unauthenticated_then_company_update_rejected(): void
    {
        // Given an existing company and no authenticated session

        // When a guest submits an update
        $response = $this->updateCompanyDetailsAsGuest($this->company->getKey(), ['name' => 'New Name']);

        // Then the request is rejected as unauthenticated
        $this->assertUnauthenticated($response);
    }

    // Any key outside the editable set, an unknown one included, is refused before any write.
    #[Test]
    #[DataProvider('provideImmutableFields')]
    public function when_immutable_field_submitted_then_update_rejected(array $payload, string $field, string $message): void
    {
        // Given the owner of a company

        // When they submit an update touching a non-editable field
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), $payload);

        // Then the update is rejected with an error naming that field
        $this->assertValidationRejected($response, $field, $message);
    }

    #[Test]
    #[DataProvider('provideInvalidEditableFields')]
    public function when_editable_field_is_invalid_then_update_rejected(array $payload, string $field, string $message): void
    {
        // Given the owner of a company

        // When they submit an out-of-range value for an editable field
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), $payload);

        // Then the update is rejected with an error naming that field
        $this->assertValidationRejected($response, $field, $message);
    }

    #[Test]
    public function when_editable_field_is_invalid_then_company_is_unchanged(): void
    {
        // Given the owner of a company named Contoso

        // When they submit a blank company name
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => '']);

        // Then the update is rejected and the company is untouched
        $this->assertValidationRejected($response, 'name', 'The name field is required.');
        $this->assertCompanyUnchanged($this->company, self::READY_MADE_COMPANY_NAME, self::READY_MADE_NON_CONSENT_EVENTS);
    }

    // auth.company resolves the company from the URL first, so membership is checked against it.
    #[Test]
    public function when_member_updates_another_companys_details_then_company_access_denied(): void
    {
        // Given a member of Company A holding a foreign Company B's id
        $otherCompany = Company::factory()->withSettings()->create();

        // When they submit a new name and timezone against Company B
        $response = $this->updateCompanyDetails($this->owner, $otherCompany->getKey(), ['name' => 'New Name', 'timezone' => 'Asia/Singapore']);

        // Then company access is denied and Company B, its settings included, is untouched
        $this->assertCompanyAccessDenied($response);
        $this->assertCompanyUnchanged($otherCompany, $otherCompany->name, 0);
    }

    // A plain 404, so the update route leaks no more about existence than the view route.
    #[Test]
    public function when_requested_company_is_unknown_then_resource_not_found(): void
    {
        // Given a member of a real company holding an unknown company id

        // When they submit an update for an unknown company id
        $response = $this->updateCompanyDetails($this->owner, '0193abcd-0000-7000-8000-000000000000', ['name' => 'New Name']);

        // Then the resource is not found
        $this->assertResourceNotFound($response);
    }

    #[Test]
    #[DataProvider('provideNonUpdatingRoles')]
    public function when_role_lacks_companies_update_then_update_forbidden(string $roleCode): void
    {
        // Given a member under a role without companies.update
        $member = $this->memberWithRole($roleCode);

        // When they submit an update
        $response = $this->updateCompanyDetails($member, $this->company->getKey(), ['name' => 'New Name']);

        // Then the update is refused for the missing companies.update grant
        $this->assertRoleInsufficient($response, 'companies.update');
    }

    // The name is projected before the settings fail; the update is one unit, so both roll back.
    #[Test]
    public function when_the_settings_projection_fails_then_neither_the_name_nor_the_settings_change(): void
    {
        // Given the owner of Contoso and a settings projection that fails mid-update
        $this->induceProjectorFailureFor(CompanySettingsUpdated::class);

        // When they submit a new name and a new timezone together
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [
            'name' => 'Contoso (Pvt) Ltd',
            'timezone' => 'Asia/Singapore',
        ]);

        // Then the update fails whole: the old name and settings, no recorded events
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertCompanyUnchanged($this->company, self::READY_MADE_COMPANY_NAME, self::READY_MADE_NON_CONSENT_EVENTS);
    }

    #[Test]
    public function when_the_company_change_cannot_be_audited_then_neither_the_name_nor_the_settings_change(): void
    {
        // Given the owner of Contoso and an audit trail that takes the details row but cannot write the settings row
        $this->failTheAuditTrailAfter(1);

        // When they submit a new name and a new timezone together
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [
            'name' => 'Contoso (Pvt) Ltd',
            'timezone' => 'Asia/Singapore',
        ]);

        // Then the update fails whole: the old name and settings, no recorded events, nothing audited
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertCompanyUnchanged($this->company, self::READY_MADE_COMPANY_NAME, self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    // Edge
    #[Test]
    public function when_only_name_submitted_then_only_the_details_event_is_recorded(): void
    {
        // Given the owner of a company named Contoso

        // When they submit only a new name
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => 'New Co']);

        // Then only the details event is recorded and the name is updated
        $response->assertOk();
        $this->assertOnlyDetailsEventRecorded($this->company, 'New Co', self::READY_MADE_NON_CONSENT_EVENTS);
    }

    #[Test]
    public function when_only_settings_submitted_then_only_the_settings_event_is_recorded(): void
    {
        // Given the owner of a company whose timezone defaults to Asia/Colombo

        // When they submit only a new timezone
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['timezone' => 'Asia/Singapore']);

        // Then only the settings event is recorded and the timezone is updated
        $response->assertOk();
        $this->assertOnlySettingsEventRecorded($this->company, 'Asia/Singapore', self::READY_MADE_NON_CONSENT_EVENTS);
    }

    #[Test]
    public function when_the_current_name_and_the_country_timezone_are_submitted_while_following_then_nothing_is_recorded(): void
    {
        // Given the owner of a company that follows Sri Lanka's timezone

        // When they submit the current name and Sri Lanka's own timezone
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [
            'name' => self::READY_MADE_COMPANY_NAME,
            'timezone' => 'Asia/Colombo',
        ]);

        // Then nothing changed, so nothing is recorded and the timezone still follows the country
        $response->assertOk();
        $this->assertCompanyUnchanged($this->company, self::READY_MADE_COMPANY_NAME, self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertSettingFollowsTheCountry($this->company, 'timezone');
    }

    #[Test]
    public function when_the_name_is_unchanged_and_a_setting_changes_then_only_the_settings_event_is_recorded(): void
    {
        // Given the owner of a company that follows Sri Lanka's timezone

        // When they submit the current name and a timezone of the company's own
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [
            'name' => self::READY_MADE_COMPANY_NAME,
            'timezone' => 'Asia/Singapore',
        ]);

        // Then only the settings change is recorded and audited
        $response->assertOk();
        $this->assertOnlySettingsEventRecorded($this->company, 'Asia/Singapore', self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingsUpdated, ['timezone' => ['from' => 'Asia/Colombo', 'to' => 'Asia/Singapore']]);
    }

    #[Test]
    #[DataProvider('provideSriLankaDefaults')]
    public function when_submitted_setting_equals_the_country_default_over_an_own_value_then_it_follows_the_country(string $field, string $setting, int|string $sriLankaDefault, float|int|string $ownValue): void
    {
        // Given the owner of a company with its own settings
        $this->giveOwnSettings($this->company);

        // When they submit Sri Lanka's own value for one of them from a device
        $this->fromADevice();
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [$field => $sriLankaDefault]);

        // Then that setting follows the country again, the reset is recorded and audited own value -> country default
        $response->assertOk();
        $this->assertSettingFollowsTheCountry($this->company, $setting);
        $this->assertResetRecorded($this->company, $setting, $this->owner->getKey());
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingReset, [$setting => ['from' => $ownValue, 'to' => $sriLankaDefault]]);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertEveryRowCameFrom($response, $this->owner, 'owner');
    }

    #[Test]
    public function when_two_settings_are_submitted_at_the_country_default_over_own_values_then_both_follow_the_country(): void
    {
        // Given the owner of a company with its own settings
        $this->giveOwnSettings($this->company);

        // When they submit Sri Lanka's timezone and working days together
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['timezone' => 'Asia/Colombo', 'workingDaysPerWeek' => 5]);

        // Then both follow the country again, each with its own reset
        $response->assertOk();
        $this->assertResetRecorded($this->company, 'timezone', $this->owner->getKey());
        $this->assertResetRecorded($this->company, 'working_days_per_week', $this->owner->getKey());
        $this->assertSettingFollowsTheCountry($this->company, 'timezone');
        $this->assertSettingFollowsTheCountry($this->company, 'working_days_per_week');
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingReset, ['timezone' => ['from' => 'Asia/Singapore', 'to' => 'Asia/Colombo']]);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingReset, ['working_days_per_week' => ['from' => 6, 'to' => 5]]);
    }

    #[Test]
    public function when_one_setting_is_submitted_at_the_country_default_and_another_changes_then_each_is_recorded_as_such(): void
    {
        // Given the owner of a company with its own settings
        $this->giveOwnSettings($this->company);

        // When they submit Sri Lanka's timezone and new working days together
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['timezone' => 'Asia/Colombo', 'workingDaysPerWeek' => 4]);

        // Then the timezone follows the country and the working days become the company's own, each audited apart
        $response->assertOk();
        $this->assertSettingFollowsTheCountry($this->company, 'timezone');
        $this->assertOnlyWorkingDaysUpdatedTo($this->company, 4);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 2);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingReset, ['timezone' => ['from' => 'Asia/Singapore', 'to' => 'Asia/Colombo']]);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingsUpdated, ['working_days_per_week' => ['from' => 6, 'to' => 4]]);
    }

    #[Test]
    public function when_one_own_setting_is_resent_and_another_changes_then_only_the_changed_one_is_recorded(): void
    {
        // Given the owner of a company whose own timezone is Asia/Singapore and own working days 6
        $this->giveOwnSettings($this->company);

        // When they submit that timezone again beside new working days
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['timezone' => 'Asia/Singapore', 'workingDaysPerWeek' => 4]);

        // Then only the working days are recorded and audited
        $response->assertOk();
        $this->assertSettingsEventCarriesOnlyWorkingDays($this->company, 4);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingsUpdated, ['working_days_per_week' => ['from' => 6, 'to' => 4]]);
    }

    // An empty update is a deliberate 200, not a 422.
    #[Test]
    public function when_no_fields_submitted_then_update_is_a_no_op(): void
    {
        // Given the owner of a company named Contoso

        // When they submit an empty update
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), []);

        // Then the request succeeds, nothing changed and nothing is audited
        $response->assertOk();
        $this->assertCompanyUnchanged($this->company, self::READY_MADE_COMPANY_NAME, self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_same_name_is_submitted_again_then_nothing_is_recorded(): void
    {
        // Given the owner of a company named Contoso

        // When they submit the name it already has
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => self::READY_MADE_COMPANY_NAME]);

        // Then the company is returned as it is, and nothing changed, so nothing is recorded and nothing is audited
        $response->assertOk();
        $response->assertExactJson(['data' => $this->expectedCompanyDetails($this->company)]);
        $this->assertCompanyUnchanged($this->company, self::READY_MADE_COMPANY_NAME, self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    #[DataProvider('provideOwnSettingsResentAtTheirValue')]
    public function when_a_setting_is_submitted_at_its_own_value_again_then_nothing_is_recorded(string $field, string $setting, float|int|string $ownValue, float|int|string $sentValue): void
    {
        // Given the owner of a company that keeps its own value for one setting
        CompanySettings::query()->where('company_id', $this->company->getKey())->update([$setting => $ownValue]);

        // When they submit that value again
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [$field => $sentValue]);

        // Then nothing changed, so nothing is recorded and nothing is audited
        $response->assertOk();
        $this->assertSame($ownValue, CompanySettings::query()->where('company_id', $this->company->getKey())->sole()->{$setting});
        $this->assertNoCompanyEventSince($this->company, self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_another_rename_lands_while_this_update_waits_then_its_old_name_is_the_latest(): void
    {
        // Given the owner of Contoso, and another rename to "Contoso Lanka" that commits while
        // this update waits on the settings row
        $this->renameOnceWhenTheSettingsAreRead($this->company, 'Contoso Lanka');

        // When they rename it to "Contoso (Pvt) Ltd"
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => 'Contoso (Pvt) Ltd']);

        // Then the audit row's old name is the one in force when the lock was taken
        $response->assertOk();
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanyDetailsUpdated, ['name' => ['from' => 'Contoso Lanka', 'to' => 'Contoso (Pvt) Ltd']]);
    }

    #[Test]
    public function when_the_name_changes_twice_then_the_second_row_cites_the_second_event(): void
    {
        // Given the owner of a company renamed once already
        $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => 'Contoso Lanka'])->assertOk();

        // When they rename it again
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => 'Contoso (Pvt) Ltd']);

        // Then the second rename is audited against its own event
        $response->assertOk();
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 2);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanyDetailsUpdated, ['name' => ['from' => 'Contoso Lanka', 'to' => 'Contoso (Pvt) Ltd']]);
    }

    #[Test]
    public function when_the_name_is_changed_and_then_sent_again_then_only_the_first_change_is_recorded(): void
    {
        // Given the owner renamed the company to Contoso Lanka
        $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => 'Contoso Lanka']);

        // When they submit Contoso Lanka again
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['name' => 'Contoso Lanka']);

        // Then only the first change is recorded and audited
        $response->assertOk();
        $this->assertOnlyDetailsEventRecorded($this->company, 'Contoso Lanka', self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }

    // The projector writes only non-null keys, so the untouched settings keep their values.
    #[Test]
    public function when_one_setting_is_updated_then_the_others_are_preserved(): void
    {
        // Given the owner of a company with its own settings
        $this->giveOwnSettings($this->company);

        // When they change only the fiscal year start month (to the upper bound)
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['fiscalYearStartMonth' => 12]);

        // Then the fiscal month changes and every other setting is preserved
        $response->assertOk();
        $this->assertDatabaseHas('company_settings', [
            'company_id' => $this->company->getKey(),
            'fiscal_year_start_month' => 12,
            'timezone' => 'Asia/Singapore',
            'working_days_per_week' => 6,
            'default_work_hours_per_day' => 7.5,
        ]);
    }

    // Zero is a real value, not absent: a truthy check would treat it as no change.
    #[Test]
    public function when_work_hours_are_set_to_zero_then_the_update_is_recorded(): void
    {
        // Given the owner of a company following Sri Lanka (8 work hours)

        // When they set the default work hours to zero
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), ['defaultWorkHoursPerDay' => 0]);

        // Then the settings event fires (the timezone still follows) and the read model reads zero
        $response->assertOk();
        $this->assertOnlySettingsEventRecorded($this->company, null, self::READY_MADE_NON_CONSENT_EVENTS);
        $this->assertDatabaseHas('company_settings', [
            'company_id' => $this->company->getKey(),
            'default_work_hours_per_day' => 0,
        ]);
    }

    // Happy
    #[Test]
    #[DataProvider('provideUpdatingRoles')]
    public function when_authorized_role_updates_company_then_update_succeeds(string $roleCode): void
    {
        // Given a member under a role that holds companies.update
        $member = $this->memberWithRole($roleCode);

        // When they update the company name
        $response = $this->updateCompanyDetails($member, $this->company->getKey(), ['name' => 'After']);

        // Then the update succeeds and the new name is returned
        $response->assertOk();
        $response->assertJsonPath('data.name', 'After');
    }

    #[Test]
    public function when_owner_updates_name_and_settings_then_company_is_updated(): void
    {
        // Given the owner of a Pro company mid-trial with the default LK settings
        $this->putOnPlan($this->company, BillingPlan::Pro);
        $this->company->update(['trial_ends_at' => now()->addDays(12)->toImmutable()]);

        // When they update the name and every editable setting from a device
        $this->fromADevice();
        $response = $this->updateCompanyDetails($this->owner, $this->company->getKey(), [
            'name' => 'Contoso (Pvt) Ltd',
            'timezone' => 'Asia/Singapore',
            'fiscalYearStartMonth' => 9,
            'workingDaysPerWeek' => 6,
            'defaultWorkHoursPerDay' => 7.5,
        ]);

        // Then the updated resource is returned and both models + streams reflect it
        $response->assertOk();
        $response->assertExactJson(['data' => $this->expectedCompanyDetails($this->company)]);
        $this->assertDatabaseHas('companies', [
            'id' => $this->company->getKey(),
            'name' => 'Contoso (Pvt) Ltd',
        ]);
        $this->assertDatabaseHas('company_settings', [
            'company_id' => $this->company->getKey(),
            'timezone' => 'Asia/Singapore',
            'fiscal_year_start_month' => 9,
            'working_days_per_week' => 6,
            'default_work_hours_per_day' => 7.5,
        ]);
        $this->assertCompanyUpdateWasEventSourced($this->company, $this->owner->getKey());
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 2);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanyDetailsUpdated, ['name' => ['from' => self::READY_MADE_COMPANY_NAME, 'to' => 'Contoso (Pvt) Ltd']]);
        $this->assertCompanyChangeAudited($this->company, AuditAction::CompanySettingsUpdated, [
            'default_work_hours_per_day' => ['from' => 8, 'to' => 7.5],
            'fiscal_year_start_month' => ['from' => 4, 'to' => 9],
            'timezone' => ['from' => 'Asia/Colombo', 'to' => 'Asia/Singapore'],
            'working_days_per_week' => ['from' => 5, 'to' => 6],
        ]);
        $this->assertEveryRowCameFrom($response, $this->owner, 'owner');
        $requestId = $response->headers->get('Correlation-Id');
        $this->assertIsString($requestId);
        $this->assertSame(2, AuditEntry::query()->where('request_id', $requestId)->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideImmutableFields(): array
    {
        return [
            'br_number' => [['br_number' => 'PV-99999999'], 'br_number', 'This field cannot be updated.'],
            'epf_number' => [['epf_number' => 'EPF-9999999'], 'epf_number', 'This field cannot be updated.'],
            'country' => [['country' => 'IN'], 'country', 'This field cannot be updated.'],
            'current_billing_plan' => [['current_billing_plan' => 'pro'], 'current_billing_plan', 'This field cannot be updated.'],
            'owner_id' => [['owner_id' => '0193abcd-0000-7000-8000-000000000000'], 'owner_id', 'This field cannot be updated.'],
            'unknown key' => [['nonsense' => 'x'], 'nonsense', 'This field cannot be updated.'],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidEditableFields(): array
    {
        return [
            'name too long' => [['name' => str_repeat('a', 256)], 'name', 'The name field must not be greater than 255 characters.'],
            'timezone not real' => [['timezone' => 'Mars/Phobos'], 'timezone', 'The timezone field must be a valid timezone.'],
            'fiscal month below one' => [['fiscalYearStartMonth' => 0], 'fiscalYearStartMonth', 'The fiscal year start month field must be between 1 and 12.'],
            'fiscal month above twelve' => [['fiscalYearStartMonth' => 13], 'fiscalYearStartMonth', 'The fiscal year start month field must be between 1 and 12.'],
            'working days below one' => [['workingDaysPerWeek' => 0], 'workingDaysPerWeek', 'The working days per week field must be between 1 and 7.'],
            'working days above seven' => [['workingDaysPerWeek' => 8], 'workingDaysPerWeek', 'The working days per week field must be between 1 and 7.'],
            'work hours below zero' => [['defaultWorkHoursPerDay' => -1], 'defaultWorkHoursPerDay', 'The default work hours per day field must be between 0 and 24.'],
            'work hours above twenty four' => [['defaultWorkHoursPerDay' => 25], 'defaultWorkHoursPerDay', 'The default work hours per day field must be between 0 and 24.'],
            'work hours finer than two decimals' => [['defaultWorkHoursPerDay' => 8.001], 'defaultWorkHoursPerDay', 'The default work hours per day field must have 0-2 decimal places.'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideNonUpdatingRoles(): array
    {
        return [
            'hr officer' => ['hr_officer'],
            'payroll officer' => ['payroll_officer'],
            'auditor' => ['auditor'],
            'employee' => ['employee'],
            'manager' => ['manager'],
        ];
    }

    /**
     * @return array<string, array{string, string, int|string, float|int|string}>
     */
    public static function provideSriLankaDefaults(): array
    {
        return [
            'timezone' => ['timezone', 'timezone', 'Asia/Colombo', 'Asia/Singapore'],
            'fiscal year start' => ['fiscalYearStartMonth', 'fiscal_year_start_month', 4, 7],
            'working days' => ['workingDaysPerWeek', 'working_days_per_week', 5, 6],
            'work hours sent as a whole number' => ['defaultWorkHoursPerDay', 'default_work_hours_per_day', 8, 7.5],
        ];
    }

    protected function assertOnlyWorkingDaysUpdatedTo(Company $company, int $workingDays): void
    {
        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('event_class', CompanySettingReset::class)
            ->where('event_properties->setting', 'timezone')
            ->whereForCompany($company->getKey())->count());
        $this->assertSettingsEventCarriesOnlyWorkingDays($company, $workingDays);
    }

    protected function assertSettingsEventCarriesOnlyWorkingDays(Company $company, int $workingDays): void
    {
        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('event_class', CompanySettingsUpdated::class)
            ->whereNull('event_properties->timezone')
            ->where('event_properties->workingDaysPerWeek', $workingDays)
            ->whereForCompany($company->getKey())->count());
        $this->assertSame($workingDays, CompanySettings::query()->where('company_id', $company->getKey())->sole()->working_days_per_week);
    }

    /**
     * @return array<string, array{string, string, float|int|string, float|int|string}>
     */
    public static function provideOwnSettingsResentAtTheirValue(): array
    {
        return [
            'timezone' => ['timezone', 'timezone', 'Asia/Singapore', 'Asia/Singapore'],
            'fiscal year start' => ['fiscalYearStartMonth', 'fiscal_year_start_month', 7, 7],
            'working days' => ['workingDaysPerWeek', 'working_days_per_week', 6, 6],
            'work hours' => ['defaultWorkHoursPerDay', 'default_work_hours_per_day', 7.5, 7.5],
            'work hours sent as a whole number' => ['defaultWorkHoursPerDay', 'default_work_hours_per_day', 9.0, 9],
        ];
    }

    protected function renameOnceWhenTheSettingsAreRead(Company $company, string $name): void
    {
        $renamed = false;
        CompanySettings::retrieved(function () use ($company, $name, &$renamed): void {
            if (! $renamed) {
                $renamed = true;
                DB::table('companies')->where('id', $company->getKey())->update(['name' => $name]);
            }
        });
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUpdatingRoles(): array
    {
        return [
            'owner' => ['owner'],
            'admin' => ['admin'],
        ];
    }
}
