<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Enums\BreachSeverity;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\IO\Filament\Pages\ListBreachIncidents;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class BrowseBreachIncidentsInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const array STAGE_WORDS = [
        'recorded' => 'Recorded',
        'companies_notified' => 'Companies notified',
        'resolved' => 'Resolved',
        'false_alarm' => 'False alarm',
    ];

    protected const array SEVERITY_WORDS = [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
        'critical' => 'Critical',
    ];

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_the_breach_queue_then_nothing_is_found(): void
    {
        // Given an incident on Contoso, and Contoso's owner, who is not on the staff list
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When they open the breach queue
        $response = $this->openTheBreachQueueAs($this->owner);

        // Then nothing is found, and no view is recorded
        $this->assertBreachQueueRefused($response);
    }

    #[Test]
    public function when_the_queue_is_opened_for_a_malformed_company_then_staff_see_the_refusal_and_no_incidents(): void
    {
        // Given an incident on Contoso
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff open the queue for a company id that is not one
        $testable = $this->browseTheBreachQueue('not-a-company-id');

        // Then staff see the refusal, no incident is shown, and no view is recorded
        $this->assertBreachRefusalShown($testable);
    }

    #[Test]
    public function when_the_company_the_queue_is_narrowed_to_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given Contoso's queue is open, and another company the ready-made admin owns
        $testable = $this->browseTheBreachQueue($this->company->getKey());
        $otherCompany = $this->aCompanyOwnedByTheAdmin();

        // When a request rewrites the company the queue is narrowed to
        try {
            $testable->set('companyId', $otherCompany->getKey());
            $this->fail('The queue let its company be rewritten.');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, and only Contoso's view is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        }
    }

    #[Test]
    public function when_a_refused_stage_reaches_the_queue_then_staff_see_the_refusal_and_no_incidents(): void
    {
        // Given Contoso's incident, listed on the open queue
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $testable = $this->browseTheBreachQueue();

        // When a request sets a stage the queue does not know
        $testable->set('tableFilters.stage.value', 'archived');

        // Then the refusal is shown and no incident is listed
        $testable->assertNotified('The selected stage is invalid.');
        $testable->assertCountTableRecords(0);
    }

    #[Test]
    #[DataProvider('provideUnreadableBreachQueueStates')]
    public function when_the_breach_queue_is_sent_state_it_cannot_read_then_staff_see_the_refusal_and_no_incidents(string $statePath, mixed $value): void
    {
        // Given Contoso's incident, listed on the open queue
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $testable = $this->browseTheBreachQueue();

        // When a request sets the queue's table state in a shape it cannot read
        $testable->set($statePath, $value);

        // Then staff see the refusal, no incident is shown, and only the opening's view is recorded
        $this->assertTableStateRefused($testable, AuditAction::BreachQueueViewed);
    }

    // Edge
    #[Test]
    public function when_no_incident_is_recorded_then_the_queue_says_so(): void
    {
        // Given no incident anywhere
        // When staff open the queue
        $testable = $this->browseTheBreachQueue();

        // Then the page says there are none
        $this->assertNoBreachIncidentsQueued($testable);
    }

    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_latest_deadline_is_shown(): void
    {
        // Given sixteen incidents, one more than a page, due one a day
        $breachIncidents = $this->sixteenIncidents();

        // When staff turn to the second page
        $testable = $this->browseTheBreachQueue()->call('gotoPage', 2);

        // Then only the incident due last is shown
        $this->assertBreachPageShowsOnly($testable, $breachIncidents[15]);
    }

    #[Test]
    public function when_no_company_count_is_known_then_the_total_shows_a_dash(): void
    {
        // Given an incident whose one company has no known count
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], null)->createOne();

        // When staff open the queue
        $testable = $this->browseTheBreachQueue();

        // Then the incident's total reads as a dash, never zero
        $this->assertTotalShownAsADash($testable, $breachIncident);
    }

    // Happy
    #[Test]
    public function when_staff_filter_by_stage_then_the_filter_offers_each_stage_by_its_word_and_only_that_stage_is_shown(): void
    {
        // Given one incident at each of the four stages
        $this->anIncident()->createOne();
        $this->anIncident()->companiesNotified()->createOne();
        $resolvedBreachIncident = $this->anIncident()->resolved()->createOne();
        $this->anIncident()->falseAlarm()->createOne();

        // When staff filter the queue to resolved incidents
        $testable = $this->browseTheBreachQueue()->filterTable('stage', 'resolved');

        // Then the filter offers each stage by its word, and only the resolved incident is shown
        $this->assertStageFilteredTo($testable, $resolvedBreachIncident);
    }

    #[Test]
    public function when_the_queue_is_opened_for_one_company_then_only_its_incidents_are_shown(): void
    {
        // Given an incident naming Contoso, and one naming only another company
        $contososBreachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $this->anIncident()->withCompany($this->otherCompany, ['pii'], 7)->createOne();

        // When staff open the queue for Contoso
        $testable = $this->browseTheBreachQueue($this->company->getKey());

        // Then only Contoso's incident is shown
        $this->assertOnlyBreachIncidentShown($testable, $contososBreachIncident);
    }

    #[Test]
    public function when_staff_click_an_incident_then_its_page_opens(): void
    {
        // Given an incident on Contoso
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff click the incident's row
        $recordUrl = $this->breachIncidentRowLinkOf($breachIncident);

        // Then it leads to the incident's page
        $this->assertSame(ReviewBreachIncident::getUrl(['breachIncident' => $breachIncident->getKey()]), $recordUrl);
    }

    #[Test]
    public function when_staff_open_the_breach_queue_then_each_incident_shows_its_details_soonest_first_and_the_view_is_recorded(): void
    {
        // Given four incidents created latest deadline first — a false alarm, a resolved one, a notified one
        // that missed its deadline, and a recorded one — each with its own severity, description and counts
        $breachIncidents = $this->fourIncidentsCreatedAgainstTheSort();

        // When staff open the breach queue
        $response = $this->openTheBreachQueueAs($this->platformAdmin);

        // Then each incident shows its details soonest deadline first, and the view is recorded
        $this->assertIncidentsShownSoonestFirst($response, $breachIncidents);
        $this->assertBreachQueueReadAudited($response, ['filters' => [], 'result_count' => 4, 'page' => 1]);
    }

    protected function openTheBreachQueueAs(User $user, string $query = ''): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/breach-incidents'.$query));
    }

    protected function assertBreachQueueRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_queue_viewed']);
    }

    protected function browseTheBreachQueue(?string $companyId = null): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::withQueryParams($companyId === null ? [] : ['company' => $companyId])
            ->test(ListBreachIncidents::class);
    }

    protected function assertBreachRefusalShown(Testable $testable): void
    {
        $testable->assertNotified('The company id field must be a valid UUID.');
        $testable->assertCountTableRecords(0);
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_queue_viewed']);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideUnreadableBreachQueueStates(): array
    {
        return [
            'page as text' => ['paginators.page', 'abc'],
            'filters cleared' => ['tableFilters', null],
            'stage as a word' => ['tableFilters.stage', 'recorded'],
            'stage value as a list' => ['tableFilters.stage.value', ['recorded']],
        ];
    }

    protected function assertNoBreachIncidentsQueued(Testable $testable): void
    {
        $testable->assertSeeText('No breach incidents');
        $testable->assertCountTableRecords(0);
    }

    protected function assertBreachPageShowsOnly(Testable $testable, BreachIncidentRecord $breachIncident): void
    {
        $testable->assertCanSeeTableRecords([$breachIncident]);
        $component = $testable->instance();
        $this->assertInstanceOf(ListBreachIncidents::class, $component);
        $breachIncidents = $component->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $breachIncidents);
        $this->assertCount(1, $breachIncidents->items());
    }

    protected function assertTotalShownAsADash(Testable $testable, BreachIncidentRecord $breachIncident): void
    {
        $testable->assertTableColumnStateSet('companies_sum_estimated_count', null, $breachIncident);
        $testable->assertTableColumnExists('companies_sum_estimated_count', fn (TextColumn $textColumn): bool => $textColumn->getPlaceholder() === '—');
    }

    protected function assertStageFilteredTo(Testable $testable, BreachIncidentRecord $breachIncident): void
    {
        $testable->assertTableFilterExists('stage', fn (SelectFilter $selectFilter): bool => $selectFilter->getOptions() === self::STAGE_WORDS);
        $this->assertOnlyBreachIncidentShown($testable, $breachIncident);
    }

    protected function assertOnlyBreachIncidentShown(Testable $testable, BreachIncidentRecord $breachIncident): void
    {
        $testable->assertCanSeeTableRecords([$breachIncident]);
        $testable->assertCountTableRecords(1);
    }

    protected function breachIncidentRowLinkOf(BreachIncidentRecord $breachIncident): ?string
    {
        $component = $this->browseTheBreachQueue()->instance();
        if (! $component instanceof ListBreachIncidents) {
            $this->fail('The breach queue page is not the breach list.');
        }

        return $component->getTable()->getRecordUrl($breachIncident);
    }

    /**
     * @return list<BreachIncidentRecord>
     */
    protected function fourIncidentsCreatedAgainstTheSort(): array
    {
        $falseAlarmBreachIncident = $this->anIncident()->dueAt('2026-05-12 09:00:00')->ofSeverity(BreachSeverity::Low)->describedAs('Bank file sent to a supplier')
            ->falseAlarm()->withCompany($this->contosoCompany, ['banking'], 5)->createOne();
        $resolvedBreachIncident = $this->anIncident()->dueAt('2026-05-10 09:00:00')->ofSeverity(BreachSeverity::Critical)->describedAs('Laptop with payroll exports stolen')
            ->resolved()->withCompany($this->contosoCompany, ['payroll'], 30)->withCompany($this->otherCompany, ['payroll'], 12)->createOne();
        $missedBreachIncident = $this->anIncident()->dueAt('2026-05-08 09:00:00')->ofSeverity(BreachSeverity::Medium)->describedAs('Payslips mailed to old addresses')
            ->companiesNotified()->deadlineMissed()->withCompany($this->otherCompany, ['pii'], 9)->createOne();
        $recordedBreachIncident = $this->anIncident()->dueAt('2026-05-06 09:00:00')->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        return [$recordedBreachIncident, $missedBreachIncident, $resolvedBreachIncident, $falseAlarmBreachIncident];
    }

    /**
     * @param  list<BreachIncidentRecord>  $breachIncidents
     */
    protected function assertIncidentsShownSoonestFirst(TestResponse $response, array $breachIncidents): void
    {
        $this->assertCount(4, $breachIncidents);
        $response->assertOk();
        $response->assertSeeTextInOrder(array_merge(...array_map($this->rowTextOf(...), $breachIncidents)));
    }

    /**
     * @return list<string>
     */
    protected function rowTextOf(BreachIncidentRecord $breachIncident): array
    {
        return [
            self::STAGE_WORDS[$breachIncident->stage->value],
            self::SEVERITY_WORDS[$breachIncident->severity->value],
            $breachIncident->description,
            $breachIncident->date_discovered->format('Y-m-d'),
            $breachIncident->deadline->format('Y-m-d'),
            $breachIncident->deadline_missed_at?->format('Y-m-d') ?? '—',
            $breachIncident->companies_notified_at?->format('Y-m-d') ?? '—',
            $breachIncident->resolved_at?->format('Y-m-d') ?? '—',
            $breachIncident->false_alarm_at?->format('Y-m-d') ?? '—',
            (string) $breachIncident->companies()->count(),
            (string) $breachIncident->companies()->sum('estimated_count'),
        ];
    }
}
