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
        $this->assertRefusalShown($testable);
    }

    // Edge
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

    protected function assertRefusalShown(Testable $testable): void
    {
        $testable->assertNotified('The selected plan is invalid.');
        $testable->assertCountTableRecords(0);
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

    protected function assertOnlyMatchFound(Testable $testable, Company $foundCompany): void
    {
        $testable->assertCanSeeTableRecords([$foundCompany]);
        $testable->assertCountTableRecords(1);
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
