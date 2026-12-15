<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Entities\BreachAmendment;
use App\Compliance\Breach\Enums\BreachAmendmentField;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class ReviewABreachIncidentInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_a_breach_incident_then_nothing_is_found(): void
    {
        // Given an incident on Contoso, and Contoso's owner, who is not on the staff list
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When they open the incident's page
        $response = $this->openTheBreachIncidentAs($this->owner, $breachIncident->getKey());

        // Then nothing is found, and no view is recorded
        $this->assertBreachIncidentRefused($response);
    }

    #[Test]
    #[DataProvider('provideUnknownBreachIds')]
    public function when_staff_open_an_unknown_breach_incident_then_nothing_is_found_and_no_view_is_recorded(string $breachId): void
    {
        // Given no incident with this id — a well-formed one or one that is not an id at all
        // When staff open its page
        $response = $this->openTheBreachIncidentAs($this->platformAdmin, $breachId);

        // Then nothing is found, and no view is recorded
        $this->assertBreachIncidentRefused($response);
    }

    #[Test]
    #[DataProvider('provideBreachIncidentFields')]
    public function when_the_page_is_sent_back_what_it_shows_then_the_change_is_refused(string $field, string $lockedProperty): void
    {
        // Given an incident on Contoso open on its page, and what the page shows in the field
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $testable = $this->reviewTheBreachIncident($breachIncident);
        $shownValue = $testable->get($field);

        // When a request sends that value back to the page
        try {
            $testable->set($field, $shownValue);
            $this->fail("The page let {$field} be rewritten.");
        } catch (CannotUpdateLockedPropertyException $cannotUpdateLockedPropertyException) {
            // Then the change is refused, naming the locked property
            $this->assertSame($lockedProperty, $cannotUpdateLockedPropertyException->property);
        }
    }

    // Edge
    #[Test]
    public function when_no_company_count_is_known_then_the_incidents_total_shows_a_dash(): void
    {
        // Given an incident whose one company has no known count
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], null)->createOne();

        // When staff open the incident's page
        $testable = $this->reviewTheBreachIncident($breachIncident);

        // Then the total reads as a dash, never zero
        $testable->assertSeeTextInOrder(['Estimated count', '—', 'Total people', '—']);
    }

    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    #[Test]
    #[DataProvider('provideIncidentStages')]
    public function when_the_incident_is_in_a_given_stage_then_the_page_shows_that_stages_outcome(string $stage): void
    {
        // Given an incident on Contoso at that stage, closed (when it is) by a staff member other than its recorder
        $otherUser = $this->aPlatformAdmin();
        $breachIncident = $this->anIncidentAt($stage, $otherUser);

        // When staff open the incident's page
        $testable = $this->reviewTheBreachIncident($breachIncident);

        // Then the page shows the stage by its word, and the outcome only once the incident is closed
        $this->assertBreachIncidentStageShown($testable, $stage, $otherUser);
    }

    #[Test]
    public function when_the_incident_was_corrected_then_its_corrections_show_newest_first_with_company_and_who(): void
    {
        // Given an incident on Contoso corrected twice — its description on 5 May by the staff member who
        // recorded it, then Contoso's data types on 6 May by another staff member — stored out of that order
        [$breachIncident, $otherUser] = $this->anIncidentCorrectedTwice();

        // When staff open the incident's page
        $testable = $this->reviewTheBreachIncident($breachIncident);

        // Then the 6 May correction comes first, each with its company and who made it
        $this->assertCorrectionsShownNewestFirst($testable, $otherUser);
    }

    // Happy
    #[Test]
    public function when_staff_click_a_company_then_its_page_opens(): void
    {
        // Given an incident naming Contoso
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff open the incident's page
        $testable = $this->reviewTheBreachIncident($breachIncident);

        // Then Contoso's name leads to its company page
        $testable->assertSeeHtml('href="'.ViewCompanyDetail::getUrl(['company' => $this->contosoCompany->getKey()]).'"');
    }

    #[Test]
    public function when_staff_open_a_breach_incident_then_every_fact_and_company_is_shown_and_the_view_is_recorded(): void
    {
        // Given an incident past its deadline whose two companies were notified — Contoso (40 people), whose
        // owner asked Lesily to file and for whom Lesily filed, then Acme Holdings (7 people), added second
        $breachIncident = $this->anIncident()->companiesNotified()->deadlineMissed()->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $this->contosoCompany)->withFigures(['pii'], 40)->filed($this->owner->getKey(), $this->platformAdmin->getKey())->createOne();
        $acmeCompany = Company::factory()->named('Acme Holdings')->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $acmeCompany)->withFigures(['payroll', 'banking'], 7)->notified()->createOne();

        // When staff open the incident's page
        $response = $this->openTheBreachIncidentAs($this->platformAdmin, $breachIncident->getKey());

        // Then every fact of the incident and of each company is shown, people by name, with the sum,
        // and the view is recorded
        $this->assertBreachIncidentShown($response, $breachIncident);
        $this->assertBreachReadAudited($response, $breachIncident);
    }

    protected function openTheBreachIncidentAs(User $user, string $breachIncidentId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/breach-incidents/'.$breachIncidentId));
    }

    protected function assertBreachIncidentRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_admin_viewed']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideBreachIncidentFields(): array
    {
        return [
            'the incident' => ['incident', 'incident'],
            'a key inside the incident, refused as the incident' => ['incident.Stage', 'incident'],
            'the outcome' => ['outcome', 'outcome'],
            'the companies' => ['companies', 'companies'],
            'the total people' => ['totalPeople', 'totalPeople'],
            'the corrections' => ['corrections', 'corrections'],
        ];
    }

    protected function reviewTheBreachIncident(BreachIncidentRecord $breachIncident): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ReviewBreachIncident::class, ['breachIncident' => $breachIncident->getKey()]);
    }

    /**
     * @return array<string, array{'recorded'|'companies_notified'|'resolved'|'false_alarm'}>
     */
    public static function provideIncidentStages(): array
    {
        return [
            'recorded' => ['recorded'],
            'companies notified' => ['companies_notified'],
            'resolved' => ['resolved'],
            'false alarm' => ['false_alarm'],
        ];
    }

    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    protected function anIncidentAt(string $stage, User $otherUser): BreachIncidentRecord
    {
        $breachIncident = (match ($stage) {
            'recorded' => $this->anIncident(),
            'companies_notified' => $this->anIncident()->companiesNotified(),
            'resolved' => $this->anIncident()->resolved()->closedBy($otherUser),
            'false_alarm' => $this->anIncident()->falseAlarm()->closedBy($otherUser),
        })->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $this->contosoCompany)->notified()->createOne();

        return $breachIncident;
    }

    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    protected function assertBreachIncidentStageShown(Testable $testable, string $stage, User $otherUser): void
    {
        $testable->assertSeeTextInOrder(match ($stage) {
            'recorded' => ['Stage', 'Recorded', 'Severity', 'Companies notified on', '—'],
            'companies_notified' => ['Stage', 'Companies notified', 'Severity', 'Companies notified on', '2026-05-05'],
            'resolved' => ['Stage', 'Resolved', 'Severity', 'Outcome', 'Resolved on', '2026-05-09', 'Resolved by', $otherUser->name,
                'Root cause', 'An export had no recipient check.', 'Remediation steps', 'Exports now need a second person to confirm the recipient.',
                'Summary', 'The file was deleted; no further reading was found.'],
            'false_alarm' => ['Stage', 'False alarm', 'Severity', 'Outcome', 'Closed as a false alarm on', '2026-05-05', 'Closed by', $otherUser->name,
                'Reason', 'The recipient was the company\'s own payroll address.', 'Findings', 'No data left the company.'],
        });
        $testable->assertSeeText('No corrections');
        if (in_array($stage, ['recorded', 'companies_notified'], true)) {
            $testable->assertDontSeeText('Outcome');
        }
    }

    /**
     * @return array{0: BreachIncidentRecord, 1: User}
     */
    protected function anIncidentCorrectedTwice(): array
    {
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $otherUser = $this->aPlatformAdmin();
        $breachAmendmentFactory = BreachAmendment::factory()->forIncident($breachIncident);
        $breachAmendmentFactory->amendedAt('2026-05-06 10:00:00')->amendedBy($otherUser)->forCompany($this->contosoCompany)
            ->changing(BreachAmendmentField::DataTypes, ['pii'], ['pii', 'banking'])->withReason('The export held bank details.')->createOne();
        $breachAmendmentFactory->amendedAt('2026-05-05 09:00:00')->createOne();

        return [$breachIncident, $otherUser];
    }

    protected function assertCorrectionsShownNewestFirst(Testable $testable, User $otherUser): void
    {
        $testable->assertSeeTextInOrder([
            'Corrections',
            'Data types', $this->contosoCompany->name, 'pii', 'pii, banking', 'The export held bank details.', $otherUser->name, '2026-05-06',
            'Description', '—', 'A payroll export was emailed to the wrong recipient.', 'Payroll and bank export left on a shared drive',
            'An earlier log entry showed the export reached a second shared folder.', $this->platformAdmin->name, '2026-05-05',
        ]);
    }

    protected function assertBreachIncidentShown(TestResponse $response, BreachIncidentRecord $breachIncident): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder([
            'Incident', $breachIncident->getKey(),
            'Stage', 'Companies notified', 'Severity', 'High', 'Description', $breachIncident->description,
            'Likely consequences', $breachIncident->likely_consequences, 'Measures', $breachIncident->measures,
            'Discovered', '2026-05-04', 'Deadline', '2026-05-07', 'Deadline missed', '2026-05-08',
            'Recorded on', '2026-05-04', 'Recorded by', $this->platformAdmin->name, 'Companies notified on', '2026-05-05',
            ...array_merge(...array_map($this->companyTextOf(...), $this->companiesByName($breachIncident))),
            'Total people', '47',
        ]);
    }

    /**
     * @return list<string>
     */
    protected function companyTextOf(BreachIncidentCompany $breachIncidentCompany): array
    {
        $isContoso = $breachIncidentCompany->company_id === $this->contosoCompany->getKey();

        return [
            'Company', $breachIncidentCompany->company->name,
            'Data types', $isContoso ? 'pii' : 'payroll, banking', 'Estimated count', $isContoso ? '40' : '7',
            'Notified on', '2026-05-05', 'Filing requested on', $isContoso ? '2026-05-06' : '—',
            'Filing requested by', $isContoso ? $this->owner->name : '—', 'Filed on', $isContoso ? '2026-05-07' : '—',
        ];
    }

    /**
     * @return array<int, BreachIncidentCompany>
     */
    protected function companiesByName(BreachIncidentRecord $breachIncident): array
    {
        return BreachIncidentCompany::query()->with('company')->where('breach_incident_id', $breachIncident->getKey())->get()
            ->sortBy(fn (BreachIncidentCompany $breachIncidentCompany): string => $breachIncidentCompany->company->name)
            ->values()
            ->all();
    }
}
