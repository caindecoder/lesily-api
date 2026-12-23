<?php

namespace Tests\Feature\Compliance\Breach;

use App\Models\User;
use RuntimeException;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use Tests\Concerns\AssertsFilterEmptyValueRejection;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachQueueCommand;

class ReviewBreachIncidentQueueTest extends BreachIncidentsTestCase
{
    use AssertsFilterEmptyValueRejection;

    // Sad
    #[Test]
    public function when_an_unauthenticated_caller_opens_the_queue_then_they_are_refused(): void
    {
        // Given a recorded incident
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When a caller with no token opens the queue
        $response = $this->listQueue(null);

        // Then they are refused as unauthenticated and no read is recorded
        $this->assertUnauthenticated($response);
        $this->assertNoQueueReadRecorded();
    }

    #[Test]
    public function when_a_company_owner_opens_the_queue_then_it_is_not_found_and_nothing_is_audited(): void
    {
        // Given an incident naming company A, and company A's owner, who is not a platform admin
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When the owner opens the queue
        $response = $this->listQueue($this->owner);

        // Then the admin surface is not acknowledged — not even their own company's incident — and no read is recorded
        $this->assertResourceNotFoundNoLeak($response);
        $response->assertJsonMissingPath('data');
        $this->assertNoQueueReadRecorded();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[Test]
    #[DataProvider('provideInvalidQueueQueries')]
    public function when_the_filter_is_invalid_then_it_is_refused(array $query, string $field, string $message): void
    {
        // Given a recorded incident
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When the platform admin opens the queue with this filter
        $response = $this->listQueue($this->platformAdmin, $query);

        // Then the filter is refused on its field and no read is recorded
        $this->assertValidationRejected($response, $field, $message);
        $this->assertNoQueueReadRecorded();
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_the_queue_is_not_shown(): void
    {
        // Given an incident, and an audit write that fails after its row is inserted —
        // only the read's transaction can take the row back out
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then the read fails closed — no incident data, and the evidence row was rolled back with it
        $this->assertFailedClosed($response);
        $this->assertNoQueueReadRecorded();
    }

    #[Test]
    #[DataProvider('provideEmptyFilterValues')]
    public function when_a_breach_filter_is_built_with_an_empty_value_then_it_is_rejected(string $field, string $value): void
    {
        // Given an empty value for a whitelisted filter key — reachable only at the DTO seam
        // (TrimStrings + ConvertEmptyStringsToNull neutralise it over HTTP)

        // When the filter is built directly, then construction is rejected on that field
        $this->assertEmptyFilterValueRejected(ReviewBreachQueueCommand::class, $field, $value);
    }

    // Edge
    #[Test]
    public function when_no_incident_is_recorded_then_an_empty_page_is_shown_and_the_read_is_audited(): void
    {
        // Given no incident anywhere
        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then the page is empty, and the read still left its evidence
        $this->assertListed($response, []);
        $response->assertJsonPath('meta.pagination', ['page' => 1, 'per_page' => 15, 'total' => 0, 'last_page' => 1]);
        $this->assertBreachQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => [], 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_the_company_filter_names_no_incident_then_an_empty_page_is_shown_and_the_read_is_audited(): void
    {
        // Given an incident on Contoso, and a company id no incident names
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $unnamedCompanyId = (string) Str::uuid7();

        // When the platform admin opens the queue filtered to that company
        $response = $this->listQueue($this->platformAdmin, ['company_id' => $unnamedCompanyId]);

        // Then the page is empty, and the read records the company filter
        $this->assertListed($response, []);
        $this->assertBreachQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => ['company_id' => $unnamedCompanyId], 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_deadlines_tie_then_the_order_falls_back_to_the_id(): void
    {
        // Given three incidents due at the same instant, created highest id first
        $tied = array_map(
            fn (string $id): BreachIncidentRecord => $this->anIncident()->identifiedAs($id)->dueAt('2026-05-12 09:00:00')->createOne(),
            ['0199a3f0-0000-7000-8000-000000000003', '0199a3f0-0000-7000-8000-000000000002', '0199a3f0-0000-7000-8000-000000000001'],
        );

        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then the tie falls back to the lowest id first — pages can never duplicate or skip a tied incident
        $this->assertListed($response, array_reverse($tied));
    }

    #[Test]
    public function when_the_queue_spans_pages_then_each_page_is_read_and_audited_on_its_own(): void
    {
        // Given sixteen incidents due on consecutive days
        $incidents = $this->sixteenIncidents();

        // When the platform admin asks for the second page of ten
        $response = $this->listQueue($this->platformAdmin, ['page' => 2, 'per_page' => 10]);

        // Then the last six are listed, and this page's read is recorded on its own
        $this->assertListed($response, array_slice($incidents, 10));
        $response->assertJsonPath('meta.pagination', ['page' => 2, 'per_page' => 10, 'total' => 16, 'last_page' => 2]);
        $this->assertBreachQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => [], 'result_count' => 6, 'page' => 2]);
    }

    #[Test]
    public function when_a_page_is_supplied_outside_the_query_string_then_it_is_ignored(): void
    {
        // Given sixteen incidents — two pages at the default size
        $this->sixteenIncidents();

        // When the platform admin sends page 2 in the request body instead of the query string
        $response = $this->listQueueWithBody(['page' => 2]);

        // Then the body is ignored and the first page comes back
        $response->assertOk();
        $this->assertCount(15, $response->json('data'));
        $response->assertJsonPath('meta.pagination.page', 1);
    }

    #[Test]
    public function when_no_company_count_is_known_then_the_row_total_is_empty(): void
    {
        // Given an incident whose two companies have not yet counted the people affected
        $this->anIncident()
            ->withCompany($this->contosoCompany, ['pii'], null)
            ->withCompany($this->otherCompany, ['payroll'], null)
            ->createOne();

        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then the row counts both companies but shows no total — an unknown count is not zero
        $response->assertOk();
        $this->assertSame([2, null], [$response->json('data.0.companies_count'), $response->json('data.0.total_estimated_count')]);
    }

    #[Test]
    public function when_incidents_are_past_their_first_stage_then_each_row_shows_its_stage_stamps(): void
    {
        // Given an incident that missed its deadline and was resolved, and one closed as a false alarm a week later
        $resolvedBreachIncident = $this->anIncident()->deadlineMissed()->resolved()->createOne();
        $falseAlarmBreachIncident = $this->anIncident()->dueAt('2026-05-14 14:00:00')->falseAlarm()->createOne();

        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then each row carries its own stage stamps, each in its own field
        $this->assertListed($response, [$resolvedBreachIncident, $falseAlarmBreachIncident]);
        $this->assertSame(
            [
                ['2026-05-08T00:00:00.000000Z', '2026-05-05T14:00:00.000000Z', '2026-05-09T14:00:00.000000Z', null],
                [null, null, null, '2026-05-12T14:00:00.000000Z'],
            ],
            array_map(
                fn (array $row): array => [$row['deadline_missed_at'], $row['companies_notified_at'], $row['resolved_at'], $row['false_alarm_at']],
                $response->json('data'),
            ),
        );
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

        // When the platform admin filters the queue by this stage
        $response = $this->listQueue($this->platformAdmin, ['stage' => $stage]);

        // Then only that stage's incident is listed, and the filter is recorded with the read
        $this->assertListed($response, [$atStage[$stage]]);
        $this->assertBreachQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => ['stage' => $stage], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_the_queue_is_filtered_by_company_then_only_incidents_naming_it_are_listed_whole(): void
    {
        // Given an incident naming Contoso (40 people) and another company (7), and an earlier-due one
        // naming only the other company
        $contososBreachIncident = $this->anIncident()->dueAt('2026-05-10 09:00:00')->withCompany($this->contosoCompany, ['pii'], 40)->withCompany($this->otherCompany, ['payroll'], 7)->createOne();
        $this->anIncident()->dueAt('2026-05-08 09:00:00')->withCompany($this->otherCompany, ['pii'], 3)->createOne();

        // When the platform admin filters the queue to Contoso
        $response = $this->listQueue($this->platformAdmin, ['company_id' => $this->contosoCompany->getKey()]);

        // Then only Contoso's incident is listed, still counting both companies, and the filter is recorded
        $this->assertListedWhole($response, $contososBreachIncident);
        $this->assertBreachQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => ['company_id' => $this->contosoCompany->getKey()], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_stage_and_company_filters_combine_then_only_the_intersection_is_listed(): void
    {
        // Given Contoso's recorded incident, Contoso's notified one, and the other company's notified one
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $notifiedBreachIncident = $this->anIncident()->companiesNotified()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $this->anIncident()->companiesNotified()->withCompany($this->otherCompany, ['pii'], 7)->createOne();

        // When the platform admin filters the queue to Contoso's notified incidents
        $response = $this->listQueue($this->platformAdmin, ['stage' => 'companies_notified', 'company_id' => $this->contosoCompany->getKey()]);

        // Then only Contoso's notified incident is listed
        $this->assertListed($response, [$notifiedBreachIncident]);
    }

    #[Test]
    public function when_the_queue_is_opened_then_incidents_are_listed_soonest_deadline_first(): void
    {
        // Given three incidents recorded out of deadline order
        $dueLastBreachIncident = $this->anIncident()->dueAt('2026-05-12 09:00:00')->createOne();
        $dueFirstBreachIncident = $this->anIncident()->dueAt('2026-05-10 09:00:00')->createOne();
        $dueSecondBreachIncident = $this->anIncident()->dueAt('2026-05-11 09:00:00')->createOne();

        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then the soonest deadline comes first
        $this->assertListed($response, [$dueFirstBreachIncident, $dueSecondBreachIncident, $dueLastBreachIncident]);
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

        // When the platform admin opens the queue
        $response = $this->listQueue($this->platformAdmin);

        // Then the row shows the incident's facts, its company count and their total, and the read left its evidence
        $response->assertExactJson([
            'data' => [[
                'id' => $breachIncident->getKey(),
                'stage' => 'companies_notified',
                'severity' => 'high',
                'description' => $breachIncident->description,
                'date_discovered' => '2026-05-04T14:00:00.000000Z',
                'deadline' => '2026-05-07T14:00:00.000000Z',
                'deadline_missed_at' => null,
                'companies_notified_at' => '2026-05-05T14:00:00.000000Z',
                'resolved_at' => null,
                'false_alarm_at' => null,
                'companies_count' => 2,
                'total_estimated_count' => 47,
            ]],
            'meta' => ['pagination' => ['page' => 1, 'per_page' => 15, 'total' => 1, 'last_page' => 1]],
        ]);
        $this->assertBreachQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => [], 'result_count' => 1, 'page' => 1]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function listQueue(?User $actor, array $query = []): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->getJson('/api/v1/admin/breach-incidents?'.http_build_query($query));
    }

    protected function assertNoQueueReadRecorded(): void
    {
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_queue_viewed']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidQueueQueries(): array
    {
        return [
            'unknown key' => [['sort' => 'deadline'], 'sort', 'This filter is not supported.'],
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
     * @param  list<BreachIncidentRecord>  $incidents
     */
    protected function assertListed(TestResponse $response, array $incidents): void
    {
        $response->assertOk();
        $this->assertSame(
            array_map(fn (BreachIncidentRecord $breachIncident): string => $breachIncident->getKey(), $incidents),
            array_column($response->json('data'), 'id'),
        );
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function listQueueWithBody(array $body): TestResponse
    {
        Sanctum::actingAs($this->platformAdmin);

        return $this->json('GET', '/api/v1/admin/breach-incidents', $body);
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

    protected function assertListedWhole(TestResponse $response, BreachIncidentRecord $breachIncident): void
    {
        $this->assertListed($response, [$breachIncident]);
        $response->assertJsonPath('data.0.companies_count', 2);
        $response->assertJsonPath('data.0.total_estimated_count', 47);
    }
}
