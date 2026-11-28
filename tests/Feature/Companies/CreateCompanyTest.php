<?php

namespace Tests\Feature\Companies;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Companies\Aggregates\Company;
use App\Companies\Enums\CompanyStatus;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Events\CompanyCreated;
use App\Companies\Entities\CompanySettings;
use App\Companies\Events\CompanySettingsCreated;
use App\Companies\Entities\Company as CompanyReadModel;
use App\Companies\UseCases\Commands\CreateCompanyCommand;
use App\Companies\Exceptions\CompanyAlreadyExistsException;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * Create-company genesis at the domain seam (conv-plan §2.14 Rule C): both callers
 * of CreateCompanyInteractor (signup, POST /companies) mint fresh UUIDs, so the
 * re-genesis guard below is unreachable via HTTP — it protects replay integrity and
 * any later caller, and is provable only at this seam.
 */
class CreateCompanyTest extends CompaniesTestCase
{
    // Sad — genesis is illegal from any state but [*]: an existing company cannot
    // be re-created, and the rejection must leave the original genesis untouched.
    #[Test]
    public function when_a_company_that_already_exists_is_created_again_then_it_is_rejected(): void
    {
        // Given a company that was already created
        $companyId = (string) Str::uuid();
        $this->recordCompanyGenesis($companyId);

        // When the same company is created again
        try {
            Company::retrieve($companyId)->create($this->buildCreateCompanyCommand($companyId, 'Contoso Again'));
            $this->fail('Re-creating an existing company must be rejected.');
        } catch (CompanyAlreadyExistsException) {
            // Then it is rejected and the original genesis is untouched
            $this->assertSame(2, LesilyStoredEvent::query()->whereForCompany($companyId)->count());
        }
    }

    // Happy — genesis: creating a company opens a 30-day trial scoped to its own
    // tenant, carrying the full registration payload (UC-1-031, slice C3/C4),
    // its settings following the country (CD-1-02), projecting the
    // trial row with the owner linked (OQ-1-105), and minting the owner's
    // membership pivot UUID (ERD-1-01, R-042) — one behavioral walk, write side
    // and read side together (conv-plan sec 2.14 Rule A).
    #[Test]
    public function when_a_company_is_created_then_the_genesis_is_stored_and_projected_in_its_own_company_scope_opening_a_30_day_trial(): void
    {
        // Given a fixed point in time, a new company id, and an owner-signup command
        $this->travelTo('2026-06-01 00:00:00');
        $companyId = (string) Str::uuid();
        $createCompanyCommand = $this->buildCreateCompanyCommand($companyId);

        // When the company is created and persisted (the projectors run synchronously)
        Company::retrieve($companyId)->create($createCompanyCommand)->persist();

        // Then the write side stores exactly the two genesis events, scoped to the
        // company, opening the 30-day trial and mirroring the command...
        $this->assertSame(2, LesilyStoredEvent::query()->whereForCompany($companyId)->count());

        $createdEloquentStoredEvent = LesilyStoredEvent::query()->whereForCompany($companyId)
            ->where('event_class', CompanyCreated::class)->sole();
        $settingsEloquentStoredEvent = LesilyStoredEvent::query()->whereForCompany($companyId)
            ->where('event_class', CompanySettingsCreated::class)->sole();

        $this->assertCompanyCreatedEventOpensTrial($createdEloquentStoredEvent, '2026-07-01T00:00:00+00:00');
        $this->assertEventPayloadMatchesCommand($createdEloquentStoredEvent, $createCompanyCommand);
        $this->assertSettingsFollowTheCountry($settingsEloquentStoredEvent);

        // ...and the read side projects the same genesis: the trial row with the
        // owner linked, plus the owner's membership pivot keyed by a UUID
        $company = CompanyReadModel::findOrFail($companyId);

        $this->assertCompanyOnTrial($company, 'Contoso', '2026-07-01 00:00:00');
        $this->assertRegistrationProjected($company, $createCompanyCommand);
        $this->assertOwnerMembershipPivotIsUuid($companyId, $createCompanyCommand->owner->getKey());
    }

    protected function assertCompanyCreatedEventOpensTrial(EloquentStoredEvent $eloquentStoredEvent, string $expectedTrialEndsAt): void
    {
        $this->assertSame(CompanyCreated::class, $eloquentStoredEvent->event_class);
        $this->assertSame($expectedTrialEndsAt, $eloquentStoredEvent->event_properties['trialEndsAt']);
    }

    protected function assertEventPayloadMatchesCommand(EloquentStoredEvent $eloquentStoredEvent, CreateCompanyCommand $createCompanyCommand): void
    {
        $this->assertSame($createCompanyCommand->name, $eloquentStoredEvent->event_properties['name']);
        $this->assertSame($createCompanyCommand->brNumber, $eloquentStoredEvent->event_properties['brNumber']);
        $this->assertSame($createCompanyCommand->epfNumber, $eloquentStoredEvent->event_properties['epfNumber']);
        $this->assertSame($createCompanyCommand->country, $eloquentStoredEvent->event_properties['country']);
        $this->assertSame($createCompanyCommand->owner->getKey(), $eloquentStoredEvent->event_properties['ownerUserId']);
    }

    protected function assertSettingsFollowTheCountry(EloquentStoredEvent $eloquentStoredEvent): void
    {
        $this->assertSame(CompanySettingsCreated::class, $eloquentStoredEvent->event_class);
        $settings = Arr::only($eloquentStoredEvent->event_properties, ['currency', 'defaultWorkHoursPerDay', 'fiscalYearStartMonth', 'localeDefault', 'timezone', 'workingDaysPerWeek']);
        ksort($settings);
        $this->assertSame(
            ['currency' => null, 'defaultWorkHoursPerDay' => null, 'fiscalYearStartMonth' => null, 'localeDefault' => null, 'timezone' => null, 'workingDaysPerWeek' => null],
            $settings,
        );
        $this->assertSame(
            $eloquentStoredEvent->event_properties['settingsId'],
            CompanySettings::query()->where('company_id', $eloquentStoredEvent->event_properties['companyId'])->sole()->getKey(),
        );
    }

    protected function assertCompanyOnTrial(CompanyReadModel $company, string $name, string $trialEndsAt): void
    {
        $this->assertSame($name, $company->name);
        $this->assertSame(CompanyStatus::Trial, $company->status);
        $this->assertNull($company->current_billing_plan);
        $this->assertSame($trialEndsAt, $company->trial_ends_at?->toDateTimeString());
    }

    protected function assertRegistrationProjected(CompanyReadModel $company, CreateCompanyCommand $createCompanyCommand): void
    {
        $this->assertSame($createCompanyCommand->brNumber, $company->br_number);
        $this->assertSame($createCompanyCommand->epfNumber, $company->epf_number);
        $this->assertSame($createCompanyCommand->country, $company->country);
        $this->assertSame($createCompanyCommand->owner->getKey(), $company->owner_id);
    }

    protected function assertOwnerMembershipPivotIsUuid(string $companyId, string $ownerUserId): void
    {
        $membershipId = DB::table('company_user')
            ->where('company_id', $companyId)
            ->where('user_id', $ownerUserId)
            ->value('id');

        $this->assertIsString($membershipId);
        $this->assertTrue(Str::isUuid($membershipId), 'company_user.id must be a char(36) UUID (ERD-1-01, R-042)');
    }
}
