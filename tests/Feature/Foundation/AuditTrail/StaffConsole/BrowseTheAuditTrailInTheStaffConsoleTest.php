<?php

namespace Tests\Feature\Foundation\AuditTrail\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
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
        $this->assertTrailPageRefused($response);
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
    public function when_staff_pick_only_the_start_of_a_date_range_then_they_see_the_refusal_and_no_rows(): void
    {
        // Given staff browsing the audit trail
        $testable = $this->browseTheAuditTrail();
        $viewsBeforeTheFilter = $this->viewsRecorded();

        // When they pick only the date the range starts on
        $testable->filterTable('within', ['from' => '2026-12-01']);

        // Then the range's refusal is shown, no row is listed, and no further view is recorded
        $this->assertRefusalShown($testable, 'The within filter must be two ISO-8601 (YYYY-MM-DD) dates separated by a comma.', $viewsBeforeTheFilter);
    }

    #[Test]
    public function when_the_filter_form_is_sent_a_company_it_cannot_read_then_staff_see_the_refusal_and_the_form_is_cleared(): void
    {
        // Given staff browsing the audit trail
        $testable = $this->browseTheAuditTrail();

        // When the filter form's company arrives as a list instead of one id
        $testable->set('tableDeferredFilters.who.company', [$this->company->getKey()]);

        // Then the refusal is shown, the form is cleared, and only the opening's view is recorded
        $this->assertFilterFormRefused($testable, 'tableDeferredFilters.who.company', AuditAction::AuditTrailViewed);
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

    #[Test]
    #[DataProvider('provideUnreadableAddresses')]
    public function when_the_audit_trail_address_carries_filters_it_cannot_read_then_staff_see_the_refusal_and_no_rows(array $filters): void
    {
        // Given Contoso's audit trail

        // When staff open it at an address whose filters are the wrong shape
        $testable = $this->browseTheAuditTrailAt($filters);

        // Then the refusal is shown, no row is listed, and no view is recorded
        $this->assertRefusalShown($testable, 'The list\'s filters, search or page could not be read.', 0);
    }

    // Edge
    #[Test]
    public function when_a_row_names_no_actor_then_it_reads_system(): void
    {
        // Given a platform row the system wrote, with no person behind it
        $auditEntry = AuditEntry::factory()->platformLevel()->system()->recordedAt(CarbonImmutable::parse(self::PLATFORM_BY_THE_SYSTEM_AT))->create();

        // When staff open the audit trail
        $testable = $this->browseTheAuditTrail();

        // Then its line names "System" as who acted
        $this->assertLineShows($testable, $auditEntry, ['who' => 'System']);
    }

    #[Test]
    public function when_a_change_is_to_an_encrypted_field_then_the_field_is_named_and_no_value_is_shown(): void
    {
        // Given the row Contoso's signup wrote when its owner set their emergency contact, every field stored encrypted
        $auditEntry = AuditEntry::query()->where('action', AuditAction::EmergencyContactUpdated)->sole();

        // When staff open the audit trail
        $testable = $this->browseTheAuditTrail();

        // Then the line names each field as hidden, and neither the stored nor the plain phone appears
        $this->assertChangeHidesItsValues($testable, $auditEntry);
    }

    #[Test]
    #[DataProvider('provideStoredValues')]
    public function when_a_plain_change_holds_a_switch_an_empty_value_or_a_number_then_each_reads_in_words(mixed $from, mixed $to, string $line): void
    {
        // Given a member's change whose stored values are of that kind
        $auditEntry = AuditEntry::factory()->forCompany($this->company)->byMember($this->member, 'employee')
            ->withChanges(['setting' => ['from' => $from, 'to' => $to]])->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_ITS_ADMIN_AT))->create();

        // When staff open the audit trail
        $testable = $this->browseTheAuditTrail();

        // Then the change reads in words
        $this->assertLineShows($testable, $auditEntry, ['changes' => $line]);
    }

    #[Test]
    public function when_staff_turn_to_the_second_page_then_the_next_rows_are_shown(): void
    {
        // Given staff on the first page of a trail a full page longer than the rows of 1 December — Contoso's four and that page's own view
        $this->aFullPageOfRows();
        $testable = $this->browseTheAuditTrail();
        $firstDecemberAuditEntries = AuditEntry::query()->where('recorded_at', self::MADE_AT)->get()->all();

        // When staff turn to the second page
        $testable->call('gotoPage', 2);

        // Then only the rows of 1 December are shown, on pages of 15, the only size offered
        $this->assertOnlyRowsShown($testable, $firstDecemberAuditEntries);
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
            'subjectId' => ['subjectId' => $this->member->getKey()],
        ]);

        // Then only the admin's removal is shown, and the filters reach the view recorded as Contoso's
        $this->assertOnlyRowsShown($testable, [$auditEntries['contoso by its admin']]);
        $this->assertTrailViewRecordedFromThePage([
            'company' => $this->company->getKey(),
            'within' => '2026-12-01,2026-12-07',
            'actor' => $this->admin->getKey(),
            'action' => 'member_removed',
            'subject_type' => 'user',
            'subject_id' => $this->member->getKey(),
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
    public function when_staff_open_the_audit_trail_at_an_address_naming_a_company_then_only_its_rows_are_shown_and_the_view_is_the_companys(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff open the audit trail at an address naming Contoso, as its company page links to it
        $testable = $this->browseTheAuditTrailAt(['who' => ['company' => $this->company->getKey()]]);

        // Then only Contoso's rows are shown, and the view is recorded as Contoso's
        $this->assertOnlyRowsShown($testable, [$auditEntries['contoso by staff'], $auditEntries['contoso by its admin'], ...$this->contososReadyMadeRows()]);
        $this->assertTrailViewRecordedFromThePage(['company' => $this->company->getKey()], $this->company);
    }

    #[Test]
    public function when_staff_open_the_audit_trail_at_an_address_naming_an_invoice_then_only_its_rows_are_shown_and_the_view_is_the_companys(): void
    {
        // Given staff reviewed two of Contoso's invoices
        $auditEntries = $this->twoInvoicesReviewed();

        // When staff open the audit trail at an address naming Contoso and the first invoice, as the invoice review links to it
        $testable = $this->browseTheAuditTrailAt([
            'who' => ['company' => $this->company->getKey()],
            'subjectType' => ['value' => 'invoice'],
            'subjectId' => ['subjectId' => self::FIRST_INVOICE_ID],
        ]);

        // Then only the first invoice's review is shown, and the view is recorded as Contoso's with the invoice
        $this->assertOnlyRowsShown($testable, [$auditEntries['first invoice']]);
        $this->assertTrailViewRecordedFromThePage(['company' => $this->company->getKey(), 'subject_type' => 'invoice', 'subject_id' => self::FIRST_INVOICE_ID], $this->company);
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
        // Given two staff members, Contoso's three members, each named apart from the order they were added in, and a member Contoso removed
        $platformAdmin = $this->twoNamedPlatformAdmins();
        $this->nameContososMembers();
        $this->aRemovedContosoMember();

        // When staff pick Contoso and open the who-acted choices
        $whoActedChoices = $this->whoActedChoicesFor($this->company->getKey());

        // Then all Lesily staff and each staff member by name are offered, then Contoso's current members by name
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
    public function when_staff_pick_another_company_then_the_person_chosen_is_cleared_and_the_choices_redraw_at_once(): void
    {
        // Given staff with Contoso and its admin chosen in the filter form
        $testable = $this->browseTheAuditTrail()
            ->set('tableDeferredFilters.who.company', $this->company->getKey())
            ->set('tableDeferredFilters.who.actor', $this->admin->getKey());

        // When they pick the other company
        $testable->set('tableDeferredFilters.who.company', $this->otherCompany->getKey());

        // Then the admin is no longer chosen, and the company field redraws the choices as it changes
        $this->assertCompanyPickRedrawsAtOnce($testable);
    }

    #[Test]
    public function when_staff_open_the_filters_then_the_range_takes_two_dates_and_the_action_and_subject_choices_read_in_words(): void
    {
        // Given the audit trail page

        // When staff open it
        $testable = $this->browseTheAuditTrail();

        // Then the range offers a start and an end date, and the action and subject choices read in words
        $this->assertFilterFormOffersItsChoices($testable);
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
    public function when_staff_open_the_audit_trail_then_each_line_shows_when_where_who_what_and_how_serious(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff open the audit trail
        $testable = $this->browseTheAuditTrail();

        // Then a Contoso line and a platform line each show when, where, who with their role, the action and subject in words, the description and the severity
        $this->assertLineShows($testable, $auditEntries['contoso by staff'], [
            'recorded_at' => '2026-12-05 10:00', 'company' => $this->company->name, 'who' => $this->platformAdmin->name, 'actor_role_name' => 'Platform Super Admin',
            'action' => 'Viewed the company', 'subject_type' => 'A company', 'description' => 'Platform admin viewed a company.', 'severity' => 'info',
        ]);
        $this->assertLineShows($testable, $auditEntries['platform by staff'], [
            'recorded_at' => '2026-12-02 10:00', 'company' => 'Platform', 'action' => 'Recorded a data breach', 'subject_type' => 'A data breach', 'severity' => 'critical',
        ]);
    }

    #[Test]
    public function when_a_change_is_to_a_plain_field_then_it_shows_old_and_new(): void
    {
        // Given Contoso renamed to Contoso Lanka
        $auditEntry = AuditEntry::factory()->forCompany($this->company)->byMember($this->owner, 'owner')
            ->ofAction(AuditAction::CompanyDetailsUpdated, AuditSubjectType::Company)->concerning($this->company->getKey())
            ->withChanges(['name' => ['from' => 'Contoso', 'to' => 'Contoso Lanka']])->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_ITS_ADMIN_AT))->create();

        // When staff open the audit trail
        $testable = $this->browseTheAuditTrail();

        // Then the line shows the old name and the new
        $this->assertLineShows($testable, $auditEntry, ['changes' => 'name: Contoso → Contoso Lanka']);
    }

    #[Test]
    public function when_staff_open_a_line_then_its_address_device_and_request_id_are_shown(): void
    {
        // Given a row Contoso's admin made from a known address and device
        $auditEntry = AuditEntry::factory()->forCompany($this->company)->byMember($this->admin, 'admin')->fromOrigin('203.0.113.9', 'Edge on Windows')
            ->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_ITS_ADMIN_AT))->create();

        // When staff open that line
        $testable = $this->openALine($this->browseTheAuditTrail(), $auditEntry);

        // Then its address, device and request id are shown
        $testable->assertMountedActionModalSee(['203.0.113.9', 'Edge on Windows', (string) $auditEntry->request_id]);
    }

    #[Test]
    public function when_staff_open_the_audit_trail_address_then_the_page_loads_and_the_view_is_recorded(): void
    {
        // Given Contoso's own four rows

        // And staff are on a known device
        $this->fromADevice();

        // When staff open the audit trail in the console
        $response = $this->openTheAuditTrailAs($this->platformAdmin);

        // Then the page loads under its title, and the view is recorded from the page
        $this->assertTrailPageShown($response);
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
        $this->assertTrailViewFiltersRecorded([], null);
    }

    protected function openTheAuditTrailAs(User $user): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/audit-trail'));
    }

    protected function assertTrailPageRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'audit_trail_viewed']);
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
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideUnreadableAddresses(): array
    {
        return [
            'the company as a list' => [['who' => ['company' => ['019b2f4e-0000-7000-8000-000000000001']]]],
            'a group as a word' => [['who' => 'contoso']],
            'the switch as a list' => [['platformOnly' => ['isActive' => ['true']]]],
            'a date as a list' => [['within' => ['from' => ['2026-12-01']]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function browseTheAuditTrailAt(array $filters): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::withQueryParams(['filters' => $filters])->test(ListAuditTrail::class);
    }

    /**
     * @param  array<string, string>  $cells
     */
    protected function assertLineShows(Testable $testable, AuditEntry $auditEntry, array $cells): void
    {
        $this->assertNotEmpty($cells);
        foreach ($cells as $column => $state) {
            $testable->assertTableColumnFormattedStateSet($column, $state, $auditEntry);
        }
    }

    protected function assertChangeHidesItsValues(Testable $testable, AuditEntry $auditEntry): void
    {
        $testable->assertTableColumnStateSet('changes', 'name: hidden; email: hidden; phone: hidden; relationship: hidden', $auditEntry);
        $testable->assertDontSee(self::READY_MADE_CONTACT_PHONE);
        /** @var array{changes: array{phone: array{to: string}}} $metadata */
        $metadata = $auditEntry->metadata;
        $testable->assertDontSee($metadata['changes']['phone']['to']);
    }

    /**
     * @return array<string, array{mixed, mixed, string}>
     */
    public static function provideStoredValues(): array
    {
        return [
            'a switch turned off' => [true, false, 'setting: on → off'],
            'an empty value' => ['Asia/Colombo', null, 'setting: Asia/Colombo → —'],
            'a number' => [5, 6, 'setting: 5 → 6'],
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

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function assertTrailViewRecordedFromThePage(array $filters, ?Company $company): void
    {
        $auditEntry = AuditEntry::query()->where('action', AuditAction::AuditTrailViewed)->orderByDesc('id')->firstOrFail();
        $this->assertSame(['127.0.0.1', 'Symfony'], [$auditEntry->ip_address, $auditEntry->user_agent]);
        $this->assertTrailViewFiltersRecorded($filters, $company);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function assertTrailViewFiltersRecorded(array $filters, ?Company $company): void
    {
        $auditEntry = AuditEntry::query()->where('action', AuditAction::AuditTrailViewed)->orderByDesc('id')->firstOrFail();
        $this->assertSame([$company?->getKey(), $this->platformAdmin->getKey()], [$auditEntry->company_id, $auditEntry->actor_user_id]);
        $this->assertEquals($filters, $auditEntry->metadata['filters'] ?? null);
    }

    /**
     * @return array<int, AuditEntry>
     */
    protected function contososReadyMadeRows(): array
    {
        return AuditEntry::query()->where('company_id', $this->company->getKey())->whereNot('action', AuditAction::AuditTrailViewed)->where('recorded_at', self::MADE_AT)->get()->all();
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
    protected function whoActedChoicesFor(mixed $pickedCompany): array
    {
        $testable = $this->browseTheAuditTrail();
        if ($pickedCompany !== null) {
            $testable->set('tableDeferredFilters.who.company', $pickedCompany);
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

    protected function aRemovedContosoMember(): void
    {
        $member = $this->aCompanyMember($this->company);
        $member->update(['name' => 'Aaron Removed']);
        $this->softDeleteMembership($this->company, $member);
    }

    protected function assertCompanyPickRedrawsAtOnce(Testable $testable): void
    {
        $testable->assertSet('tableDeferredFilters.who.actor', null);
        $testable->assertFormFieldExists('who.company', 'tableFiltersForm', fn (Select $select): bool => $select->isLive());
    }

    protected function assertFilterFormOffersItsChoices(Testable $testable): void
    {
        $testable->assertFormFieldExists('within.from', 'tableFiltersForm');
        $testable->assertFormFieldExists('within.until', 'tableFiltersForm');
        $testable->assertFormFieldExists('subjectId.subjectId', 'tableFiltersForm');
        $testable->assertTableFilterExists('action', fn (SelectFilter $selectFilter): bool => ($selectFilter->getOptions()['audit_trail_viewed'] ?? null) === 'Viewed the audit trail'
            && ($selectFilter->getOptions()['breach_recorded'] ?? null) === 'Recorded a data breach');
        $testable->assertTableFilterExists('subjectType', fn (SelectFilter $selectFilter): bool => ($selectFilter->getOptions()['audit_trail'] ?? null) === 'The audit trail'
            && ($selectFilter->getOptions()['breach_incident'] ?? null) === 'A data breach');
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

    protected function openALine(Testable $testable, AuditEntry $auditEntry): Testable
    {
        return $testable->mountAction(TestAction::make('details')->table($auditEntry));
    }

    protected function assertTrailPageShown(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertSee('Audit trail');
    }
}
