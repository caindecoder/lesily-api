<?php

namespace Tests\Feature\Foundation\AuditTrail\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\IO\Filament\Pages\ListAuditTrail;

class BrowseTheAuditTrailInTheStaffConsoleTest extends AuditTrailStaffConsoleTestCase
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
    public function when_a_signed_in_person_who_is_not_staff_opens_the_audit_trail_then_nothing_is_found(): void
    {
        // Given Contoso's owner, who is not on the staff list

        // When they open the audit trail in the console
        $response = $this->openTheAuditTrailAs($this->owner);

        // Then nothing is found, and no view is recorded
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'audit_trail_viewed']);
    }

    #[Test]
    public function when_a_refused_filter_reaches_the_page_then_staff_see_the_refusal_and_no_rows(): void
    {
        // Given staff browsing the audit trail with the platform only switched on
        $testable = $this->filterTheAuditTrail(['platformOnly' => true]);
        $viewsBeforeTheFilter = $this->viewsRecorded();

        // When they also pick Contoso
        $testable->filterTable('who', ['company' => $this->company->getKey()]);

        // Then the refusal is shown, no row is listed, and no further view is recorded
        $this->assertRefusalShown($testable, 'The company field is prohibited when platform only is true.', $viewsBeforeTheFilter);
    }

    #[Test]
    #[DataProvider('provideUnreadableAuditTrailStates')]
    public function when_the_audit_trail_is_sent_state_it_cannot_read_then_staff_see_the_refusal_and_no_rows(string $statePath, mixed $value): void
    {
        // Given staff browsing the audit trail
        $testable = $this->browseTheAuditTrail();

        // When the page is sent table state of the wrong shape
        $testable->set($statePath, $value);

        // Then the refusal is shown, no row is listed, and only the first view is recorded
        $this->assertTableStateRefused($testable, AuditAction::AuditTrailViewed);
    }

    // Edge
    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_next_rows_are_shown(): void
    {
        // Given staff on the first page of a trail a full page longer than the rows of 1 December — Contoso's four and that page's own view
        $this->aFullPageOfRows();
        $testable = $this->browseTheAuditTrail();
        $firstDecemberEntries = AuditEntry::query()->where('recorded_at', self::MADE_AT)->get()->all();

        // When staff turn to the second page
        $testable->call('gotoPage', 2);

        // Then only the rows of 1 December are shown, on pages of 15, the only size offered
        $this->assertOnlyRowsShown($testable, $firstDecemberEntries);
        $this->assertPagesOfFifteenOnly($testable);
    }

    // Happy
    #[Test]
    public function when_staff_filter_on_the_page_then_only_the_matching_rows_are_shown_and_the_filters_are_recorded(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff filter the page to Contoso's admin, the first week of December, members removed and users
        $testable = $this->filterTheAuditTrail([
            'who' => ['company' => $this->company->getKey(), 'actor' => $this->admin->getKey()],
            'within' => ['from' => '2026-12-01', 'until' => '2026-12-07'],
            'action' => 'member_removed',
            'subjectType' => 'user',
        ]);

        // Then only the admin's removal is shown, and the filters reach the view recorded as Contoso's
        $this->assertOnlyRowsShown($testable, [$auditEntries['contoso by its admin']]);
        $this->assertTrailViewRecordedFromThePage([
            'company' => $this->company->getKey(),
            'within' => '2026-12-01,2026-12-07',
            'actor' => $this->admin->getKey(),
            'action' => 'member_removed',
            'subject_type' => 'user',
        ], $this->company);
    }

    #[Test]
    public function when_staff_switch_on_platform_only_then_only_the_platform_rows_are_shown_and_the_switch_is_recorded(): void
    {
        // Given staff on the audit trail of Contoso's own four rows and six newer rows of Contoso, another company and the platform — the page's first view is a platform row too
        $auditEntries = $this->theMixedAuditTrail();
        $testable = $this->browseTheAuditTrail();
        $firstViewAuditEntry = AuditEntry::query()->where('action', AuditAction::AuditTrailViewed)->sole();

        // When they switch on platform only
        $testable->filterTable('platformOnly', true);

        // Then only the rows with no company are shown, and the switch reaches the view recorded as the platform's
        $this->assertOnlyRowsShown($testable, [$auditEntries['platform by the system'], $auditEntries['platform by the second staff member'], $auditEntries['platform by staff'], $firstViewAuditEntry]);
        $this->assertTrailViewRecordedFromThePage(['platform_only' => true], null);
    }

    #[Test]
    public function when_staff_open_the_who_acted_choices_with_no_company_picked_then_all_staff_and_each_staff_member_are_offered(): void
    {
        // Given two staff members, named apart from the order they were added in
        $platformAdmin = $this->twoNamedPlatformAdmins();

        // When staff open the who-acted choices with no company picked
        $whoActedChoices = $this->whoActedChoicesFor(null);

        // Then all Lesily staff is offered first, then each staff member by name, and no member
        $this->assertSame(['lesily_support' => 'All Lesily staff', $platformAdmin->getKey() => 'Amal Silva', $this->platformAdmin->getKey() => 'Zoe Perera'], $whoActedChoices);
    }

    #[Test]
    public function when_staff_open_the_who_acted_choices_with_a_company_picked_then_its_members_follow_the_staff(): void
    {
        // Given two staff members, and Contoso's three members, each named apart from the order they were added in
        $platformAdmin = $this->twoNamedPlatformAdmins();
        $this->nameContososMembers();

        // When staff pick Contoso and open the who-acted choices
        $whoActedChoices = $this->whoActedChoicesFor($this->company);

        // Then all Lesily staff and each staff member by name are offered, then Contoso's members by name
        $this->assertSame([
            'lesily_support' => 'All Lesily staff',
            $platformAdmin->getKey() => 'Amal Silva',
            $this->platformAdmin->getKey() => 'Zoe Perera',
            $this->member->getKey() => 'Anura Kumara',
            $this->admin->getKey() => 'Bimal Jayasuriya',
            $this->owner->getKey() => 'Chandra Fernando',
        ], $whoActedChoices);
    }

    #[Test]
    public function when_staff_search_the_company_choices_then_the_matching_companies_are_offered(): void
    {
        // Given Contoso and another company named apart from it
        $this->otherCompany->update(['name' => 'Northwind Traders']);

        // When staff search the company choices for a part inside Contoso's name
        $offeredLabels = $this->companyChoicesFor('ntos');

        // Then only Contoso is offered, by its name and BR number
        $this->assertSame([$this->company->getKey() => "{$this->company->name} ({$this->company->br_number})"], $offeredLabels);
    }

    #[Test]
    public function when_staff_open_the_audit_trail_address_then_the_page_loads_and_the_view_is_recorded(): void
    {
        // Given Contoso's own four rows

        // When staff open the audit trail in the console
        $response = $this->openTheAuditTrailAs($this->platformAdmin);

        // Then the page loads under its title, and the view is recorded from the page
        $response->assertOk();
        $response->assertSee('Audit trail');
        $this->assertTrailViewRecordedFromThePage([], null);
    }

    protected function openTheAuditTrailAs(User $user): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/audit-trail'));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function filterTheAuditTrail(array $filters): Testable
    {
        $testable = $this->browseTheAuditTrail();
        foreach ($filters as $filter => $data) {
            $testable->filterTable($filter, $data);
        }

        return $testable;
    }

    protected function browseTheAuditTrail(): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ListAuditTrail::class);
    }

    protected function viewsRecorded(): int
    {
        return AuditEntry::query()->where('action', AuditAction::AuditTrailViewed)->count();
    }

    protected function assertRefusalShown(Testable $testable, string $message, int $viewsRecorded): void
    {
        $testable->assertNotified($message);
        $testable->assertCountTableRecords(0);
        $this->assertSame($viewsRecorded, $this->viewsRecorded());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function provideUnreadableAuditTrailStates(): array
    {
        return [
            'page as text' => ['paginators.page', 'abc'],
            'filters cleared' => ['tableFilters', null],
            'the company group as a word' => ['tableFilters.who', 'Contoso'],
            'the person as a list' => ['tableFilters.who.actor', ['lesily_support']],
            'the date range as a word' => ['tableFilters.within', '2026-12-01'],
        ];
    }

    /**
     * @param  array<int, AuditEntry>  $auditEntries
     */
    protected function assertOnlyRowsShown(Testable $testable, array $auditEntries): void
    {
        $testable->assertCanSeeTableRecords($auditEntries);
        $component = $testable->instance();
        $this->assertInstanceOf(ListAuditTrail::class, $component);
        $listedAuditEntries = $component->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $listedAuditEntries);
        $this->assertCount(count($auditEntries), $listedAuditEntries->items());
    }

    protected function assertPagesOfFifteenOnly(Testable $testable): void
    {
        $component = $testable->instance();
        $this->assertInstanceOf(ListAuditTrail::class, $component);
        $this->assertSame([self::PAGE_SIZE], $component->getTable()->getPaginationPageOptions());
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function assertTrailViewRecordedFromThePage(array $filters, ?Company $company): void
    {
        $auditEntry = AuditEntry::query()->where('action', AuditAction::AuditTrailViewed)->orderByDesc('id')->firstOrFail();
        $this->assertSame([$company?->getKey(), $this->platformAdmin->getKey(), '127.0.0.1', 'Symfony'], [$auditEntry->company_id, $auditEntry->actor_user_id, $auditEntry->ip_address, $auditEntry->user_agent]);
        $this->assertEquals($filters, $auditEntry->metadata['filters'] ?? null);
    }

    protected function twoNamedPlatformAdmins(): User
    {
        $this->platformAdmin->update(['name' => 'Zoe Perera']);
        $platformAdmin = $this->aSecondPlatformAdmin();
        $platformAdmin->update(['name' => 'Amal Silva']);

        return $platformAdmin;
    }

    /**
     * @return array<array<string>|string>
     */
    protected function whoActedChoicesFor(?Company $company): array
    {
        $testable = $this->browseTheAuditTrail();
        if ($company !== null) {
            $testable->set('tableFilters.who.company', $company->getKey());
        }

        $whoActedChoices = [];
        $testable->assertFormFieldExists('who.actor', 'tableFiltersForm', function (Select $select) use (&$whoActedChoices): bool {
            $whoActedChoices = $select->getOptions();

            return true;
        });

        return $whoActedChoices;
    }

    protected function nameContososMembers(): void
    {
        $this->owner->update(['name' => 'Chandra Fernando']);
        $this->admin->update(['name' => 'Bimal Jayasuriya']);
        $this->member->update(['name' => 'Anura Kumara']);
    }

    /**
     * @return array<string, string>
     */
    protected function companyChoicesFor(string $search): array
    {
        $offeredLabels = [];
        $this->browseTheAuditTrail()->assertFormFieldExists('who.company', 'tableFiltersForm', function (Select $select) use ($search, &$offeredLabels): bool {
            $offeredLabels = $select->getSearchResults($search);

            return true;
        });

        return $offeredLabels;
    }
}
