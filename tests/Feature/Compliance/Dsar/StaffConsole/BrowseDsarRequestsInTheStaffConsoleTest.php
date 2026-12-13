<?php

namespace Tests\Feature\Compliance\Dsar\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Features\SupportTesting\Testable;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Compliance\Dsar\IO\Filament\Pages\ListDsarRequests;
use App\Compliance\Dsar\IO\Filament\Pages\ReviewDsarRequest;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class BrowseDsarRequestsInTheStaffConsoleTest extends DsarStaffConsoleTestCase
{
    protected const string BREACH_FLAGGED_ON = '2026-12-12 09:00:00';

    protected const string FULFILLED_REQUEST_DUE_ON = '2026-12-01';

    protected const string DOWNLOAD_EXPIRED_ON = '2026-12-08 09:00:00';

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_the_dsar_queue_then_nothing_is_found(): void
    {
        // Given a request on Contoso, and Contoso's owner, who is not on the staff list
        $this->aRequestOnContoso()->create();

        // When they open the DSAR queue
        $response = $this->openTheDsarQueueAs($this->owner);

        // Then nothing is found, and no view is recorded
        $this->assertDsarQueueRefused($response);
    }

    #[Test]
    public function when_the_queue_is_opened_for_a_malformed_company_then_staff_see_the_refusal_and_no_requests(): void
    {
        // Given a request on Contoso
        $this->aRequestOnContoso()->create();

        // When staff open the queue for a company id that is not one
        $testable = $this->browseTheDsarQueue('not-a-company-id');

        // Then staff see the refusal, no request is shown, and no view is recorded
        $this->assertDsarRefusalShown($testable);
    }

    #[Test]
    public function when_the_company_the_queue_is_narrowed_to_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given Contoso's queue is open, and another company the ready-made admin owns
        $testable = $this->browseTheDsarQueue($this->company->getKey());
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
    public function when_a_refused_filter_reaches_a_queue_showing_requests_then_its_counts_clear(): void
    {
        // Given Contoso's queue is open, showing an open request
        $this->aRequestOnContoso()->create();
        $testable = $this->browseTheDsarQueue();

        // When a request sets a status the queue does not know
        $testable->set('tableFilters.status.value', 'archived');

        // Then the refusal is shown, no request is listed, and every count is zero
        $testable->assertNotified('The selected status is invalid.');
        $this->assertNoDsarRequestsQueued($testable);
    }

    // Edge
    #[Test]
    public function when_there_are_no_requests_then_the_page_says_so_and_every_count_is_zero(): void
    {
        // Given no DSAR request anywhere
        // When staff open the queue
        $testable = $this->browseTheDsarQueue();

        // Then the page says there are none, and every count is zero
        $this->assertNoDsarRequestsQueued($testable);
    }

    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_latest_deadline_is_shown(): void
    {
        // Given a page's worth of Contoso's fulfilled requests due in three days, and an open one due in six
        $latestDsarRequest = $this->aPageOfRequestsAndALaterOne();

        // When staff turn to the second page
        $testable = $this->browseTheDsarQueue()->call('gotoPage', 2);

        // Then only the request due last is shown
        $this->assertDsarPageShowsOnly($testable, $latestDsarRequest);
    }

    // Happy
    #[Test]
    public function when_staff_filter_by_status_then_only_those_requests_are_shown(): void
    {
        // Given one of Contoso's requests in each state
        $rejectedDsarRequest = $this->oneRequestInEachState();

        // When staff filter the queue to rejected requests
        $testable = $this->browseTheDsarQueue()->filterTable('status', 'rejected');

        // Then the filter offers each status by its word, and only the rejected request is shown
        $this->assertStatusWordsOffered($testable);
        $this->assertOnlyDsarRequestShown($testable, $rejectedDsarRequest);
    }

    #[Test]
    public function when_staff_switch_on_overdue_only_then_only_overdue_requests_are_shown(): void
    {
        // Given an overdue request not yet flagged, a breached one fulfilled late, and one not yet due
        [$overdueDsarRequest] = $this->threeRequestsAroundTheirDeadlines();

        // When staff switch on "Overdue only"
        $testable = $this->browseTheDsarQueue()->filterTable('overdue', true);

        // Then only the overdue request is shown
        $this->assertOnlyDsarRequestShown($testable, $overdueDsarRequest);
    }

    #[Test]
    public function when_staff_switch_on_sla_breached_only_then_only_breached_requests_are_shown(): void
    {
        // Given an overdue request not yet flagged, a breached one fulfilled late, and one not yet due
        [, $breachedDsarRequest] = $this->threeRequestsAroundTheirDeadlines();

        // When staff switch on "SLA breached only"
        $testable = $this->browseTheDsarQueue()->filterTable('slaBreached', true);

        // Then only the breached request is shown
        $this->assertOnlyDsarRequestShown($testable, $breachedDsarRequest);
    }

    #[Test]
    public function when_the_queue_is_opened_for_one_company_then_only_its_requests_are_shown(): void
    {
        // Given a request on Contoso and one on a company the ready-made admin owns
        $contososDsarRequest = $this->aRequestOnContoso()->createOne();
        $this->aRequestOnAnotherCompany()->create();

        // When staff open the queue for Contoso
        $testable = $this->browseTheDsarQueue($this->company->getKey());

        // Then only Contoso's request is shown
        $this->assertOnlyDsarRequestShown($testable, $contososDsarRequest);
    }

    #[Test]
    public function when_staff_click_a_request_then_its_page_opens(): void
    {
        // Given a request on Contoso
        $dsarRequest = $this->aRequestOnContoso()->createOne();

        // When staff click the request's row
        $recordUrl = $this->dsarRequestRowLinkOf($dsarRequest);

        // Then it leads to the request's page
        $this->assertSame(ReviewDsarRequest::getUrl(['dsarRequest' => $dsarRequest->getKey()]), $recordUrl);
    }

    #[Test]
    public function when_staff_open_the_dsar_queue_then_each_request_shows_its_details_the_counts_and_the_view_is_recorded(): void
    {
        // Given four requests created latest deadline first: Fabrikam's due in six days, Contoso's due in
        // three, Contoso's overdue and breached, and Contoso's fulfilled one whose download has expired
        $dsarRequests = $this->fourRequestsCreatedAgainstTheSort();

        // When staff open the DSAR queue
        $response = $this->openTheDsarQueueAs($this->platformAdmin);

        // Then each request shows its details soonest deadline first, the counts show, and the view is recorded
        $this->assertRequestsShownSoonestFirst($response, $dsarRequests);
        $this->assertCountsShown($response, 'Open: 3 · Overdue: 1 · Due within 7 days: 2');
        $this->assertDsarQueueReadAudited($this->platformAdmin, $response, ['filters' => [], 'result_count' => 4, 'page' => 1]);
    }

    protected function openTheDsarQueueAs(User $user, string $query = ''): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/dsar-requests'.$query));
    }

    protected function assertDsarQueueRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'dsar_queue_viewed']);
    }

    protected function browseTheDsarQueue(?string $companyId = null): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::withQueryParams($companyId === null ? [] : ['company' => $companyId])
            ->test(ListDsarRequests::class);
    }

    protected function assertDsarRefusalShown(Testable $testable): void
    {
        $testable->assertNotified('The company id field must be a valid UUID.');
        $testable->assertCountTableRecords(0);
        $this->assertDatabaseMissing('audit_trail', ['action' => 'dsar_queue_viewed']);
    }

    protected function assertNoDsarRequestsQueued(Testable $testable): void
    {
        $testable->assertSeeText('No DSAR requests');
        $testable->assertCountTableRecords(0);
        $this->assertCountsShown($testable, 'Open: 0 · Overdue: 0 · Due within 7 days: 0');
    }

    protected function assertCountsShown(TestResponse|Testable $shownPage, string $counts): void
    {
        $shownPage->assertSeeText($counts);
    }

    protected function aPageOfRequestsAndALaterOne(): DsarRequestRecord
    {
        $latestDsarRequest = $this->aRequestOnContoso()->dueAt(self::DUE_IN_SIX_DAYS_ON)->createOne();
        $this->aRequestOnContoso()->dueAt(self::DUE_IN_THREE_DAYS_ON)->fulfilled()->count(self::PAGE_SIZE)->create();

        return $latestDsarRequest;
    }

    protected function assertDsarPageShowsOnly(Testable $testable, DsarRequestRecord $shownDsarRequest): void
    {
        $testable->assertCanSeeTableRecords([$shownDsarRequest]);
        $component = $testable->instance();
        $this->assertInstanceOf(ListDsarRequests::class, $component);
        $dsarRequests = $component->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $dsarRequests);
        $this->assertCount(1, $dsarRequests->items());
    }

    protected function oneRequestInEachState(): DsarRequestRecord
    {
        $this->aRequestOnContoso()->create();
        $this->aRequestOnContoso()->fulfilled()->create();
        $this->aRequestOnContoso()->cancelled()->create();

        return $this->aRequestOnContoso()->rejected()->createOne();
    }

    protected function assertStatusWordsOffered(Testable $testable): void
    {
        $testable->assertTableFilterExists('status', fn (SelectFilter $selectFilter): bool => $selectFilter->getOptions() === [
            'in_progress' => 'In progress',
            'fulfilled' => 'Fulfilled',
            'rejected' => 'Rejected',
            'cancelled' => 'Withdrawn',
        ]);
    }

    protected function assertOnlyDsarRequestShown(Testable $testable, DsarRequestRecord $shownDsarRequest): void
    {
        $testable->assertCanSeeTableRecords([$shownDsarRequest]);
        $testable->assertCountTableRecords(1);
    }

    /**
     * @return array{0: DsarRequestRecord, 1: DsarRequestRecord}
     */
    protected function threeRequestsAroundTheirDeadlines(): array
    {
        $overdueDsarRequest = $this->aRequestOnContoso()->dueAt(self::OVERDUE_ON)->createOne();
        $breachedDsarRequest = $this->aRequestOnContoso()->dueAt(self::OVERDUE_ON)->slaBreached()->fulfilled()->createOne();
        $this->aRequestOnContoso()->forSubject($this->company, $this->admin)->dueAt(self::DUE_IN_SIX_DAYS_ON)->create();

        return [$overdueDsarRequest, $breachedDsarRequest];
    }

    protected function dsarRequestRowLinkOf(DsarRequestRecord $dsarRequest): ?string
    {
        $component = $this->browseTheDsarQueue()->instance();
        if (! $component instanceof ListDsarRequests) {
            $this->fail('The DSAR queue page is not the DSAR list.');
        }

        return $component->getTable()->getRecordUrl($dsarRequest);
    }

    /**
     * @return list<DsarRequestRecord>
     */
    protected function fourRequestsCreatedAgainstTheSort(): array
    {
        $fabrikamsDsarRequest = $this->aRequestOnAnotherCompany()->dueAt(self::DUE_IN_SIX_DAYS_ON)->createOne();
        $dueSoonDsarRequest = $this->aRequestOnContoso()->forSubject($this->company, $this->admin)->dueAt(self::DUE_IN_THREE_DAYS_ON)->createOne();
        $this->travelTo(self::BREACH_FLAGGED_ON);
        $breachedDsarRequest = $this->aRequestOnContoso()->dueAt(self::OVERDUE_ON)->slaBreached()->createOne();
        $this->travelTo(self::DOWNLOAD_EXPIRED_ON);
        $expiredDsarRequest = $this->aRequestOnContoso()->dueAt(self::FULFILLED_REQUEST_DUE_ON)->fulfilled()->downloadExpired()->createOne();
        $this->travelTo(self::TODAY);

        return [$expiredDsarRequest, $breachedDsarRequest, $dueSoonDsarRequest, $fabrikamsDsarRequest];
    }

    /**
     * @param  list<DsarRequestRecord>  $dsarRequests
     */
    protected function assertRequestsShownSoonestFirst(TestResponse $response, array $dsarRequests): void
    {
        $this->assertCount(4, $dsarRequests);
        $response->assertOk();
        $response->assertSeeTextInOrder(array_merge(...array_map($this->rowTextOf(...), $dsarRequests)));
    }

    /**
     * @return list<string>
     */
    protected function rowTextOf(DsarRequestRecord $dsarRequest): array
    {
        return [
            $dsarRequest->company->name,
            $dsarRequest->subject->name,
            $dsarRequest->requestedBy->name,
            $dsarRequest->requested_at->format('Y-m-d'),
            $dsarRequest->sla_deadline->format('Y-m-d'),
            (string) $dsarRequest->daysRemaining(),
            $dsarRequest->status->label(),
            $dsarRequest->sla_breached_at?->format('Y-m-d') ?? '—',
            $dsarRequest->download_expired_at?->format('Y-m-d') ?? '—',
        ];
    }
}
