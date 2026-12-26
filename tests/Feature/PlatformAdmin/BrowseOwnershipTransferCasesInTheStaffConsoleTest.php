<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ListOwnershipTransferCases;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class BrowseOwnershipTransferCasesInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_the_case_queue_then_nothing_is_found(): void
    {
        // Given Contoso's owner, who is not on the staff list
        // When they open the case queue
        $response = $this->openTheCaseQueueAs($this->owner);

        // Then nothing is found, and no view is recorded
        $this->assertQueueRefused($response);
    }

    #[Test]
    public function when_the_queue_is_opened_for_a_malformed_company_then_staff_see_the_refusal_and_no_cases(): void
    {
        // Given an open case on Contoso
        $this->anOpenCaseFor($this->company);

        // When staff open the queue for a company id that is not one
        $testable = $this->browseTheCaseQueue('not-a-company-id');

        // Then staff see the refusal, no case is shown, and no view is recorded
        $this->assertRefusalShown($testable);
    }

    #[Test]
    public function when_the_company_the_queue_is_narrowed_to_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given Contoso's queue is open, and another company the ready-made admin owns
        $testable = $this->browseTheCaseQueue($this->company->getKey());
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
    #[DataProvider('provideUnreadableCaseQueueStates')]
    public function when_the_case_queue_is_sent_state_it_cannot_read_then_staff_see_the_refusal_and_no_cases(string $statePath, mixed $value): void
    {
        // Given an open case on Contoso, listed on the open queue
        $this->anOpenCaseFor($this->company);
        $testable = $this->browseTheCaseQueue();

        // When a request sets the queue's table state in a shape it cannot read
        $testable->set($statePath, $value);

        // Then staff see the refusal, no case is shown, and only the opening's view is recorded
        $this->assertTableStateRefused($testable, AuditAction::CaseQueueViewed);
    }

    // Edge
    #[Test]
    public function when_there_are_no_cases_then_the_page_says_so(): void
    {
        // Given Contoso, with no ownership-transfer case
        // When staff open the case queue
        $testable = $this->browseTheCaseQueue();

        // Then the page says there are none
        $this->assertNothingQueued($testable);
    }

    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_older_cases_are_shown(): void
    {
        // Given a page's worth of Contoso's cases opened today and one opened three days ago
        $oldestOwnershipTransferCase = $this->aPageOfCasesAndAnOlderOne();

        // When staff turn to the second page
        $testable = $this->browseTheCaseQueue()->call('gotoPage', 2);

        // Then only the oldest case is shown, on pages of 15, the only size offered
        $this->assertPageShowsOnly($testable, $oldestOwnershipTransferCase);
        $this->assertPagesOfFifteenOnly($testable);
    }

    #[Test]
    public function when_the_queue_lists_many_companies_cases_then_their_names_are_read_in_fewer_queries_than_rows(): void
    {
        // Given a page's worth of cases, each on a company of its own
        OwnershipTransferCase::factory()->count(self::PAGE_SIZE)->create();

        // When staff open the case queue
        [$testable, $companyReads] = $this->browseTheCaseQueueCountingCompanyReads();

        // Then the page lists every case, its companies read in fewer queries than there are rows
        $this->assertNamesReadTogether($testable, $companyReads);
    }

    // Happy
    #[Test]
    public function when_staff_filter_by_status_then_only_those_cases_are_shown(): void
    {
        // Given an open, a verified and a turned-down case on Contoso
        $verifiedOwnershipTransferCase = $this->oneCaseInEachStatus();

        // When staff filter the queue to verified cases
        $testable = $this->browseTheCaseQueue()->filterTable('status', 'verified');

        // Then the filter offers each status by its word, and only the verified case is shown
        $this->assertFilteredTo($testable, $verifiedOwnershipTransferCase);
    }

    #[Test]
    public function when_the_queue_is_opened_for_one_company_then_only_its_cases_are_shown(): void
    {
        // Given an open case on Contoso and one on a company the ready-made admin owns
        $contososOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $otherOwnershipTransferCase = $this->anOpenCaseFor($this->aCompanyOwnedByTheAdmin());

        // When staff open the queue for Contoso
        $testable = $this->browseTheCaseQueue($this->company->getKey());

        // Then only Contoso's case is shown
        $this->assertOnlyCaseShown($testable, $contososOwnershipTransferCase, $otherOwnershipTransferCase);
    }

    #[Test]
    public function when_staff_click_a_case_then_its_page_opens(): void
    {
        // Given an open case on Contoso
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff click the case's row
        $recordUrl = $this->caseRowLinkOf($ownershipTransferCase);

        // Then it leads to the case's page
        $this->assertSame(ReviewOwnershipTransferCase::getUrl(['case' => $ownershipTransferCase->getKey()]), $recordUrl);
    }

    #[Test]
    public function when_staff_open_the_case_queue_then_each_case_shows_its_details_and_the_view_is_recorded(): void
    {
        // Given another company's case, turned down, opened two days ago, and then Contoso's open case, opened today
        $otherCompany = $this->anOlderTurnedDownCaseBesideContosos();

        // And staff are on a known device
        $this->fromADevice();

        // When staff open the case queue
        $response = $this->openTheCaseQueueAs($this->platformAdmin);

        // Then each case shows its details, newest first, and the view is recorded
        $this->assertCasesShown($response, $otherCompany);
        $this->assertQueueReadAudited($this->consoleRequestOriginOf($response), ['filters' => [], 'result_count' => 2, 'page' => 1]);
    }

    protected function openTheCaseQueueAs(User $user, string $query = ''): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/ownership-transfer-cases'.$query));
    }

    protected function assertQueueRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'case_queue_viewed']);
    }

    protected function browseTheCaseQueue(?string $companyId = null): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::withQueryParams($companyId === null ? [] : ['company' => $companyId])
            ->test(ListOwnershipTransferCases::class);
    }

    protected function assertRefusalShown(Testable $testable): void
    {
        $testable->assertNotified('The company id field must be a valid UUID.');
        $testable->assertCountTableRecords(0);
        $this->assertDatabaseMissing('audit_trail', ['action' => 'case_queue_viewed']);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideUnreadableCaseQueueStates(): array
    {
        return [
            'page as text' => ['paginators.page', 'abc'],
            'filters cleared' => ['tableFilters', null],
            'status as a word' => ['tableFilters.status', 'open'],
            'status value as a list' => ['tableFilters.status.value', ['open']],
        ];
    }

    protected function assertNothingQueued(Testable $testable): void
    {
        $testable->assertSeeText('No ownership-transfer cases');
        $testable->assertCountTableRecords(0);
    }

    protected function aPageOfCasesAndAnOlderOne(): OwnershipTransferCase
    {
        $this->travelTo(now()->subDays(3));
        $oldestOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->travelBack();
        OwnershipTransferCase::factory()->forCompany($this->company)->count(self::PAGE_SIZE)->create();

        return $oldestOwnershipTransferCase;
    }

    protected function assertPageShowsOnly(Testable $testable, OwnershipTransferCase $shownOwnershipTransferCase): void
    {
        $testable->assertCanSeeTableRecords([$shownOwnershipTransferCase]);
        $component = $testable->instance();
        $this->assertInstanceOf(ListOwnershipTransferCases::class, $component);
        $ownershipTransferCases = $component->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $ownershipTransferCases);
        $this->assertCount(1, $ownershipTransferCases->items());
    }

    /**
     * @return array{0: Testable, 1: int}
     */
    protected function browseTheCaseQueueCountingCompanyReads(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $testable = $this->browseTheCaseQueue();
        $companyReads = collect(DB::getQueryLog())
            ->filter(fn (array $loggedQuery): bool => str_contains($loggedQuery['query'], 'from `companies`'))
            ->count();
        DB::disableQueryLog();

        return [$testable, $companyReads];
    }

    protected function assertNamesReadTogether(Testable $testable, int $companyReads): void
    {
        $testable->assertCountTableRecords(self::PAGE_SIZE);
        $this->assertLessThan(self::PAGE_SIZE, $companyReads);
    }

    protected function oneCaseInEachStatus(): OwnershipTransferCase
    {
        $this->anOpenCaseFor($this->company);
        $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected);

        return $this->aVerifiedCaseFor($this->company);
    }

    protected function assertFilteredTo(Testable $testable, OwnershipTransferCase $shownOwnershipTransferCase): void
    {
        $testable->assertTableFilterExists('status', fn (SelectFilter $selectFilter): bool => $selectFilter->getOptions() === ['open' => 'Open', 'verified' => 'Verified', 'closed' => 'Closed']);
        $testable->assertCanSeeTableRecords([$shownOwnershipTransferCase]);
        $testable->assertCountTableRecords(1);
    }

    protected function assertOnlyCaseShown(Testable $testable, OwnershipTransferCase $shownOwnershipTransferCase, OwnershipTransferCase $hiddenOwnershipTransferCase): void
    {
        $testable->assertCanSeeTableRecords([$shownOwnershipTransferCase]);
        $testable->assertCanNotSeeTableRecords([$hiddenOwnershipTransferCase]);
        $testable->assertCountTableRecords(1);
    }

    protected function caseRowLinkOf(OwnershipTransferCase $ownershipTransferCase): ?string
    {
        $component = $this->browseTheCaseQueue()->instance();
        if (! $component instanceof ListOwnershipTransferCases) {
            $this->fail('The case queue page is not the case list.');
        }

        return $component->getTable()->getRecordUrl($ownershipTransferCase);
    }

    protected function anOlderTurnedDownCaseBesideContosos(): Company
    {
        $otherCompany = $this->aCompanyOwnedByTheAdmin();
        $this->travelTo(now()->subDays(2));
        $this->aClosedCaseFor($otherCompany, OwnershipTransferCaseOutcome::Rejected);
        $this->travelBack();
        $this->anOpenCaseFor($this->company);

        return $otherCompany;
    }

    protected function assertCasesShown(TestResponse $response, Company $otherCompany): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder([
            $this->company->name, 'Open', '—', now()->format('Y-m-d'),
            $otherCompany->name, 'Closed', 'Turned down', now()->subDays(2)->format('Y-m-d'),
        ]);
    }
}
