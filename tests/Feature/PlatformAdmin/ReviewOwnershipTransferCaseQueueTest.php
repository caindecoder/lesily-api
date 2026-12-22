<?php

namespace Tests\Feature\PlatformAdmin;

use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Tests\Concerns\AssertsFilterEmptyValueRejection;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseQueueCommand;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseQueueInteractor;

class ReviewOwnershipTransferCaseQueueTest extends OwnershipTransferCasesTestCase
{
    use AssertsFilterEmptyValueRejection;

    // Sad
    #[Test]
    #[DataProvider('invalidQueryProvider')]
    public function when_the_queue_filters_are_invalid_then_the_read_is_refused(array $input, string $field, string $message): void
    {
        // Given a case in the queue
        $this->anOpenCaseFor($this->company);

        try {
            // When staff review the queue with this row's defective input
            $this->reviewCaseQueue($input);
            $this->fail('The queue read was not refused.');
        } catch (ValidationException $validationException) {
            // Then the read is refused on the offending field and nothing is recorded
            $this->assertFieldRefused($validationException, $field, $message);
            $this->assertNoQueueReadRecorded();
        }
    }

    #[Test]
    #[DataProvider('emptyFilterValuesProvider')]
    public function when_a_staff_queue_filter_is_built_with_an_empty_value_then_it_is_rejected(string $field, string $value): void
    {
        // Given an empty value for a filter

        // When the filter is built, then it is rejected on that field
        $this->assertEmptyFilterValueRejected(ReviewOwnershipTransferCaseQueueCommand::class, $field, $value);
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_queue_read_is_refused_and_nothing_is_recorded(): void
    {
        // Given a case, and an audit write that fails after its row is inserted
        $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff review the queue
            $this->reviewCaseQueue([]);
            $this->fail('The queue read was not refused.');
        } catch (RuntimeException $runtimeException) {
            // Then the read is refused and the inserted row is rolled back with it
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertNoQueueReadRecorded();
        }
    }

    // Edge
    #[Test]
    public function when_no_cases_match_then_the_queue_is_empty_and_the_read_is_still_recorded(): void
    {
        // Given no cases at all
        // When staff review the queue
        $ownershipTransferCases = $this->reviewCaseQueue([]);

        // Then it is empty, and the read is still recorded
        $this->assertCasesListedInOrder($ownershipTransferCases, []);
        $this->assertQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_cases_share_a_created_at_second_then_the_order_stays_total(): void
    {
        // Given three cases opened in the same second
        $this->travelTo(CarbonImmutable::parse('2026-08-09 09:00:00'));
        $caseIds = [
            $this->anOpenCaseFor($this->company)->getKey(),
            $this->anOpenCaseFor($this->company)->getKey(),
            $this->anOpenCaseFor($this->company)->getKey(),
        ];
        $this->travelBack();

        // When staff review the queue
        $ownershipTransferCases = $this->reviewCaseQueue([]);

        // Then the tie falls back to the descending id
        rsort($caseIds);
        $this->assertCasesListedInOrder($ownershipTransferCases, $caseIds);
    }

    #[Test]
    public function when_a_page_is_supplied_outside_the_command_then_it_is_ignored(): void
    {
        // Given sixteen cases, one more than a page, and a request carrying page 2 outside the command
        $caseIds = $this->newestFirstIdsOfCases(16);
        request()->merge(['page' => 2]);

        // When staff review the queue without a page
        $ownershipTransferCases = $this->reviewCaseQueue([]);

        // Then the first page comes back
        $this->assertCasePageIs($ownershipTransferCases, array_slice($caseIds, 0, 15), ['page' => 1, 'perPage' => 15, 'total' => 16]);
    }

    #[Test]
    public function when_a_staff_queue_filter_is_built_without_values_then_defaults_apply(): void
    {
        // Given no values at all

        // When the filter is built
        $reviewOwnershipTransferCaseQueueCommand = ReviewOwnershipTransferCaseQueueCommand::validateAndCreate([]);

        // Then every property is at its null default
        $this->assertSame([
            'status' => null,
            'companyId' => null,
            'page' => null,
            'perPage' => null,
        ], $reviewOwnershipTransferCaseQueueCommand->toArray());
    }

    #[Test]
    public function when_the_queue_spans_multiple_pages_then_the_requested_page_is_returned_with_its_own_audit_row(): void
    {
        // Given sixteen cases, one more than a page
        $caseIds = $this->newestFirstIdsOfCases(16);

        // When staff turn to the second page
        $ownershipTransferCases = $this->reviewCaseQueue(['page' => 2]);

        // Then it holds the one remaining case, and that page's read is recorded
        $this->assertCasePageIs($ownershipTransferCases, array_slice($caseIds, 15), ['page' => 2, 'perPage' => 15, 'total' => 16]);
        $this->assertQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 1, 'page' => 2]);
    }

    #[Test]
    public function when_a_page_size_is_requested_then_the_page_honours_it(): void
    {
        // Given five cases
        $caseIds = $this->newestFirstIdsOfCases(5);

        // When staff ask for pages of two
        $ownershipTransferCases = $this->reviewCaseQueue(['per_page' => 2]);

        // Then two cases come back, and the read is recorded
        $this->assertCasePageIs($ownershipTransferCases, array_slice($caseIds, 0, 2), ['page' => 1, 'perPage' => 2, 'total' => 5]);
        $this->assertQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 2, 'page' => 1]);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_queue_read_keeps_them_cut_to_size(): void
    {
        // Given a case
        $this->anOpenCaseFor($this->company);

        // When staff review the queue from a browser whose name and request id are 300 characters each
        $this->reviewCaseQueue([], $this->oversizedStaffOrigin());

        // Then the read is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::CaseQueueViewed);
    }

    // Happy
    #[Test]
    public function when_cases_exist_across_companies_then_the_queue_lists_every_company_newest_first(): void
    {
        // Given three cases of two companies, opened an hour apart and stored out of that order
        $this->travelTo(CarbonImmutable::parse('2026-08-09 11:00:00'));
        $newestOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->travelTo(CarbonImmutable::parse('2026-08-09 09:00:00'));
        $oldestOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->travelTo(CarbonImmutable::parse('2026-08-09 10:00:00'));
        $middleOwnershipTransferCase = $this->anOpenCaseFor(Company::factory()->create());
        $this->travelBack();
        $casesBefore = OwnershipTransferCase::query()->orderBy('id')->get()->toArray();
        $storedEventsBefore = LesilyStoredEvent::query()->count();

        // When staff review the queue
        $ownershipTransferCases = $this->reviewCaseQueue([]);

        // Then every company's cases appear newest first, the read is recorded, and nothing else changed
        $this->assertCasesListedInOrder($ownershipTransferCases, [$newestOwnershipTransferCase->getKey(), $middleOwnershipTransferCase->getKey(), $oldestOwnershipTransferCase->getKey()]);
        $this->assertQueueReadAudited($this->staffOrigin(), ['filters' => [], 'result_count' => 3, 'page' => 1]);
        $this->assertQueueReadChangedNothing($casesBefore, $storedEventsBefore);
    }

    #[Test]
    #[DataProvider('statusFilterProvider')]
    public function when_the_queue_is_filtered_by_status_then_only_matching_cases_are_returned(string $status): void
    {
        // Given one case in each state
        $caseIds = [
            'open' => $this->anOpenCaseFor($this->company)->getKey(),
            'verified' => $this->aVerifiedCaseFor($this->company)->getKey(),
            'closed' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected)->getKey(),
        ];

        // When staff filter the queue to this row's status
        $ownershipTransferCases = $this->reviewCaseQueue(['status' => $status]);

        // Then only the matching case is listed, and the filter is recorded
        $this->assertCasesListedInOrder($ownershipTransferCases, [$caseIds[$status]]);
        $this->assertQueueReadAudited($this->staffOrigin(), ['filters' => ['status' => $status], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_the_queue_is_filtered_by_company_then_only_that_companys_cases_are_returned(): void
    {
        // Given a case in each of two companies
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->anOpenCaseFor(Company::factory()->create());

        // When staff filter the queue to Contoso
        $ownershipTransferCases = $this->reviewCaseQueue(['company_id' => $this->company->getKey()]);

        // Then only Contoso's case is listed, and the filter is recorded
        $this->assertCasesListedInOrder($ownershipTransferCases, [$ownershipTransferCase->getKey()]);
        $this->assertQueueReadAudited($this->staffOrigin(), ['filters' => ['company_id' => $this->company->getKey()], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_status_and_company_filters_combine_then_only_the_intersection_is_returned(): void
    {
        // Given cases that each match one of the two filters, and one that matches both
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company);
        $this->anOpenCaseFor($this->company);
        $this->aVerifiedCaseFor(Company::factory()->create());

        // When staff filter by status and company together
        $ownershipTransferCases = $this->reviewCaseQueue(['status' => 'verified', 'company_id' => $this->company->getKey()]);

        // Then only the case matching both is listed, and both filters are recorded
        $this->assertCasesListedInOrder($ownershipTransferCases, [$ownershipTransferCase->getKey()]);
        $this->assertQueueReadAudited($this->staffOrigin(), [
            'filters' => ['status' => 'verified', 'company_id' => $this->company->getKey()],
            'result_count' => 1,
            'page' => 1,
        ]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidQueryProvider(): array
    {
        return [
            'plausible but unknown status' => [['status' => 'pending'], 'status', 'The selected status is invalid.'],
            'per_page below floor' => [['per_page' => 0], 'per_page', 'The per page field must be at least 1.'],
            'per_page above cap' => [['per_page' => 101], 'per_page', 'The per page field must not be greater than 100.'],
            'page below floor' => [['page' => 0], 'page', 'The page field must be at least 1.'],
            'array-valued status' => [['status' => ['open']], 'status', 'The status field must be a string.'],
            'malformed company id' => [['company_id' => 'not-a-uuid'], 'company_id', 'The company id field must be a valid UUID.'],
            'empty status value' => [['status' => ''], 'status', 'The status field must have a value.'],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, OwnershipTransferCase>
     */
    protected function reviewCaseQueue(array $input, ?RequestOrigin $requestOrigin = null): LengthAwarePaginator
    {
        return app(ReviewOwnershipTransferCaseQueueInteractor::class)->execute(
            ReviewOwnershipTransferCaseQueueCommand::validateAndCreate($input),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function assertNoQueueReadRecorded(): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function emptyFilterValuesProvider(): array
    {
        return [
            'empty status' => ['status', ''],
            'empty company_id' => ['company_id', ''],
            'empty page' => ['page', ''],
            'empty per_page' => ['per_page', ''],
            'ascii whitespace per_page' => ['per_page', ' '],
            'ascii whitespace company_id' => ['company_id', ' '],
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, OwnershipTransferCase>  $ownershipTransferCases
     */
    protected function assertCasesListedInOrder(LengthAwarePaginator $ownershipTransferCases, array $caseIdsInOrder): void
    {
        $this->assertSame($caseIdsInOrder, $ownershipTransferCases->getCollection()->modelKeys());
    }

    protected function newestFirstIdsOfCases(int $count): array
    {
        $caseIds = OwnershipTransferCase::factory()->count($count)->forCompany($this->company)->create()->modelKeys();

        return array_reverse($caseIds);
    }

    /**
     * @param  LengthAwarePaginator<int, OwnershipTransferCase>  $ownershipTransferCases
     */
    protected function assertCasePageIs(LengthAwarePaginator $ownershipTransferCases, array $caseIdsInOrder, array $page): void
    {
        $this->assertCasesListedInOrder($ownershipTransferCases, $caseIdsInOrder);
        $this->assertSame($page, [
            'page' => $ownershipTransferCases->currentPage(),
            'perPage' => $ownershipTransferCases->perPage(),
            'total' => $ownershipTransferCases->total(),
        ]);
    }

    protected function assertQueueReadChangedNothing(array $casesBefore, int $storedEventsBefore): void
    {
        $this->assertSame($casesBefore, OwnershipTransferCase::query()->orderBy('id')->get()->toArray());
        $this->assertSame($storedEventsBefore, LesilyStoredEvent::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statusFilterProvider(): array
    {
        return [
            'open cases' => ['open'],
            'verified cases' => ['verified'],
            'closed cases' => ['closed'],
        ];
    }
}
