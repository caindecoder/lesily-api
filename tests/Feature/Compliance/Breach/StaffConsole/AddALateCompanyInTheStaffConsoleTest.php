<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Compliance\Breach\Events\BreachCompanyAdded;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class AddALateCompanyInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string COMPANY_ADDED = 'The company is added and told.';

    protected const string LATE_REASON = 'A second payroll export reached this company too.';

    // Sad
    #[Test]
    public function when_staff_add_a_late_company_without_a_reason_then_the_field_shows_why_and_nothing_is_added(): void
    {
        // Given an incident whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff add the other company without a reason
        $testable->callAction('addLateCompany', data: $this->aLateCompanyForm(['reason' => '']));

        // Then the field shows why, and nothing is added
        $testable->assertHasActionErrors(['reason' => 'The reason field is required.']);
        $this->assertNoCompanyAdded($breachId);
    }

    #[Test]
    public function when_the_company_is_already_on_the_incident_then_the_refusal_is_shown_and_the_page_reloads(): void
    {
        // Given an incident on Contoso whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff add Contoso as a company found late
        $testable->callAction('addLateCompany', data: $this->aLateCompanyForm(['companyId' => $this->contosoCompany->getKey()]));

        // Then the refusal is shown, the page reloads, and nothing is added
        $this->assertBreachActionRefused($testable, $breachId, 'The company is already on this breach incident.');
        $this->assertNoCompanyAdded($breachId);
    }

    #[Test]
    public function when_the_incident_is_resolved_after_its_page_opened_then_the_company_is_refused(): void
    {
        // Given an incident whose companies were notified, open on its page, then resolved by another request
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);
        BreachIncident::retrieve($breachId)->resolve($this->aResolutionFor($breachId), $this->platformAdmin)->persist();

        // When staff add the other company from the page they had open
        $testable->callAction('addLateCompany', data: $this->aLateCompanyForm());

        // Then the refusal is shown, the page reloads, and nothing is added
        $this->assertBreachActionRefused($testable, $breachId, 'A company cannot be added to a resolved breach incident.');
        $this->assertNoCompanyAdded($breachId);
    }

    // Edge
    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    #[Test]
    #[DataProvider('provideStagesAndLateCompanyOffer')]
    public function when_the_incident_is_in_a_given_stage_then_a_late_company_is_offered_only_after_the_notices(string $stage, bool $isOffered): void
    {
        // Given an incident at that stage
        $breachIncident = $this->anIncidentAt($stage, $this->aPlatformAdmin());

        // When staff open its page
        $testable = $this->reviewTheBreachIncident($breachIncident->getKey());

        // Then a late company is offered only once the companies are notified
        $isOffered ? $testable->assertActionVisible('addLateCompany') : $testable->assertActionHidden('addLateCompany');
    }

    #[Test]
    public function when_staff_add_a_late_company_with_spaces_around_the_reason_then_it_is_stored_without_them(): void
    {
        // Given an incident whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff add the other company, typing spaces around the reason
        $testable->callAction('addLateCompany', data: $this->aLateCompanyForm(['reason' => $this->withSpacesAround(self::LATE_REASON)]));

        // Then the company is stored with the reason as typed between the spaces, and the success is shown
        $this->assertLateCompanyStored($breachId, $this->otherCompany);
        $this->assertBreachActionSucceeded($testable, $breachId, self::COMPANY_ADDED);
    }

    // Happy
    #[Test]
    public function when_staff_add_a_company_found_late_then_it_is_stored_told_and_shown(): void
    {
        // Given an incident whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff add the other company with its data types, count and reason
        $testable->callAction('addLateCompany', data: $this->aLateCompanyForm());

        // Then the company is stored on the incident and told, the success is shown, and the page reloads
        $this->assertLateCompanyStored($breachId, $this->otherCompany);
        $this->assertBreachActionSucceeded($testable, $breachId, self::COMPANY_ADDED);
    }

    #[Test]
    public function when_staff_add_a_late_company_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given an incident whose companies were notified, open on its page from a known device, its late-company form open
        $this->fromADevice();
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $snapshot = $this->mountedOnTheConsole($this->openTheBreachIncidentAs($this->platformAdmin, $breachId), ReviewBreachIncident::class, 'addLateCompany');

        // When staff submit the other company found late
        $response = $this->submitTheMountedForm($snapshot, $this->aLateCompanyForm());

        // Then the addition's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function aLateCompanyForm(array $overrides = []): array
    {
        return [
            'companyId' => $this->otherCompany->getKey(),
            'dataTypes' => ['pii', 'banking'],
            'estimatedCount' => 12,
            'reason' => self::LATE_REASON,
            ...$overrides,
        ];
    }

    protected function assertNoCompanyAdded(string $breachId): void
    {
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', BreachCompanyAdded::class)->where('aggregate_uuid', $breachId)->count());
        $this->assertDatabaseCount('breach_incident_companies', 1);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideStagesAndLateCompanyOffer(): array
    {
        return [
            'recorded' => ['recorded', false],
            'companies notified' => ['companies_notified', true],
            'resolved' => ['resolved', false],
            'false alarm' => ['false_alarm', false],
        ];
    }

    protected function assertLateCompanyStored(string $breachId, Company $company): void
    {
        $properties = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachCompanyAdded::class)->sole()->event_properties;
        $this->assertSame(
            [$company->getKey(), ['pii', 'banking'], 12, self::LATE_REASON, $this->platformAdmin->getKey()],
            [$properties['companyId'], $properties['dataTypes'], $properties['estimatedCount'], $properties['reason'], $properties['addedByUserId']],
        );
        $this->assertNotNull(BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->where('company_id', $company->getKey())->sole()->notified_at);
        $this->assertDatabaseHas('audit_trail', ['action' => 'breach_company_added', 'severity' => 'critical', 'subject_id' => $breachId]);
    }
}
