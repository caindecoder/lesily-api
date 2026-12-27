<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachRecorded;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\IO\Filament\Pages\ListBreachIncidents;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class RecordABreachIncidentInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string BREACH_RECORDED = 'The breach is recorded.';

    protected const array ENTERED_BREACH = [
        'description' => 'An HR laptop holding payroll exports was left in a taxi.',
        'likelyConsequences' => 'Names, NIC numbers and salaries may be read by whoever finds it.',
        'measures' => 'The laptop was wiped remotely and the taxi firm was asked to return it.',
        'dateDiscovered' => '2026-05-04 14:05:09',
        'severity' => 'low',
    ];

    // Sad
    #[Test]
    public function when_staff_record_a_breach_without_saying_what_happened_then_the_field_shows_why_and_nothing_is_recorded(): void
    {
        // Given the breach queue is open
        $testable = $this->browseTheBreachQueue();

        // When staff record a breach without saying what happened
        $testable->callAction('recordBreach', data: $this->aRecordForm(['description' => '']));

        // Then the field shows why, and nothing is recorded
        $testable->assertHasActionErrors(['description' => 'The description field is required.']);
        $this->assertNothingRecorded();
    }

    #[Test]
    public function when_staff_leave_the_discovery_moment_empty_then_the_field_shows_why_and_nothing_is_recorded(): void
    {
        // Given the breach queue is open
        $testable = $this->browseTheBreachQueue();

        // When staff record a breach without saying when it was discovered
        $testable->callAction('recordBreach', data: $this->aRecordForm(['dateDiscovered' => null]));

        // Then the field shows why, and nothing is recorded
        $testable->assertHasActionErrors(['dateDiscovered' => 'The date discovered field is required.']);
        $this->assertNothingRecorded();
    }

    #[Test]
    public function when_a_company_row_has_no_data_types_then_that_row_shows_why_and_nothing_is_recorded(): void
    {
        // Given the breach queue is open
        $testable = $this->browseTheBreachQueue();

        // When staff record a breach whose company row names no data types
        $testable->callAction('recordBreach', data: $this->aRecordForm(['companies' => [
            'contoso-row' => ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => [], 'estimatedCount' => 40],
        ]]));

        // Then that row shows why, and nothing is recorded
        $testable->assertHasActionErrors(['companies.contoso-row.dataTypes' => 'The companies.0.dataTypes field is required.']);
        $this->assertNothingRecorded();
    }

    #[Test]
    public function when_the_same_record_form_is_submitted_twice_then_the_second_is_refused_and_one_incident_is_recorded(): void
    {
        // Given the record form is open on the breach queue, and was submitted once
        $snapshot = $this->theRecordFormOnTheConsole();
        $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // When staff submit the same form again
        $response = $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // Then the second is refused on the page, and one incident is recorded
        $this->assertRefusedWithoutReload($response, self::FORM_ALREADY_SUBMITTED);
        $this->assertOneIncidentRecorded();
    }

    #[Test]
    public function when_recording_fails_then_the_failure_is_raised_and_nothing_is_recorded(): void
    {
        // Given the record form is open on the breach queue, and the next audit entry — the record's — fails
        $snapshot = $this->theRecordFormOnTheConsole();
        $this->failTheNextAuditEntry();

        // When staff submit the form
        $response = $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // Then the failure is raised, and nothing is recorded
        $response->assertInternalServerError();
        $this->assertNothingRecorded();
    }

    #[Test]
    public function when_the_record_form_token_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given the breach queue is open with its form token
        $testable = $this->browseTheBreachQueue();

        // When a client changes the token
        try {
            $testable->set('formToken', 'a-token-of-their-own');
            $this->fail('the form token was changed');
        } catch (CannotUpdateLockedPropertyException $cannotUpdateLockedPropertyException) {
            // Then the change is refused, naming the token
            $this->assertSame('formToken', $cannotUpdateLockedPropertyException->property);
        }
    }

    // Edge
    #[Test]
    public function when_staff_correct_a_refused_record_form_and_submit_it_again_then_it_is_recorded(): void
    {
        // Given the record form is open on the breach queue, and was submitted once without saying what happened
        $snapshot = $this->theRecordFormOnTheConsole();
        $this->submitTheMountedForm($snapshot, $this->aRecordForm(['description' => '']));

        // When staff submit the same form again with what happened
        $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // Then the breach is recorded
        $this->assertOneIncidentRecorded();
    }

    #[Test]
    public function when_staff_submit_the_record_form_again_after_it_failed_then_it_is_recorded_and_its_page_opens(): void
    {
        // Given the record form is open on the breach queue, the next audit entry fails, and the form was submitted once
        $snapshot = $this->theRecordFormOnTheConsole();
        $this->failTheNextAuditEntry();
        $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // When staff submit the same form again
        $response = $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // Then the breach is recorded, and its page opens
        $this->assertOneIncidentRecorded();
        $this->assertSentToTheRecordedIncident($response);
    }

    #[Test]
    public function when_staff_record_a_second_breach_from_a_fresh_queue_then_it_is_recorded_too(): void
    {
        // Given a breach already recorded from the breach queue
        $this->browseTheBreachQueue()->callAction('recordBreach', data: $this->aRecordForm());

        // When staff open the queue again and record a second breach
        $this->browseTheBreachQueue()->callAction('recordBreach', data: $this->aRecordForm());

        // Then both breaches are recorded
        $this->assertDatabaseCount('breach_incidents', 2);
        $this->assertSame(2, LesilyStoredEvent::query()->where('event_class', BreachRecorded::class)->count());
    }

    #[Test]
    public function when_companies_share_a_name_then_they_are_offered_by_name_then_br_number(): void
    {
        // Given three companies stored against the order they are offered in, two sharing a name
        $lankaNineCompany = Company::factory()->named('Acme Lanka')->registeredAs('PV 9', 'EPF-A9')->create();
        $lankaOneCompany = Company::factory()->named('Acme Lanka')->registeredAs('PV 1', 'EPF-A1')->create();
        $holdingsCompany = Company::factory()->named('Acme Holdings')->registeredAs('PV 5', 'EPF-A5')->create();

        // When staff search the company choices for the shared word
        $offeredLabels = $this->companiesOfferedFor('Acme');

        // Then they are offered by name, a shared name by BR number
        $this->assertSame([
            $holdingsCompany->getKey() => 'Acme Holdings (PV 5)',
            $lankaOneCompany->getKey() => 'Acme Lanka (PV 1)',
            $lankaNineCompany->getKey() => 'Acme Lanka (PV 9)',
        ], $offeredLabels);
    }

    #[Test]
    public function when_more_companies_match_than_the_choices_hold_then_the_first_twenty_by_name_are_offered(): void
    {
        // Given twenty-one companies sharing a word, stored last name first
        $companies = collect(range(21, 1))
            ->map(fn (int $number): Company => Company::factory()->named(sprintf('Zed %02d', $number))->registeredAs("ZD {$number}", "EPF-ZD {$number}")->create())
            ->sortBy('name')
            ->values();

        // When staff search the company choices for that word
        $offeredLabels = $this->companiesOfferedFor('Zed');

        // Then the first twenty by name are offered, and the twenty-first is not
        $this->assertSame(
            $companies->take(20)->mapWithKeys(fn (Company $company): array => [$company->getKey() => "{$company->name} ({$company->br_number})"])->all(),
            $offeredLabels,
        );
    }

    #[Test]
    #[DataProvider('provideWildcardSearches')]
    public function when_staff_search_with_a_wildcard_then_only_names_holding_it_are_offered(string $search, string $name): void
    {
        // Given a company whose name holds the character, beside Contoso and another company whose names do not
        $holdingCompany = Company::factory()->named($name)->create();

        // When staff search the company choices for that character alone
        $offeredLabels = $this->companiesOfferedFor($search);

        // Then only the company holding it is offered
        $this->assertSame([$holdingCompany->getKey() => "{$holdingCompany->name} ({$holdingCompany->br_number})"], $offeredLabels);
    }

    #[Test]
    public function when_staff_record_a_breach_with_spaces_around_its_texts_then_they_are_stored_without_them(): void
    {
        // Given the breach queue is open
        $testable = $this->browseTheBreachQueue();

        // When staff record a breach on two companies, typing spaces around its description, consequences and measures
        $testable->callAction('recordBreach', data: [
            ...$this->anEnteredBreachForm(),
            'description' => $this->withSpacesAround(self::ENTERED_BREACH['description']),
            'likelyConsequences' => $this->withSpacesAround(self::ENTERED_BREACH['likelyConsequences']),
            'measures' => $this->withSpacesAround(self::ENTERED_BREACH['measures']),
        ]);

        // Then the breach is recorded with each text as typed between the spaces, the success is shown, and its page opens
        $this->assertRecordedAsEntered($testable);
    }

    // Happy
    #[Test]
    public function when_staff_search_companies_by_name_then_only_the_matching_companies_are_offered(): void
    {
        // Given Contoso and another company named apart from it
        $this->otherCompany->update(['name' => 'Northwind Traders']);

        // When staff search the company choices for a part inside Contoso's name
        $offeredLabels = $this->companiesOfferedFor('ntos');

        // Then only Contoso is offered, by its name and BR number
        $this->assertSame([$this->contosoCompany->getKey() => "{$this->contosoCompany->name} ({$this->contosoCompany->br_number})"], $offeredLabels);
    }

    #[Test]
    public function when_staff_record_a_breach_then_it_is_recorded_as_entered_and_its_page_opens(): void
    {
        // Given the breach queue is open
        $testable = $this->browseTheBreachQueue();

        // When staff record a breach on two companies, every fact a value of its own
        $testable->callAction('recordBreach', data: $this->anEnteredBreachForm());

        // Then the breach is recorded as entered, the success is shown, and its page opens
        $this->assertRecordedAsEntered($testable);
    }

    #[Test]
    public function when_staff_record_a_breach_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given the record form is open on the breach queue from a known device
        $this->fromADevice();
        $snapshot = $this->theRecordFormOnTheConsole();

        // When staff submit the form
        $response = $this->submitTheMountedForm($snapshot, $this->aRecordForm());

        // Then the incident's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function aRecordForm(array $overrides = []): array
    {
        $payload = $this->validPayload();

        return [
            ...$payload,
            'dateDiscovered' => CarbonImmutable::parse($payload['dateDiscovered'])->format('Y-m-d H:i:s'),
            'companies' => ['contoso-row' => $payload['companies'][0]],
            ...$overrides,
        ];
    }

    protected function theRecordFormOnTheConsole(): string
    {
        return $this->mountedOnTheConsole($this->openTheBreachQueueAs($this->platformAdmin), ListBreachIncidents::class, 'recordBreach');
    }

    protected function assertOneIncidentRecorded(): void
    {
        $this->assertDatabaseCount('breach_incidents', 1);
        $this->assertSame(1, LesilyStoredEvent::query()->where('event_class', BreachRecorded::class)->count());
    }

    protected function assertSentToTheRecordedIncident(TestResponse $response): void
    {
        $redirectUrl = $response->json('components.0.effects.redirect');
        $this->assertIsString($redirectUrl);
        $this->assertSame(ReviewBreachIncident::getUrl(['breachIncident' => BreachIncidentRecord::query()->sole()->getKey()]), $redirectUrl);
    }

    /**
     * @return array<string, string>
     */
    protected function companiesOfferedFor(string $search): array
    {
        $testable = $this->browseTheBreachQueue()
            ->mountAction('recordBreach')
            ->fillForm(['companies' => ['picker-row' => ['companyId' => null, 'dataTypes' => [], 'estimatedCount' => null]]]);
        $offeredLabels = [];
        $testable->assertFormFieldExists('companies.picker-row.companyId', function (Select $select) use ($search, &$offeredLabels): bool {
            $offeredLabels = $select->getSearchResults($search);

            return true;
        });

        return $offeredLabels;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideWildcardSearches(): array
    {
        return [
            'a percent sign' => ['%', 'Acme 100% Lanka'],
            'an underscore' => ['_', 'Acme_Lanka'],
            'a backslash' => ['\\', 'Acme\\Lanka'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function anEnteredBreachForm(): array
    {
        return $this->aRecordForm([...self::ENTERED_BREACH, 'companies' => [
            'contoso-row' => ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['nic', 'payroll'], 'estimatedCount' => 25],
            'other-row' => ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['banking'], 'estimatedCount' => null],
        ]]);
    }

    protected function assertRecordedAsEntered(Testable $testable): void
    {
        $breachIncident = BreachIncidentRecord::query()->sole();
        $this->assertSame(
            [...array_values(self::ENTERED_BREACH)],
            [$breachIncident->description, $breachIncident->likely_consequences, $breachIncident->measures, $breachIncident->date_discovered->utc()->format('Y-m-d H:i:s'), $breachIncident->severity->value],
        );
        $this->assertIncidentProjected($breachIncident->getKey(), [
            $this->contosoCompany->getKey() => [['nic', 'payroll'], 25],
            $this->otherCompany->getKey() => [['banking'], null],
        ]);
        $testable->assertNotified(Notification::make()->title(self::BREACH_RECORDED)->success());
        $testable->assertRedirect(ReviewBreachIncident::getUrl(['breachIncident' => $breachIncident->getKey()]));
    }
}
