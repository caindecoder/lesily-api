<?php

namespace Tests\Feature\Compliance\Breach;

use RuntimeException;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use Tests\Concerns\AssertsFilterEmptyValueRejection;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachQueueCommand;

class ReviewBreachIncidentQueueTest extends BreachIncidentsTestCase
{
    use AssertsFilterEmptyValueRejection;

    // Sad
    /**
     * @param  array<string, mixed>  $filters
     */
    #[Test]
    #[DataProvider('provideInvalidQueueQueries')]
    public function when_the_filter_is_invalid_then_it_is_refused(array $filters, string $field, string $message): void
    {
        // Given a recorded incident
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff review the queue with this filter
        try {
            $this->reviewTheQueue($filters);
            $this->fail('The queue read was not refused.');
        } catch (ValidationException $validationException) {
            // Then the filter is refused on its field and no read is recorded
            $this->assertFieldRefused($validationException, $field, $message);
        }
        $this->assertNoQueueReadRecorded();
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_the_queue_is_not_shown(): void
    {
        // Given an incident, and an audit write that fails after its row is inserted —
        // only the read's transaction can take the row back out
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff review the queue
        try {
            $this->reviewTheQueue([]);
            $this->fail('The queue read did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then the read fails, and the evidence row was rolled back with it
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNoQueueReadRecorded();
    }

    #[Test]
    #[DataProvider('provideEmptyFilterValues')]
    public function when_a_breach_filter_is_built_with_an_empty_value_then_it_is_rejected(string $field, string $value): void
    {
        // Given an empty value for a whitelisted filter key

        // When the filter is built directly, then construction is rejected on that field
        $this->assertEmptyFilterValueRejected(ReviewBreachQueueCommand::class, $field, $value);
    }

    // Edge
    #[Test]
    public function when_no_incident_is_recorded_then_an_empty_page_is_shown_and_the_read_is_audited(): void
    {
        // Given no incident anywhere
        // When staff review the queue
        $breachIncidents = $this->reviewTheQueue([]);

        // Then the page is empty, and the read still left its evidence
        $this->assertListed($breachIncidents, []);
        $this->assertPageIs($breachIncidents, [1, 15, 0, 1]);
        $this->assertBreachQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_the_company_filter_names_no_incident_then_an_empty_page_is_shown_and_the_read_is_audited(): void
    {
        // Given an incident on Contoso, and a company id no incident names
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $unnamedCompanyId = (string) Str::uuid7();

        // When staff review the queue filtered to that company
        $breachIncidents = $this->reviewTheQueue(['company_id' => $unnamedCompanyId]);

        // Then the page is empty, and the read records the company filter
        $this->assertListed($breachIncidents, []);
        $this->assertBreachQueueReadAudited($this->staffOrigin(), ['filters' => ['company_id' => $unnamedCompanyId], 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_deadlines_tie_then_the_order_falls_back_to_the_id(): void
    {
        // Given three incidents due at the same instant, created highest id first
        $tied = array_map(
            fn (string $id): BreachIncidentRecord => $this->anIncident()->identifiedAs($id)->dueAt('2026-05-12 09:00:00')->createOne(),
            ['0199a3f0-0000-7000-8000-000000000003', '0199a3f0-0000-7000-8000-000000000002', '0199a3f0-0000-7000-8000-000000000001'],
        );

        // When staff review the queue
        $breachIncidents = $this->reviewTheQueue([]);

        // Then the tie falls back to the lowest id first — pages can never duplicate or skip a tied incident
        $this->assertListed($breachIncidents, array_reverse($tied));
    }

    #[Test]
    public function when_the_queue_spans_pages_then_each_page_is_read_and_audited_on_its_own(): void
    {
        // Given sixteen incidents due on consecutive days
        $incidents = $this->sixteenIncidents();

        // When staff ask for the second page of ten
        $breachIncidents = $this->reviewTheQueue(['page' => 2, 'per_page' => 10]);

        // Then the last six are listed, and this page's read is recorded on its own
        $this->assertListed($breachIncidents, array_slice($incidents, 10));
        $this->assertPageIs($breachIncidents, [2, 10, 16, 2]);
        $this->assertBreachQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 6, 'page' => 2]);
    }

    #[Test]
    public function when_a_page_is_supplied_outside_the_command_then_it_is_ignored(): void
    {
        // Given sixteen incidents — two pages at the default size — and a request carrying page 2 outside the command
        $this->sixteenIncidents();
        request()->merge(['page' => 2]);

        // When staff review the queue without a page
        $breachIncidents = $this->reviewTheQueue([]);

        // Then the first page comes back
        $this->assertPageIs($breachIncidents, [1, 15, 16, 2]);
    }

    #[Test]
    public function when_no_company_count_is_known_then_the_row_total_is_empty(): void
    {
        // Given an incident whose two companies have not yet counted the people affected
        $this->anIncident()
            ->withCompany($this->contosoCompany, ['pii'], null)
            ->withCompany($this->otherCompany, ['payroll'], null)
            ->createOne();

        // When staff review the queue
        $breachIncidents = $this->reviewTheQueue([]);

        // Then the row counts both companies but holds no total — an unknown count is not zero
        $breachIncident = $breachIncidents->items()[0];
        $this->assertSame([2, null], [$breachIncident->companies_count, $breachIncident->companies_sum_estimated_count]);
    }

    #[Test]
    public function when_incidents_are_past_their_first_stage_then_each_row_shows_its_stage_stamps(): void
    {
        // Given an incident that missed its deadline and was resolved, and one closed as a false alarm a week later
        $resolvedBreachIncident = $this->anIncident()->deadlineMissed()->resolved()->createOne();
        $falseAlarmBreachIncident = $this->anIncident()->dueAt('2026-05-14 14:00:00')->falseAlarm()->createOne();

        // When staff review the queue
        $breachIncidents = $this->reviewTheQueue([]);

        // Then each row carries its own stage stamps, each in its own field
        $this->assertListed($breachIncidents, [$resolvedBreachIncident, $falseAlarmBreachIncident]);
        $this->assertSame(
            [
                ['2026-05-08T00:00:00.000000Z', '2026-05-05T14:00:00.000000Z', '2026-05-09T14:00:00.000000Z', null],
                [null, null, null, '2026-05-12T14:00:00.000000Z'],
            ],
            array_map(
                fn (BreachIncidentRecord $breachIncident): array => [
                    $breachIncident->deadline_missed_at?->toISOString(), $breachIncident->companies_notified_at?->toISOString(),
                    $breachIncident->resolved_at?->toISOString(), $breachIncident->false_alarm_at?->toISOString(),
                ],
                $breachIncidents->items(),
            ),
        );
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_queue_read_keeps_them_cut_to_size(): void
    {
        // Given a recorded incident, and a staff origin whose browser and request id are 300 characters each
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff review the queue from that origin
        $this->reviewTheQueue([], $this->oversizedStaffOrigin());

        // Then the read's row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachQueueViewed);
    }

    // Happy
    #[Test]
    #[DataProvider('provideStages')]
    public function when_the_stage_filter_is_set_then_only_incidents_at_that_stage_are_listed(string $stage): void
    {
        // Given one incident at each of the four stages
        $atStage = [
            'recorded' => $this->anIncident()->createOne(),
            'companies_notified' => $this->anIncident()->companiesNotified()->createOne(),
            'resolved' => $this->anIncident()->resolved()->createOne(),
            'false_alarm' => $this->anIncident()->falseAlarm()->createOne(),
        ];

        // When staff filter the queue by this stage
        $breachIncidents = $this->reviewTheQueue(['stage' => $stage]);

        // Then only that stage's incident is listed, and the filter is recorded with the read
        $this->assertListed($breachIncidents, [$atStage[$stage]]);
        $this->assertBreachQueueReadAudited($this->staffOrigin(), ['filters' => ['stage' => $stage], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_the_queue_is_filtered_by_company_then_only_incidents_naming_it_are_listed_whole(): void
    {
        // Given an incident naming Contoso (40 people) and another company (7), and an earlier-due one
        // naming only the other company
        $contososBreachIncident = $this->anIncident()->dueAt('2026-05-10 09:00:00')->withCompany($this->contosoCompany, ['pii'], 40)->withCompany($this->otherCompany, ['payroll'], 7)->createOne();
        $this->anIncident()->dueAt('2026-05-08 09:00:00')->withCompany($this->otherCompany, ['pii'], 3)->createOne();

        // When staff filter the queue to Contoso
        $breachIncidents = $this->reviewTheQueue(['company_id' => $this->contosoCompany->getKey()]);

        // Then only Contoso's incident is listed, still counting both companies, and the filter is recorded
        $this->assertListedWhole($breachIncidents, $contososBreachIncident);
        $this->assertBreachQueueReadAudited($this->staffOrigin(), ['filters' => ['company_id' => $this->contosoCompany->getKey()], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_stage_and_company_filters_combine_then_only_the_intersection_is_listed(): void
    {
        // Given Contoso's recorded incident, Contoso's notified one, and the other company's notified one
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $notifiedBreachIncident = $this->anIncident()->companiesNotified()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $this->anIncident()->companiesNotified()->withCompany($this->otherCompany, ['pii'], 7)->createOne();

        // When staff filter the queue to Contoso's notified incidents
        $breachIncidents = $this->reviewTheQueue(['stage' => 'companies_notified', 'company_id' => $this->contosoCompany->getKey()]);

        // Then only Contoso's notified incident is listed
        $this->assertListed($breachIncidents, [$notifiedBreachIncident]);
    }

    #[Test]
    public function when_the_queue_is_opened_then_incidents_are_listed_soonest_deadline_first(): void
    {
        // Given three incidents recorded out of deadline order
        $dueLastBreachIncident = $this->anIncident()->dueAt('2026-05-12 09:00:00')->createOne();
        $dueFirstBreachIncident = $this->anIncident()->dueAt('2026-05-10 09:00:00')->createOne();
        $dueSecondBreachIncident = $this->anIncident()->dueAt('2026-05-11 09:00:00')->createOne();

        // When staff review the queue
        $breachIncidents = $this->reviewTheQueue([]);

        // Then the soonest deadline comes first
        $this->assertListed($breachIncidents, [$dueFirstBreachIncident, $dueSecondBreachIncident, $dueLastBreachIncident]);
    }

    #[Test]
    public function when_the_queue_is_opened_then_each_row_shows_its_facts_and_the_read_is_audited(): void
    {
        // Given an incident whose two companies were notified — company A counted 40 people, company B 7
        $breachIncident = $this->anIncident()
            ->companiesNotified()
            ->withCompany($this->contosoCompany, ['pii'], 40)
            ->withCompany($this->otherCompany, ['payroll', 'banking'], 7)
            ->createOne();
        $before = $this->snapshotOf($breachIncident->getKey());

        // When staff review the queue
        $breachIncidents = $this->reviewTheQueue([]);

        // Then the row holds the incident's facts, its company count and their total, the read left its
        // evidence, and nothing about the incident changed
        $this->assertRowFacts($breachIncidents, $breachIncident);
        $this->assertBreachQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 1, 'page' => 1]);
        $this->assertSame($before, $this->snapshotOf($breachIncident->getKey()));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidQueueQueries(): array
    {
        return [
            'unknown stage' => [['stage' => 'pending'], 'stage', 'The selected stage is invalid.'],
            'array-valued stage' => [['stage' => ['recorded']], 'stage', 'The stage field must be a string.'],
            'malformed company id' => [['company_id' => 'not-a-company-id'], 'company_id', 'The company id field must be a valid UUID.'],
            'per_page below floor' => [['per_page' => 0], 'per_page', 'The per page field must be at least 1.'],
            'per_page above cap' => [['per_page' => 101], 'per_page', 'The per page field must not be greater than 100.'],
            'per_page not a number' => [['per_page' => 'abc'], 'per_page', 'The per page field must be an integer.'],
            'page below floor' => [['page' => 0], 'page', 'The page field must be at least 1.'],
            'page not a number' => [['page' => 'abc'], 'page', 'The page field must be an integer.'],
        ];
    }

    protected function assertNoQueueReadRecorded(): void
    {
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_queue_viewed']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideEmptyFilterValues(): array
    {
        return [
            'empty stage' => ['stage', ''],
            'empty company_id' => ['company_id', ''],
            'empty page' => ['page', ''],
            'empty per_page' => ['per_page', ''],
            'whitespace stage' => ['stage', ' '],
            'whitespace company_id' => ['company_id', ' '],
            'whitespace page' => ['page', ' '],
            'whitespace per_page' => ['per_page', ' '],
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, BreachIncidentRecord>  $breachIncidents
     * @param  list<BreachIncidentRecord>  $incidents
     */
    protected function assertListed(LengthAwarePaginator $breachIncidents, array $incidents): void
    {
        $this->assertSame(
            array_map(fn (BreachIncidentRecord $breachIncident): string => $breachIncident->getKey(), $incidents),
            array_map(fn (BreachIncidentRecord $breachIncident): string => $breachIncident->getKey(), $breachIncidents->items()),
        );
    }

    /**
     * @param  LengthAwarePaginator<int, BreachIncidentRecord>  $breachIncidents
     * @param  array{int, int, int, int}  $expected  page, page size, total, last page
     */
    protected function assertPageIs(LengthAwarePaginator $breachIncidents, array $expected): void
    {
        $this->assertSame($expected, [$breachIncidents->currentPage(), $breachIncidents->perPage(), $breachIncidents->total(), $breachIncidents->lastPage()]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideStages(): array
    {
        return [
            'recorded' => ['recorded'],
            'companies notified' => ['companies_notified'],
            'resolved' => ['resolved'],
            'false alarm' => ['false_alarm'],
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, BreachIncidentRecord>  $breachIncidents
     */
    protected function assertListedWhole(LengthAwarePaginator $breachIncidents, BreachIncidentRecord $breachIncident): void
    {
        $this->assertListed($breachIncidents, [$breachIncident]);
        $listedBreachIncident = $breachIncidents->items()[0];
        $this->assertSame(2, $listedBreachIncident->companies_count);
        $this->assertEquals(47, $listedBreachIncident->companies_sum_estimated_count);
    }

    /**
     * @param  LengthAwarePaginator<int, BreachIncidentRecord>  $breachIncidents
     */
    protected function assertRowFacts(LengthAwarePaginator $breachIncidents, BreachIncidentRecord $breachIncident): void
    {
        $this->assertListed($breachIncidents, [$breachIncident]);
        $listedBreachIncident = $breachIncidents->items()[0];
        $this->assertSame(
            ['companies_notified', 'high', $breachIncident->description, '2026-05-04T14:00:00.000000Z', '2026-05-07T14:00:00.000000Z', '2026-05-05T14:00:00.000000Z', 2],
            [
                $listedBreachIncident->stage->value, $listedBreachIncident->severity->value, $listedBreachIncident->description,
                $listedBreachIncident->date_discovered->toISOString(), $listedBreachIncident->deadline->toISOString(),
                $listedBreachIncident->companies_notified_at?->toISOString(), $listedBreachIncident->companies_count,
            ],
        );
        $this->assertEquals(47, $listedBreachIncident->companies_sum_estimated_count);
    }
}
