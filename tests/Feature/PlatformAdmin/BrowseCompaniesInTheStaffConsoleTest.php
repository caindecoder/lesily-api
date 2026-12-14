<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use App\Companies\Enums\CompanyStatus;
use PHPUnit\Framework\Attributes\Test;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\IO\Filament\Pages\ListAllCompanies;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;

class BrowseCompaniesInTheStaffConsoleTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_the_company_page_then_nothing_is_found(): void
    {
        // Given Contoso's owner, who is not on the staff list

        // When they open the company page
        $response = $this->openTheCompanyPageAs($this->owner);

        // Then nothing is found, and no view is recorded
        $this->assertCompanyPageRefused($response);
    }

    #[Test]
    public function when_a_refused_filter_reaches_the_page_then_staff_see_the_refusal_and_no_companies(): void
    {
        // Given Contoso

        // When a plan that does not exist reaches the page's filter
        $testable = $this->browseCompanies()->set('tableFilters.plan.value', 'platinum');

        // Then staff see the refusal, and no company is shown
        $this->assertRefusalShown($testable, 'The selected plan is invalid.');
    }

    #[Test]
    #[DataProvider('provideUnreadableCompanyListStates')]
    public function when_the_company_list_is_sent_state_it_cannot_read_then_staff_see_the_refusal_and_no_companies(string $statePath, mixed $value): void
    {
        // Given Contoso, listed on the open company page
        $testable = $this->browseCompanies();

        // When a request sets the page's table state in a shape it cannot read
        $testable->set($statePath, $value);

        // Then staff see the refusal, no company is shown, and only the opening's view is recorded
        $this->assertTableStateRefused($testable, AuditAction::CompanyListViewed);
    }

    #[Test]
    public function when_staff_apply_filters_the_page_cannot_read_then_they_see_the_refusal_and_no_companies(): void
    {
        // Given Contoso, listed on the open company page, with the filter form holding a plan it cannot read
        $testable = $this->browseCompanies()->set('tableDeferredFilters.plan.value', ['free']);

        // When staff apply the filter form
        $testable->call('applyTableFilters');

        // Then staff see the refusal, no company is shown, and only the opening's view is recorded
        $this->assertTableStateRefused($testable, AuditAction::CompanyListViewed);
    }

    #[Test]
    #[DataProvider('provideCallsThatReadTheListBeforeItDraws')]
    public function when_one_request_sends_a_page_it_cannot_read_and_a_call_that_reads_the_list_then_staff_see_the_refusal(string $method): void
    {
        // Given Contoso, listed on the company page staff have open
        $snapshot = $this->companyPageSnapshotFrom($this->openTheCompanyPageAs($this->platformAdmin));

        // When one request sets a page number that is not a number and calls a method that reads the list
        $response = $this->submitToTheConsole($snapshot, ['paginators.page' => 'abc'], $method);

        // Then staff see the refusal, and only the opening's view is recorded
        $this->assertRequestRefusedItsTableState($response);
    }

    #[Test]
    #[DataProvider('provideWrongKindCompanyListValues')]
    public function when_a_filter_value_of_the_wrong_kind_reaches_the_company_list_then_its_own_refusal_is_shown(string $statePath, mixed $value, string $expectedMessage): void
    {
        // Given Contoso, listed on the open company page
        $testable = $this->browseCompanies();

        // When a request sets a readable value the list's own rules refuse
        $testable->set($statePath, $value);

        // Then staff see that rule's refusal, and no company is shown
        $this->assertRefusalShown($testable, $expectedMessage);
    }

    // Edge
    #[Test]
    public function when_staff_search_after_a_refused_state_then_the_list_reads_again(): void
    {
        // Given Contoso and a company the ready-made admin owns, after the page refused a state it cannot read
        $this->aCompanyOwnedByTheAdmin();
        $testable = $this->browseCompanies()->set('tableFilters.plan', 'free');

        // When staff search the page for Contoso's BR number
        $testable->searchTable($this->company->br_number);

        // Then only Contoso is shown
        $this->assertOnlyMatchFound($testable, $this->company);
    }

    #[Test]
    public function when_a_filter_group_arrives_empty_then_the_list_reads_as_before(): void
    {
        // Given Contoso and a company the ready-made admin owns, listed on the open company page
        $this->aCompanyOwnedByTheAdmin();
        $testable = $this->browseCompanies();

        // When a request empties the plan filter's group
        $testable->set('tableFilters.plan', null);

        // Then both companies are listed, as with no plan chosen
        $testable->assertCountTableRecords(2);
        $testable->assertNotNotified('The list\'s filters, search or page could not be read.');
    }

    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_next_companies_are_shown(): void
    {
        // Given a page's worth of companies older than Contoso, the oldest one apart
        $oldestCompany = $this->aPageOfOlderCompanies();

        // When staff turn to the second page
        $testable = $this->browseCompanies()->call('gotoPage', 2);

        // Then the oldest company is shown and Contoso, the newest, is not
        $this->assertPageShows($testable, $oldestCompany);
    }

    // Happy
    #[Test]
    public function when_staff_click_a_company_in_the_list_then_its_page_opens(): void
    {
        // Given Contoso listed on the company page

        // When staff click Contoso's row
        $recordUrl = $this->rowLinkOf($this->company);

        // Then it leads to Contoso's company page
        $this->assertSame(ViewCompanyDetail::getUrl(['company' => $this->company->getKey()]), $recordUrl);
    }

    #[Test]
    public function when_staff_search_on_the_page_then_only_the_matching_company_is_shown(): void
    {
        // Given Contoso and a company the ready-made admin owns
        $this->aCompanyOwnedByTheAdmin();

        // When staff search the page for Contoso's BR number
        $testable = $this->browseCompanies()->searchTable($this->company->br_number);

        // Then only Contoso is shown
        $this->assertOnlyMatchFound($testable, $this->company);
    }

    #[Test]
    #[DataProvider('provideFilteredFields')]
    public function when_staff_filter_on_the_page_then_only_the_matching_companies_are_shown(string $filteredField): void
    {
        // Given Contoso matches the filter and another company beside it does not
        $filterValue = $this->contosoAloneMatching($filteredField);

        // When staff filter the page
        $testable = $this->browseCompanies()->filterTable($filteredField, $filterValue);

        // Then the filter offers that value, and only Contoso is shown
        $this->assertFilteredToContoso($testable, $filteredField, $filterValue);
    }

    #[Test]
    public function when_staff_open_the_company_page_then_each_company_shows_its_details_and_the_view_is_recorded_as_theirs(): void
    {
        // Given Contoso, its trial ended on the Free plan, and a newer company the ready-made admin owns, on its trial
        $this->company->update(['status' => CompanyStatus::TrialExpired]);
        $otherCompany = $this->aCompanyOwnedByTheAdmin();

        // When staff open the company page
        $response = $this->openTheCompanyPageAs($this->platformAdmin);

        // Then each company's details are shown, newest first, and the view is recorded as theirs
        $this->assertDetailsShown($response, $otherCompany);
        $this->assertViewRecordedFor($this->platformAdmin);
    }

    protected function openTheCompanyPageAs(User $user): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/companies'));
    }

    protected function assertCompanyPageRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'company_list_viewed']);
    }

    protected function browseCompanies(): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ListAllCompanies::class);
    }

    protected function assertRefusalShown(Testable $testable, string $expectedMessage): void
    {
        $testable->assertNotified($expectedMessage);
        $testable->assertCountTableRecords(0);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideUnreadableCompanyListStates(): array
    {
        return [
            'page as text' => ['paginators.page', 'abc'],
            'pages as a word' => ['paginators', 'abc'],
            'filters cleared' => ['tableFilters', null],
            'plan as a word' => ['tableFilters.plan', 'free'],
            'plan value as a list' => ['tableFilters.plan.value', ['free']],
            'search as a list' => ['tableSearch', ['Contoso']],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideCallsThatReadTheListBeforeItDraws(): array
    {
        return [
            'select every row' => ['getAllSelectableTableRecordKeys'],
            'next page' => ['nextPage'],
            'previous page' => ['previousPage'],
        ];
    }

    protected function companyPageSnapshotFrom(TestResponse $pageResponse): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $pageResponse->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $encodedSnapshot): string => html_entity_decode($encodedSnapshot))
            ->first(fn (string $decodedSnapshot): bool => data_get(json_decode($decodedSnapshot, true), 'memo.name') === ListAllCompanies::class);
        $this->assertIsString($snapshot);

        return $snapshot;
    }

    protected function assertRequestRefusedItsTableState(TestResponse $response): void
    {
        $this->assertRefusalSentWith($response, 'The list\'s filters, search or page could not be read.');
        $this->assertSame(1, AuditEntry::query()->where('action', AuditAction::CompanyListViewed)->count());
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function provideWrongKindCompanyListValues(): array
    {
        return [
            'plan value as a number' => ['tableFilters.plan.value', 5, 'The plan field must be a string. (and 1 more error)'],
            'page below one' => ['paginators.page', 0, 'The page field must be at least 1.'],
        ];
    }

    protected function assertOnlyMatchFound(Testable $testable, Company $foundCompany): void
    {
        $testable->assertCanSeeTableRecords([$foundCompany]);
        $testable->assertCountTableRecords(1);
    }

    protected function aPageOfOlderCompanies(): Company
    {
        $this->travelTo(now()->subDays(2));
        Company::factory()->count(self::PAGE_SIZE - 1)->create();
        $this->travelTo(now()->subDays(3));
        $oldestCompany = Company::factory()->create();
        $this->travelBack();

        return $oldestCompany;
    }

    protected function assertPageShows(Testable $testable, Company $shownCompany): void
    {
        $testable->assertCanSeeTableRecords([$shownCompany]);
        $testable->assertCanNotSeeTableRecords([$this->company]);
        $component = $testable->instance();
        $this->assertInstanceOf(ListAllCompanies::class, $component);
        $companies = $component->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $companies);
        $this->assertCount(1, $companies->items());
    }

    protected function rowLinkOf(Company $company): ?string
    {
        $component = $this->browseCompanies()->instance();
        if (! $component instanceof ListAllCompanies) {
            $this->fail('The company page is not the company list.');
        }

        return $component->getTable()->getRecordUrl($company);
    }

    protected function assertFilteredToContoso(Testable $testable, string $filteredField, string $filterValue): void
    {
        $testable->assertTableFilterExists($filteredField, fn (SelectFilter $selectFilter): bool => array_key_exists($filterValue, $selectFilter->getOptions()));
        $this->assertOnlyMatchFound($testable, $this->company);
    }

    protected function assertDetailsShown(TestResponse $response, Company $otherCompany): void
    {
        $response->assertOk();
        $response->assertSeeInOrder([
            self::OTHER_COMPANY_NAME, 'LK', '—', 'On trial', $this->admin->name, $this->admin->email, $otherCompany->created_at->format('Y-m-d'),
            'Contoso', 'LK', 'Free', 'Trial ended', $this->owner->name, $this->owner->email, $this->company->created_at->format('Y-m-d'),
        ]);
        $response->assertSee(['Sri Lanka', 'Enterprise']);
    }

    protected function assertViewRecordedFor(User $platformAdmin): void
    {
        $this->assertDatabaseHas('audit_trail', [
            'action' => 'company_list_viewed',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Symfony',
        ]);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }
}
