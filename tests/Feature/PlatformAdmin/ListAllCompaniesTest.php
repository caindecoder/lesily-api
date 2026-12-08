<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\UseCases\Commands\ListAllCompaniesCommand;
use App\Companies\UseCases\Interactors\ListAllCompaniesInteractor;

class ListAllCompaniesTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string ORIGIN_IP = '198.51.100.7';

    protected const string ORIGIN_USER_AGENT = 'Staff console browser';

    protected const string ORIGIN_REQUEST_ID = 'company-list-request';

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    #[DataProvider('provideRefusedFilters')]
    public function when_a_filter_value_is_refused_then_nothing_is_listed_and_no_view_is_recorded(array $input, string $field, string $message): void
    {
        // Given Contoso

        // When staff ask for a filter value, a page or a search out of bounds
        try {
            $this->listAllCompanies($input);
            $this->fail('The refused input was accepted.');
        } catch (ValidationException $validationException) {
            // Then the field's message refuses it, and no view is recorded
            $this->assertRefusedWithoutRecord($validationException, $field, $message);
        }
    }

    #[Test]
    public function when_the_view_cannot_be_recorded_then_nothing_is_listed(): void
    {
        // Given the audit trail fails after its row is inserted — only the read's transaction can take it back
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff open the list
        try {
            $this->listAllCompanies([]);
            $this->fail('The list was shown without its record.');
        } catch (RuntimeException $runtimeException) {
            // Then the failure reaches the caller, and no view is recorded
            $this->assertFailedWithoutRecord($runtimeException);
        }
    }

    // Edge
    #[Test]
    public function when_no_company_matches_the_search_then_the_list_is_empty_and_the_view_is_recorded(): void
    {
        // Given Contoso and a company the ready-made admin owns
        $this->aCompanyOwnedByTheAdmin();

        // When staff search for a name neither has
        $companies = $this->listAllCompanies(['search' => 'Northwind']);

        // Then nothing is listed, and the view is still recorded
        $this->assertListedCompanies($companies, []);
        $this->assertViewRecorded(['filters' => [], 'search' => 'Northwind', 'result_count' => 0, 'page' => 1]);
    }

    #[Test]
    public function when_staff_open_the_second_page_then_they_see_the_oldest_company_and_the_page_is_recorded(): void
    {
        // Given a page's worth of companies older than Contoso, one day apart
        $olderCompanies = $this->companiesCreatedDaysAgo(...range(1, self::PAGE_SIZE));

        // When staff open the second page
        $companies = $this->listAllCompanies(['page' => 2]);

        // Then only the oldest company is on it, and the page is recorded
        $this->assertListedCompanies($companies, [$olderCompanies[self::PAGE_SIZE - 1]]);
        $this->assertViewRecorded(['filters' => [], 'result_count' => 1, 'page' => 2]);
    }

    #[Test]
    public function when_staff_open_a_page_past_the_last_then_the_list_is_empty_and_the_page_is_recorded(): void
    {
        // Given only Contoso

        // When staff open the fifth page
        $companies = $this->listAllCompanies(['page' => 5]);

        // Then the page is empty, and it is recorded
        $this->assertListedCompanies($companies, []);
        $this->assertViewRecorded(['filters' => [], 'result_count' => 0, 'page' => 5]);
    }

    #[Test]
    public function when_the_request_carries_a_page_the_command_does_not_then_the_first_page_is_listed(): void
    {
        // Given the request carries page 2 outside the command, as a crafted body would
        request()->merge(['page' => 2]);

        // When staff list without a page
        $companies = $this->listAllCompanies([]);

        // Then the first page is listed, and recorded as page 1
        $this->assertListedCompanies($companies, [$this->company]);
        $this->assertViewRecorded(['filters' => [], 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_two_companies_are_created_in_the_same_second_then_the_later_one_is_listed_first(): void
    {
        // Given two companies created in the same second, a day after Contoso
        [$earlierCompany, $laterCompany] = $this->companiesCreatedInOneSecond();

        // When staff list one company a page
        $companies = $this->listAllCompanies(['per_page' => 1]);

        // Then the later of the two is on the first page
        $this->assertListedCompanies($companies, [$laterCompany]);
    }

    #[Test]
    public function when_the_list_holds_more_companies_than_queries_then_it_reads_them_with_fewer_queries_than_rows(): void
    {
        // Given a page's worth of companies, Contoso among them
        Company::factory()->count(self::PAGE_SIZE - 1)->create();

        // When staff list them and every owner is read, as the page shows them
        [$companies, $queryCount] = $this->listAndReadEveryOwnerCountingQueries();

        // Then the full page cost fewer queries than it has rows
        $this->assertReadWithFewerQueriesThanRows($companies, $queryCount);
    }

    #[Test]
    #[DataProvider('provideWildcardNames')]
    public function when_staff_search_for_a_wildcard_character_then_it_matches_only_that_character(string $wildcard, string $name): void
    {
        // Given a company whose name holds the wildcard character, beside Contoso
        $wildcardCompany = Company::factory()->named($name)->create();

        // When staff search for the wildcard character
        $companies = $this->listAllCompanies(['search' => $wildcard]);

        // Then only the company with that character in its name is listed
        $this->assertListedCompanies($companies, [$wildcardCompany]);
    }

    #[Test]
    public function when_staff_search_in_another_letter_case_then_the_company_is_still_listed(): void
    {
        // Given Contoso and a company the ready-made admin owns
        $this->aCompanyOwnedByTheAdmin();

        // When staff search for Contoso's name in lower case
        $companies = $this->listAllCompanies(['search' => strtolower($this->company->name)]);

        // Then Contoso is listed
        $this->assertListedCompanies($companies, [$this->company]);
    }

    // Happy
    #[Test]
    #[DataProvider('provideSearches')]
    public function when_staff_search_the_list_then_only_the_matching_company_is_listed_and_the_search_is_recorded(string $searchedField): void
    {
        // Given Contoso and a company the ready-made admin owns
        $this->aCompanyOwnedByTheAdmin();
        $term = $this->contosoValueOf($searchedField);

        // When staff search the list for Contoso's value
        $companies = $this->listAllCompanies(['search' => $term]);

        // Then only Contoso is listed, and the search is recorded
        $this->assertListedCompanies($companies, [$this->company]);
        $this->assertViewRecorded(['filters' => [], 'search' => $term, 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    #[DataProvider('provideFilteredFields')]
    public function when_staff_filter_the_list_then_only_the_matching_companies_are_listed_and_the_filter_is_recorded(string $filteredField): void
    {
        // Given Contoso matches the filter and another company beside it does not
        $filter = [$filteredField => $this->contosoAloneMatching($filteredField)];

        // When staff filter the list
        $companies = $this->listAllCompanies($filter);

        // Then only Contoso is listed, and the filter is recorded
        $this->assertListedCompanies($companies, [$this->company]);
        $this->assertViewRecorded(['filters' => $filter, 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_staff_search_and_filter_together_then_only_companies_matching_both_are_listed(): void
    {
        // Given Contoso's trial ended, and a company on its trial whose BR number also starts PV-
        $filter = ['status' => $this->expiredContosoBesideATrial(), 'search' => 'PV-'];

        // When staff filter by trial ended and search for PV-
        $companies = $this->listAllCompanies($filter);

        // Then only Contoso is listed, and both are recorded
        $this->assertListedCompanies($companies, [$this->company]);
        $this->assertViewRecorded(['filters' => ['status' => $filter['status']], 'search' => 'PV-', 'result_count' => 1, 'page' => 1]);
    }

    #[Test]
    public function when_staff_open_the_list_then_they_see_every_company_newest_first_and_the_view_is_recorded(): void
    {
        // Given three more companies, created two days, one day and three days ago, in that order
        [$twoDaysOldCompany, $oneDayOldCompany, $threeDaysOldCompany] = $this->companiesCreatedDaysAgo(2, 1, 3);

        // When staff open the list
        $companies = $this->listAllCompanies([]);

        // Then every company is listed newest first, and the view is recorded
        $this->assertListedCompanies($companies, [$this->company, $oneDayOldCompany, $twoDaysOldCompany, $threeDaysOldCompany]);
        $this->assertViewRecorded(['filters' => [], 'result_count' => 4, 'page' => 1]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function provideRefusedFilters(): array
    {
        return [
            'a plan that does not exist' => [['plan' => 'platinum'], 'plan', 'The selected plan is invalid.'],
            'a status that does not exist' => [['status' => 'suspended'], 'status', 'The selected status is invalid.'],
            'a country Lesily does not serve' => [['country' => 'IN'], 'country', 'The selected country is invalid.'],
            'more than 100 a page' => [['per_page' => 101], 'per_page', 'The per page field must not be greater than 100.'],
            'a page below the first' => [['page' => 0], 'page', 'The page field must be at least 1.'],
            'a search over 255 characters' => [['search' => str_repeat('a', 256)], 'search', 'The search field must not be greater than 255 characters.'],
            'an empty plan' => [['plan' => ''], 'plan', 'The plan field must have a value.'],
            'an empty status' => [['status' => ''], 'status', 'The status field must have a value.'],
            'an empty country' => [['country' => ''], 'country', 'The country field must have a value.'],
            'an empty search' => [['search' => ''], 'search', 'The search field must have a value.'],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, Company>
     */
    protected function listAllCompanies(array $input): LengthAwarePaginator
    {
        return app(ListAllCompaniesInteractor::class)->execute(
            ListAllCompaniesCommand::validateAndCreate($input),
            $this->platformAdmin,
            new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }

    protected function assertRefusedWithoutRecord(ValidationException $validationException, string $field, string $message): void
    {
        $this->assertContains($message, $validationException->errors()[$field] ?? []);
        $this->assertDatabaseMissing('audit_trail', ['action' => 'company_list_viewed']);
    }

    protected function assertFailedWithoutRecord(RuntimeException $runtimeException): void
    {
        $this->assertSame('induced audit failure', $runtimeException->getMessage());
        $this->assertDatabaseMissing('audit_trail', ['action' => 'company_list_viewed']);
    }

    /**
     * @param  LengthAwarePaginator<int, Company>  $companies
     * @param  list<Company>  $expected
     */
    protected function assertListedCompanies(LengthAwarePaginator $companies, array $expected): void
    {
        $this->assertSame(
            array_map(fn (Company $company): mixed => $company->getKey(), $expected),
            $companies->getCollection()->map(fn (Company $company): mixed => $company->getKey())->all(),
        );
        $this->assertSame(count($expected), count($companies->items()));
    }

    protected function assertViewRecorded(array $metadata): void
    {
        $this->assertDatabaseHas('audit_trail', [
            'event_class' => 'CompanyListViewed',
            'subject_type' => 'company_list',
            'subject_id' => null,
            'action' => 'company_list_viewed',
            'company_id' => null,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'severity' => 'info',
            'ip_address' => self::ORIGIN_IP,
            'user_agent' => self::ORIGIN_USER_AGENT,
            'request_id' => self::ORIGIN_REQUEST_ID,
        ]);
        $this->assertEquals($metadata, AuditEntry::query()->where('action', 'company_list_viewed')->sole()->metadata);
    }

    /**
     * @return list<Company>
     */
    protected function companiesCreatedDaysAgo(int ...$daysAgo): array
    {
        $companies = [];
        foreach ($daysAgo as $days) {
            $this->travelTo(now()->subDays($days));
            $companies[] = Company::factory()->create();
            $this->travelBack();
        }

        return $companies;
    }

    /**
     * @return array{0: Company, 1: Company}
     */
    protected function companiesCreatedInOneSecond(): array
    {
        $this->travelTo(now()->addDay()->startOfSecond());
        $companies = [Company::factory()->create(), Company::factory()->create()];
        $this->travelBack();

        return $companies;
    }

    /**
     * @return array{0: LengthAwarePaginator<int, Company>, 1: int}
     */
    protected function listAndReadEveryOwnerCountingQueries(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $companies = $this->listAllCompanies([]);
        $companies->getCollection()->each(fn (Company $company): string => $company->ownerAccount->email);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$companies, $queryCount];
    }

    /**
     * @param  LengthAwarePaginator<int, Company>  $companies
     */
    protected function assertReadWithFewerQueriesThanRows(LengthAwarePaginator $companies, int $queryCount): void
    {
        $this->assertCount(self::PAGE_SIZE, $companies->items());
        $this->assertLessThan(self::PAGE_SIZE, $queryCount);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function provideWildcardNames(): array
    {
        return [
            'a percent sign' => ['%', '100% Cotton'],
            'an underscore' => ['_', 'Blue_Line Logistics'],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function provideSearches(): array
    {
        return [
            'company name' => ['name'],
            'owner email' => ['owner_email'],
            'BR number' => ['br_number'],
            'EPF number' => ['epf_number'],
        ];
    }

    protected function contosoValueOf(string $searchedField): string
    {
        return match ($searchedField) {
            'owner_email' => $this->owner->email,
            default => $this->company->{$searchedField},
        };
    }
}
