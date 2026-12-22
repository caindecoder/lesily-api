<?php

namespace Tests\Feature\Compliance\Dsar;

use LogicException;
use App\Models\User;
use RuntimeException;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Tests\Concerns\AssertsFilterEmptyValueRejection;
use App\Compliance\Dsar\UseCases\Responses\DsarRequestQueue;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Dsar\UseCases\Commands\ReviewDsarRequestQueueCommand;
use App\Compliance\Dsar\UseCases\Interactors\ReviewDsarRequestQueueInteractor;

class ReviewDsarRequestQueueTest extends DsarTestCase
{
    use AssertsFilterEmptyValueRejection;

    protected Company $otherCompany;

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherCompany = Company::factory()->create();
        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    /**
     * @param  array<string, mixed>  $input
     */
    #[Test]
    #[DataProvider('provideInvalidQueueQueries')]
    public function when_the_queue_query_is_invalid_then_the_read_is_refused(array $input, string $field, string $message): void
    {
        // Given a request in a company
        DsarRequestRecord::factory()->forSubject($this->company, $this->member)->create();

        try {
            // When staff review the queue with this row's defective input
            $this->reviewQueue($input);
            $this->fail('The queue read was not refused.');
        } catch (ValidationException $validationException) {
            // Then the read is refused on the offending field and no read is recorded
            $this->assertFieldRefused($validationException, $field, $message);
            $this->assertNoQueueReadRecorded();
        }
    }

    #[Test]
    #[DataProvider('provideEmptyQueueFilterValues')]
    public function when_a_staff_queue_filter_is_built_with_an_empty_value_then_it_is_rejected(string $field, string $value): void
    {
        // Given an empty value for a filter key
        // When the filter is built, then construction is rejected on that field
        $this->assertEmptyFilterValueRejected(ReviewDsarRequestQueueCommand::class, $field, $value);
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_queue_read_is_refused_and_nothing_is_recorded(): void
    {
        // Given a request, and an audit write that fails AFTER its row is
        // inserted — only the read's transaction can take the row back out
        DsarRequestRecord::factory()->forSubject($this->company, $this->member)->create();
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff review the queue
            $this->reviewQueue([]);
            $this->fail('The queue read was not refused.');
        } catch (RuntimeException $runtimeException) {
            // Then the read is refused and its evidence row was rolled back with it
            $this->assertQueueReadRefusedAndRolledBack($runtimeException);
        }
    }

    // Edge
    #[Test]
    public function when_no_requests_match_then_the_queue_is_empty_with_zero_counts_and_the_read_is_still_recorded(): void
    {
        // Given no DSAR requests anywhere
        // When staff review the queue
        $dsarRequestQueue = $this->reviewQueue([]);

        // Then the page and every count are empty, and the read still left its evidence
        $this->assertQueueShown($dsarRequestQueue, [], ['open' => 0, 'overdue' => 0, 'dueInSevenDays' => 0]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => [], 'result_count' => 0, 'page' => 1]);
    }

    /**
     * @param  array{open: int, overdue: int, dueInSevenDays: int}  $counts
     */
    #[Test]
    #[DataProvider('provideDeadlinesAroundToday')]
    public function when_deadlines_fall_around_today_then_the_counts_go_by_calendar_day(string $deadline, array $counts): void
    {
        // Given one in-progress request due at this row's instant — the clock reads 1 Oct 09:00 UTC
        $this->aRequestDue($this->company, $deadline);

        // When staff review the queue
        $dsarRequestQueue = $this->reviewQueue([]);

        // Then the counts place it by calendar day: overdue through the deadline day, due within seven days after it
        $this->assertCountsReturned($dsarRequestQueue, $counts);
    }

    #[Test]
    #[DataProvider('provideClosedStates')]
    public function when_a_request_is_no_longer_in_progress_then_the_counts_leave_it_out(string $state): void
    {
        // Given one request closed this row's way, its deadline passed
        $closedDsarRequest = $this->aRequestDue($this->company, '2026-09-25 09:00:00', $state);

        // When staff review the queue
        $dsarRequestQueue = $this->reviewQueue([]);

        // Then it is listed, but no count includes it — open, overdue and due-soon are in-progress counts
        $this->assertQueueShown($dsarRequestQueue, [$closedDsarRequest], ['open' => 0, 'overdue' => 0, 'dueInSevenDays' => 0]);
    }

    #[Test]
    public function when_the_queue_lists_several_requests_then_it_reads_them_with_fewer_queries_than_rows(): void
    {
        // Given fifteen requests spread over two companies
        foreach (range(1, 15) as $day) {
            $this->aRequestDue($day % 2 === 0 ? $this->company : $this->otherCompany, sprintf('2026-10-%02d 09:00:00', $day + 1));
        }

        // When staff review the queue and read each row's company, subject and requester, with the query log on
        [$dsarRequests, $queryCount] = $this->reviewQueueAndReadEveryRowCountingQueries();

        // Then the page cost fewer queries than it has rows — the three relations load once per page
        $this->assertQueueReadWithFewerQueriesThanRows($dsarRequests, $queryCount);
    }

    #[Test]
    public function when_deadlines_tie_then_the_order_falls_back_to_the_id(): void
    {
        // Given three requests due at the same instant, created highest id first
        $tied = array_map(
            fn (string $id): DsarRequestRecord => DsarRequestRecord::factory()
                ->forSubject($this->company, $this->aCompanyMember($this->company))
                ->identifiedAs($id)
                ->dueAt('2026-10-20 09:00:00')
                ->create(),
            ['0199a3f0-0000-7000-8000-000000000003', '0199a3f0-0000-7000-8000-000000000002', '0199a3f0-0000-7000-8000-000000000001'],
        );

        // When staff review the queue
        $dsarRequestQueue = $this->reviewQueue([]);

        // Then the tie falls back to the lowest id first — pages can never duplicate or skip a tied request
        $this->assertQueueShown($dsarRequestQueue, array_reverse($tied), ['open' => 3, 'overdue' => 0, 'dueInSevenDays' => 0]);
    }

    #[Test]
    public function when_a_page_is_supplied_outside_the_command_then_it_is_ignored(): void
    {
        // Given sixteen requests — two pages at the default size — and page 2 carried by the request outside the command
        $dsarRequests = $this->sixteenRequests();
        request()->merge(['page' => 2]);

        // When staff review the queue without a page
        $dsarRequestQueue = $this->reviewQueue([]);

        // Then the first page comes back, and is recorded as page 1
        $this->assertQueueShown($dsarRequestQueue, array_slice($dsarRequests, 0, 15), ['open' => 16, 'overdue' => 0, 'dueInSevenDays' => 7]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => [], 'result_count' => 15, 'page' => 1]);
    }

    #[Test]
    public function when_a_staff_queue_filter_is_built_without_values_then_defaults_apply(): void
    {
        // Given no values at all
        // When the filter is built
        $reviewDsarRequestQueueCommand = ReviewDsarRequestQueueCommand::validateAndCreate([]);

        // Then nothing is filtered, neither flag is set, and pagination falls to its defaults
        $this->assertSame(
            [null, null, null, null, null, null],
            [$reviewDsarRequestQueueCommand->status, $reviewDsarRequestQueueCommand->companyId, $reviewDsarRequestQueueCommand->overdue, $reviewDsarRequestQueueCommand->slaBreached, $reviewDsarRequestQueueCommand->page, $reviewDsarRequestQueueCommand->perPage],
        );
    }

    #[Test]
    #[DataProvider('provideFlags')]
    public function when_a_flag_is_false_then_the_queue_is_not_restricted(string $flag): void
    {
        // Given an unflagged request due in four days and a flagged overdue one
        $dueSoonDsarRequest = $this->aRequestDue($this->company, '2026-10-05 09:00:00');
        $flaggedOverdueDsarRequest = $this->aRequestDue($this->otherCompany, '2026-09-28 09:00:00', 'breached');

        // When staff review the queue with this row's flag switched off
        $dsarRequestQueue = $this->reviewQueue([$flag => 'false']);

        // Then nothing is filtered out, the counts cover both, and the switched-off flag is recorded
        $this->assertQueueShown($dsarRequestQueue, [$flaggedOverdueDsarRequest, $dueSoonDsarRequest], ['open' => 2, 'overdue' => 1, 'dueInSevenDays' => 1]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => [$flag => 'false'], 'result_count' => 2, 'page' => 1]);
    }

    #[Test]
    public function when_the_queue_spans_pages_then_the_requested_page_is_returned_with_its_own_audit_row(): void
    {
        // Given sixteen requests due on consecutive days from tomorrow
        $dsarRequests = $this->sixteenRequests();

        // When staff ask for the second page of ten
        $dsarRequestQueue = $this->reviewQueue(['page' => 2, 'per_page' => 10]);

        // Then the last six are listed on page 2 of 2, the counts still cover all sixteen, and this page's read is recorded
        $this->assertQueueShown($dsarRequestQueue, array_slice($dsarRequests, 10), ['open' => 16, 'overdue' => 0, 'dueInSevenDays' => 7]);
        $this->assertSame([2, 10, 16, 2], [$dsarRequestQueue->dsarRequests->currentPage(), $dsarRequestQueue->dsarRequests->perPage(), $dsarRequestQueue->dsarRequests->total(), $dsarRequestQueue->dsarRequests->lastPage()]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => [], 'result_count' => 6, 'page' => 2]);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_queue_read_keeps_them_cut_to_size(): void
    {
        // Given a request in a company, and a staff request whose browser and request id are 300 characters each
        DsarRequestRecord::factory()->forSubject($this->company, $this->member)->create();

        // When staff review the queue from that request
        $this->reviewQueue([], $this->oversizedStaffOrigin());

        // Then the read is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::DsarQueueViewed);
    }

    // Happy
    #[Test]
    public function when_requests_exist_across_companies_then_the_queue_lists_them_soonest_deadline_first(): void
    {
        // Given a request in one company due in three days, and one in another company due tomorrow
        $dueLaterDsarRequest = $this->aRequestDue($this->company, '2026-10-04 09:00:00');
        $dueSoonerDsarRequest = $this->aRequestDue($this->otherCompany, '2026-10-02 09:00:00');
        $dsarRequestsBefore = DsarRequestRecord::query()->orderBy('id')->get()->toArray();
        $storedEventsBefore = LesilyStoredEvent::query()->count();

        // When staff review the queue
        $dsarRequestQueue = $this->reviewQueue([]);

        // Then both companies' requests are listed soonest deadline first with the counts, the read is
        // recorded, and nothing about the requests changed
        $this->assertQueueShown($dsarRequestQueue, [$dueSoonerDsarRequest, $dueLaterDsarRequest], ['open' => 2, 'overdue' => 0, 'dueInSevenDays' => 2]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => [], 'result_count' => 2, 'page' => 1]);
        $this->assertQueueReadChangedNothing($dsarRequestsBefore, $storedEventsBefore);
    }

    /**
     * @param  array{open: int, overdue: int, dueInSevenDays: int}  $counts
     */
    #[Test]
    #[DataProvider('provideStatusFilters')]
    public function when_the_queue_is_filtered_by_status_then_only_matching_requests_are_listed_and_the_counts_follow(string $status, array $counts): void
    {
        // Given one request in each status
        $dsarRequests = [];
        foreach (['in_progress', 'fulfilled', 'rejected', 'cancelled'] as $state) {
            $dsarRequests[$state] = $this->aRequestDue($this->company, '2026-10-20 09:00:00', $state);
        }

        // When staff review the queue filtered by this row's status
        $dsarRequestQueue = $this->reviewQueue(['status' => $status]);

        // Then only that status is listed, the counts follow the filter, and the filter is recorded
        $this->assertQueueShown($dsarRequestQueue, [$dsarRequests[$status]], $counts);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => ['status' => $status], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_the_queue_is_filtered_by_company_then_only_that_companys_requests_and_counts_are_shown(): void
    {
        // Given two requests in one company — one overdue, one due in four days — and an overdue one in another company
        $overdueDsarRequest = $this->aRequestDue($this->company, '2026-09-30 09:00:00');
        $dueSoonDsarRequest = $this->aRequestDue($this->company, '2026-10-05 09:00:00');
        $this->aRequestDue($this->otherCompany, '2026-09-29 09:00:00');

        // When staff review the queue for the first company
        $dsarRequestQueue = $this->reviewQueue(['company_id' => $this->company->getKey()]);

        // Then only that company's requests are listed and counted, and the filter is recorded
        $this->assertQueueShown($dsarRequestQueue, [$overdueDsarRequest, $dueSoonDsarRequest], ['open' => 2, 'overdue' => 1, 'dueInSevenDays' => 1]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => ['company_id' => $this->company->getKey()], 'result_count' => 2, 'page' => 1]);
    }

    #[Test]
    public function when_overdue_only_is_toggled_then_only_overdue_requests_are_listed_and_the_counts_recompute(): void
    {
        // Given in-progress requests two days late and due today (both overdue — 0 days or fewer left),
        // one in progress due at the first second of tomorrow, and a fulfilled one whose deadline passed
        $dueTodayDsarRequest = $this->aRequestDue($this->company, '2026-10-01 09:00:00');
        $twoDaysLateDsarRequest = $this->aRequestDue($this->otherCompany, '2026-09-29 09:00:00');
        $this->aRequestDue($this->company, '2026-10-02 00:00:00');
        $this->aRequestDue($this->otherCompany, '2026-09-25 09:00:00', 'fulfilled');

        // When staff switch "Overdue only" on
        $dsarRequestQueue = $this->reviewQueue(['overdue' => 'true']);

        // Then only the overdue in-progress requests are listed, soonest deadline first, the counts recompute
        // against them, and the filter is recorded
        $this->assertQueueShown($dsarRequestQueue, [$twoDaysLateDsarRequest, $dueTodayDsarRequest], ['open' => 2, 'overdue' => 2, 'dueInSevenDays' => 0]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => ['overdue' => 'true'], 'result_count' => 2, 'page' => 1]);
    }

    #[Test]
    public function when_breached_is_toggled_then_only_flagged_requests_are_listed(): void
    {
        // Given a flagged request still in progress, a flagged one fulfilled late, and an overdue one the sweep has not flagged
        $flaggedInProgressDsarRequest = $this->aRequestDue($this->company, '2026-09-28 09:00:00', 'breached');
        $flaggedThenFulfilledDsarRequest = $this->aRequestDue($this->otherCompany, '2026-09-26 09:00:00', 'breached_fulfilled');
        $this->aRequestDue($this->company, '2026-09-30 09:00:00');

        // When staff switch "Breached" on
        $dsarRequestQueue = $this->reviewQueue(['sla_breached' => 'true']);

        // Then only the flagged requests are listed, the counts recompute against them, and the filter is recorded
        $this->assertQueueShown($dsarRequestQueue, [$flaggedThenFulfilledDsarRequest, $flaggedInProgressDsarRequest], ['open' => 1, 'overdue' => 1, 'dueInSevenDays' => 0]);
        $this->assertDsarQueueReadAudited($this->platformAdmin, $this->staffOrigin(), ['filters' => ['sla_breached' => 'true'], 'result_count' => 2, 'page' => 1]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidQueueQueries(): array
    {
        return [
            'plausible but unknown status' => [['status' => 'pending'], 'status', 'The selected status is invalid.'],
            'array-valued status' => [['status' => ['in_progress']], 'status', 'The status field must be a string.'],
            'malformed company id' => [['company_id' => 'not-a-uuid'], 'company_id', 'The company id field must be a valid UUID.'],
            'overdue neither true nor false' => [['overdue' => 'yes'], 'overdue', 'The selected overdue is invalid.'],
            'breached as a number' => [['sla_breached' => '1'], 'sla_breached', 'The selected sla breached is invalid.'],
            'per_page below floor' => [['per_page' => 0], 'per_page', 'The per page field must be at least 1.'],
            'per_page above cap' => [['per_page' => 101], 'per_page', 'The per page field must not be greater than 100.'],
            'page below floor' => [['page' => 0], 'page', 'The page field must be at least 1.'],
            'page not a number' => [['page' => 'abc'], 'page', 'The page field must be an integer.'],
            'per_page not a number' => [['per_page' => 'abc'], 'per_page', 'The per page field must be an integer.'],
            'empty status value' => [['status' => ''], 'status', 'The status field must have a value.'],
        ];
    }

    /**
     * Staff review the queue as the panel page does — the command validated from
     * $input, the staff person, and the origin the request recorded.
     *
     * @param  array<string, mixed>  $input
     */
    protected function reviewQueue(array $input, ?RequestOrigin $requestOrigin = null): DsarRequestQueue
    {
        return app(ReviewDsarRequestQueueInteractor::class)
            ->execute(ReviewDsarRequestQueueCommand::validateAndCreate($input), $this->platformAdmin, $requestOrigin ?? $this->staffOrigin());
    }

    protected function assertNoQueueReadRecorded(): void
    {
        $this->assertDatabaseMissing('audit_trail', ['action' => 'dsar_queue_viewed']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideEmptyQueueFilterValues(): array
    {
        return [
            'empty status' => ['status', ''],
            'empty company_id' => ['company_id', ''],
            'empty overdue' => ['overdue', ''],
            'empty sla_breached' => ['sla_breached', ''],
            'empty page' => ['page', ''],
            'empty per_page' => ['per_page', ''],
            'ascii whitespace per_page' => ['per_page', ' '],
            'ascii whitespace company_id' => ['company_id', ' '],
        ];
    }

    protected function assertQueueReadRefusedAndRolledBack(RuntimeException $runtimeException): void
    {
        $this->assertSame('induced audit failure', $runtimeException->getMessage());
        $this->assertNoQueueReadRecorded();
    }

    /**
     * The page lists exactly $dsarRequests, in this order, beside exactly $counts.
     *
     * @param  list<DsarRequestRecord>  $dsarRequests
     * @param  array{open: int, overdue: int, dueInSevenDays: int}  $counts
     */
    protected function assertQueueShown(DsarRequestQueue $dsarRequestQueue, array $dsarRequests, array $counts): void
    {
        $this->assertSame(
            array_map(fn (DsarRequestRecord $dsarRequest): string => $dsarRequest->getKey(), $dsarRequests),
            array_map(fn (DsarRequestRecord $dsarRequest): string => $dsarRequest->getKey(), $dsarRequestQueue->dsarRequests->items()),
        );
        $this->assertCountsReturned($dsarRequestQueue, $counts);
    }

    /**
     * @param  array{open: int, overdue: int, dueInSevenDays: int}  $counts
     */
    protected function assertCountsReturned(DsarRequestQueue $dsarRequestQueue, array $counts): void
    {
        $this->assertSame($counts, ['open' => $dsarRequestQueue->open, 'overdue' => $dsarRequestQueue->overdue, 'dueInSevenDays' => $dsarRequestQueue->dueInSevenDays]);
    }

    /**
     * @return array<string, array{string, array{open: int, overdue: int, dueInSevenDays: int}}>
     */
    public static function provideDeadlinesAroundToday(): array
    {
        return [
            'a day late' => ['2026-09-30 09:00:00', ['open' => 1, 'overdue' => 1, 'dueInSevenDays' => 0]],
            'the last second of today' => ['2026-10-01 23:59:59', ['open' => 1, 'overdue' => 1, 'dueInSevenDays' => 0]],
            'the first second of tomorrow' => ['2026-10-02 00:00:00', ['open' => 1, 'overdue' => 0, 'dueInSevenDays' => 1]],
            'the last second of the seventh day' => ['2026-10-08 23:59:59', ['open' => 1, 'overdue' => 0, 'dueInSevenDays' => 1]],
            'the first second of the eighth day' => ['2026-10-09 00:00:00', ['open' => 1, 'overdue' => 0, 'dueInSevenDays' => 0]],
        ];
    }

    /**
     * A request about a new member of $company, due at $deadline, in $state —
     * a status, or a breach flagged while in progress or before a late fulfilment.
     */
    protected function aRequestDue(Company $company, string $deadline, string $state = 'in_progress'): DsarRequestRecord
    {
        $dsarRequestRecordFactory = DsarRequestRecord::factory()
            ->forSubject($company, $this->aCompanyMember($company))
            ->dueAt($deadline);

        $dsarRequestRecordFactory = match ($state) {
            'in_progress' => $dsarRequestRecordFactory,
            'fulfilled' => $dsarRequestRecordFactory->fulfilled(),
            'rejected' => $dsarRequestRecordFactory->rejected(),
            'cancelled' => $dsarRequestRecordFactory->cancelled(),
            'breached' => $dsarRequestRecordFactory->slaBreached(),
            'breached_fulfilled' => $dsarRequestRecordFactory->slaBreached()->fulfilled(),
            default => throw new LogicException("No such request state: {$state}"),
        };

        return $dsarRequestRecordFactory->create();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideClosedStates(): array
    {
        return [
            'fulfilled' => ['fulfilled'],
            'rejected' => ['rejected'],
            'cancelled' => ['cancelled'],
        ];
    }

    /**
     * Staff review the queue and read each row's company, subject and requester,
     * with the query log on around both.
     *
     * @return array{LengthAwarePaginator<int, DsarRequestRecord>, int}
     */
    protected function reviewQueueAndReadEveryRowCountingQueries(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $dsarRequests = $this->reviewQueue([])->dsarRequests;
        $dsarRequests->getCollection()->each(fn (DsarRequestRecord $dsarRequest): array => [$dsarRequest->company->name, $dsarRequest->subject->name, $dsarRequest->requestedBy->name]);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$dsarRequests, $queryCount];
    }

    /**
     * @param  LengthAwarePaginator<int, DsarRequestRecord>  $dsarRequests
     */
    protected function assertQueueReadWithFewerQueriesThanRows(LengthAwarePaginator $dsarRequests, int $queryCount): void
    {
        $this->assertCount(15, $dsarRequests->items());
        $this->assertLessThan(15, $queryCount);
    }

    /**
     * Sixteen in-progress requests due on consecutive days from 2 Oct — one
     * more than a default page.
     *
     * @return list<DsarRequestRecord>
     */
    protected function sixteenRequests(): array
    {
        return array_map(
            fn (int $day): DsarRequestRecord => $this->aRequestDue($this->company, sprintf('2026-10-%02d 09:00:00', $day + 1)),
            range(1, 16),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideFlags(): array
    {
        return [
            'overdue' => ['overdue'],
            'breached' => ['sla_breached'],
        ];
    }

    /**
     * The read changed no request row and stored no event.
     *
     * @param  array<int, mixed>  $dsarRequestsBefore
     */
    protected function assertQueueReadChangedNothing(array $dsarRequestsBefore, int $storedEventsBefore): void
    {
        $this->assertSame($dsarRequestsBefore, DsarRequestRecord::query()->orderBy('id')->get()->toArray());
        $this->assertSame($storedEventsBefore, LesilyStoredEvent::query()->count());
    }

    /**
     * @return array<string, array{string, array{open: int, overdue: int, dueInSevenDays: int}}>
     */
    public static function provideStatusFilters(): array
    {
        $none = ['open' => 0, 'overdue' => 0, 'dueInSevenDays' => 0];

        return [
            'in progress' => ['in_progress', ['open' => 1, 'overdue' => 0, 'dueInSevenDays' => 0]],
            'fulfilled' => ['fulfilled', $none],
            'rejected' => ['rejected', $none],
            'cancelled' => ['cancelled', $none],
        ];
    }
}
