<?php

namespace Tests\Feature\Foundation\AuditTrail\StaffConsole;

use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Foundation\AuditTrail\UseCases\Commands\ListAuditTrailAsAdminCommand;
use App\Foundation\AuditTrail\UseCases\Interactors\ListAuditTrailAsAdminInteractor;

class ListAuditTrailAsAdminTest extends AuditTrailStaffConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Sad
    #[Test]
    #[DataProvider('provideRefusedFilters')]
    public function when_a_filter_is_refused_then_nothing_is_listed_and_no_view_is_recorded(array $input, string $field, string $message): void
    {
        // Given Contoso's audit trail

        // When staff ask for the audit trail with a filter out of bounds
        try {
            $this->listTheAuditTrailAsStaff($input);
            $this->fail('The refused filter was accepted.');
        } catch (ValidationException $validationException) {
            // Then the field's message refuses it, and no view is recorded
            $this->assertRefusedWithoutRecord($validationException, $field, $message);
        }
    }

    #[Test]
    public function when_filtered_to_a_member_with_no_company_picked_then_nothing_is_listed_and_no_view_is_recorded(): void
    {
        // Given Contoso's audit trail, its admin among its members

        // When staff ask for the audit trail by Contoso's admin without picking Contoso
        try {
            $this->listTheAuditTrailAsStaff(['actor' => $this->admin->getKey()]);
            $this->fail('A member was accepted with no company picked.');
        } catch (ValidationException $validationException) {
            // Then the person is refused, and no view is recorded
            $this->assertRefusedWithoutRecord($validationException, 'actor', 'The actor filter must be all Lesily staff, one of them, or a member of the picked company.');
        }
    }

    #[Test]
    public function when_filtered_to_a_company_and_a_person_outside_it_then_nothing_is_listed_and_no_view_is_recorded(): void
    {
        // Given a member of another company
        $member = $this->aCompanyMember($this->otherCompany);

        // When staff ask for Contoso's audit trail by that member
        try {
            $this->listTheAuditTrailAsStaff(['company' => $this->company->getKey(), 'actor' => $member->getKey()]);
            $this->fail('A person outside the picked company was accepted.');
        } catch (ValidationException $validationException) {
            // Then the person is refused, and no view is recorded
            $this->assertRefusedWithoutRecord($validationException, 'actor', 'The actor filter must be all Lesily staff, one of them, or a member of the picked company.');
        }
    }

    #[Test]
    public function when_the_view_cannot_be_recorded_then_nothing_is_listed(): void
    {
        // Given the audit trail fails after its row is inserted — only the read's transaction can take it back
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff open the audit trail
        try {
            $this->listTheAuditTrailAsStaff([]);
            $this->fail('The audit trail was listed although its view could not be recorded.');
        } catch (RuntimeException $runtimeException) {
            // Then the failure surfaces and the view's row is taken back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    // Edge
    #[Test]
    #[DataProvider('provideFiltersMatchingNothing')]
    public function when_nothing_matches_then_the_list_is_empty_and_the_view_is_still_recorded(array $input, array $filters): void
    {
        // Given Contoso's own four rows, all recorded on 1 December

        // When staff ask for rows no row matches
        $listedAuditEntries = $this->listTheAuditTrailAsStaff($input);

        // Then nothing is listed, and the view is recorded with a count of 0
        $this->assertTrailOpensWith($listedAuditEntries, [], 0);
        $this->assertTrailViewRecorded(['filters' => $filters, 'result_count' => 0, 'page' => 1], null);
    }

    #[Test]
    public function when_filtered_to_a_staff_member_with_no_rows_then_the_list_is_empty_and_the_view_is_still_recorded(): void
    {
        // Given a second staff member who has done nothing yet
        $platformAdmin = $this->aSecondPlatformAdmin();

        // When staff filter the audit trail to them
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['actor' => $platformAdmin->getKey()]);

        // Then nothing is listed, and the view is recorded with a count of 0
        $this->assertTrailOpensWith($listedAuditEntries, [], 0);
        $this->assertTrailViewRecorded(['filters' => ['actor' => $platformAdmin->getKey()], 'result_count' => 0, 'page' => 1], null);
    }

    #[Test]
    public function when_staff_open_the_second_page_then_the_rest_are_listed_and_the_page_is_recorded(): void
    {
        // Given a full page of rows newer than Contoso's own four
        $this->aFullPageOfRows();

        // When staff open the second page
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['page' => '2']);

        // Then Contoso's four are listed there, and the view is recorded as page 2
        $this->assertTrailOpensWith($listedAuditEntries, [], self::PAGE_SIZE + self::READY_MADE_AUDIT_ROWS);
        $this->assertTrailViewRecorded(['filters' => [], 'result_count' => self::READY_MADE_AUDIT_ROWS, 'page' => 2], null);
    }

    #[Test]
    public function when_two_rows_are_recorded_in_the_same_second_then_the_later_one_is_listed_first(): void
    {
        // Given two platform rows recorded in the same second, a day after Contoso's
        [, $laterAuditEntry] = $this->rowsRecordedInOneSecond();

        // When staff list one row a page
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['per_page' => '1']);

        // Then the later of the two alone is on the first page
        $this->assertTrailOpensWith($listedAuditEntries, [$laterAuditEntry], self::READY_MADE_AUDIT_ROWS + 2);
        $this->assertTrailViewRecorded(['filters' => [], 'result_count' => 1, 'page' => 1], null);
    }

    #[Test]
    public function when_filtered_by_a_date_range_then_its_end_day_is_included(): void
    {
        // Given platform rows the second before the range starts, late on its last day and at the start of the day after
        [$dayBeforeAuditEntry, $lastDayAuditEntry, $dayAfterAuditEntry] = $this->rowsAroundTheRange();

        // When staff filter the audit trail from 1 to 15 December
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['within' => '2026-12-01,2026-12-15']);

        // Then the last day's row is listed with Contoso's own four, and neither the day before's nor the day after's is
        $this->assertTrailOpensWith($listedAuditEntries, [$lastDayAuditEntry], self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertTrailLeavesOut($listedAuditEntries, [$dayBeforeAuditEntry, $dayAfterAuditEntry]);
    }

    #[Test]
    public function when_filtered_to_a_member_who_also_acted_elsewhere_then_only_their_rows_in_the_picked_company_are_listed(): void
    {
        // Given Contoso's admin acted in Contoso and in another company they also belong to, and Contoso's member acted too
        [$contosoAuditEntry] = $this->rowsOfTheAdminInBothCompanies();

        // When staff filter the audit trail to Contoso and its admin
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['company' => $this->company->getKey(), 'actor' => $this->admin->getKey()]);

        // Then only the admin's Contoso row is listed, and the view is recorded as Contoso's
        $this->assertTrailOpensWith($listedAuditEntries, [$contosoAuditEntry], 1);
        $this->assertTrailViewRecorded(['filters' => ['company' => $this->company->getKey(), 'actor' => $this->admin->getKey()], 'result_count' => 1, 'page' => 1], $this->company);
    }

    // Happy
    #[Test]
    public function when_staff_open_the_audit_trail_then_every_row_is_listed_newest_first_and_a_platform_view_is_recorded(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff open the audit trail
        $listedAuditEntries = $this->listTheAuditTrailAsStaff([]);

        // Then every row is listed newest first, each naming its company and its actor's role, and one platform view is recorded
        $this->assertTrailOpensWith($listedAuditEntries, [
            $auditEntries['platform by the system'],
            $auditEntries['platform by the second staff member'],
            $auditEntries['contoso by staff'],
            $auditEntries['other company by its member'],
            $auditEntries['contoso by its admin'],
            $auditEntries['platform by staff'],
        ], self::READY_MADE_AUDIT_ROWS + 6);
        $this->assertRowsNameTheirCompanyAndRole($listedAuditEntries, [
            [null, null],
            [null, 'Platform Super Admin'],
            [$this->company->name, 'Platform Super Admin'],
            [$this->otherCompany->name, 'Employee'],
            [$this->company->name, 'Admin'],
            [null, 'Platform Super Admin'],
        ]);
        $this->assertTrailViewRecorded(['filters' => [], 'result_count' => self::READY_MADE_AUDIT_ROWS + 6, 'page' => 1], null);
    }

    #[Test]
    #[DataProvider('provideFilters')]
    public function when_staff_filter_the_audit_trail_then_only_the_matching_rows_are_listed_and_the_filters_are_recorded(array $input, array $expectedKeys, array $filters): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff filter the audit trail
        $listedAuditEntries = $this->listTheAuditTrailAsStaff($input);

        // Then only the matching rows are listed, newest first, and the filters are recorded
        $this->assertTrailOpensWith($listedAuditEntries, array_map(fn (string $key): AuditEntry => $auditEntries[$key], $expectedKeys), count($expectedKeys));
        $this->assertTrailViewRecorded(['filters' => $filters, 'result_count' => count($expectedKeys), 'page' => 1], null);
    }

    #[Test]
    public function when_filtered_to_one_staff_member_then_their_rows_everywhere_are_listed(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff filter the audit trail to one staff member
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['actor' => $this->platformAdmin->getKey()]);

        // Then that staff member's rows in Contoso and on the platform are listed, newest first
        $this->assertTrailOpensWith($listedAuditEntries, [$auditEntries['contoso by staff'], $auditEntries['platform by staff']], 2);
        $this->assertTrailViewRecorded(['filters' => ['actor' => $this->platformAdmin->getKey()], 'result_count' => 2, 'page' => 1], null);
    }

    #[Test]
    public function when_filtered_to_a_company_then_only_its_rows_are_listed_and_the_view_is_that_companys_row(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff filter the audit trail to Contoso
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['company' => $this->company->getKey()]);

        // Then only Contoso's rows are listed, its newest two first, and the view is recorded as Contoso's
        $this->assertTrailOpensWith($listedAuditEntries, [$auditEntries['contoso by staff'], $auditEntries['contoso by its admin']], self::READY_MADE_AUDIT_ROWS + 2);
        $this->assertTrailViewRecorded(['filters' => ['company' => $this->company->getKey()], 'result_count' => self::READY_MADE_AUDIT_ROWS + 2, 'page' => 1], $this->company);
    }

    #[Test]
    public function when_filtered_to_one_subject_then_only_its_rows_are_listed_and_the_subject_is_recorded(): void
    {
        // Given staff reviewed two of Contoso's invoices
        $auditEntries = $this->twoInvoicesReviewed();

        // When staff filter the audit trail to the first invoice
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['subject_type' => 'invoice', 'subjectId' => self::FIRST_INVOICE_ID]);

        // Then only the first invoice's review is listed, and the subject is recorded with the view
        $this->assertTrailOpensWith($listedAuditEntries, [$auditEntries['first invoice']], 1);
        $this->assertTrailViewRecorded(['filters' => ['subject_type' => 'invoice', 'subject_id' => self::FIRST_INVOICE_ID], 'result_count' => 1, 'page' => 1], null);
    }

    #[Test]
    public function when_filtered_to_a_company_and_one_staff_member_then_only_their_rows_there_are_listed(): void
    {
        // Given Contoso's own four rows, and six newer rows of Contoso, another company and the platform
        $auditEntries = $this->theMixedAuditTrail();

        // When staff filter the audit trail to Contoso and one staff member
        $listedAuditEntries = $this->listTheAuditTrailAsStaff(['company' => $this->company->getKey(), 'actor' => $this->platformAdmin->getKey()]);

        // Then only that staff member's Contoso row is listed, and the view is recorded as Contoso's
        $this->assertTrailOpensWith($listedAuditEntries, [$auditEntries['contoso by staff']], 1);
        $this->assertTrailViewRecorded(['filters' => ['company' => $this->company->getKey(), 'actor' => $this->platformAdmin->getKey()], 'result_count' => 1, 'page' => 1], $this->company);
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function provideRefusedFilters(): array
    {
        return [
            'an unknown company' => [['company' => '019b2f4e-0000-7000-8000-000000000001'], 'company', 'The selected company is invalid.'],
            'a company that is not an id' => [['company' => 'contoso'], 'company', 'The company field must be a valid UUID.'],
            'an empty company' => [['company' => ''], 'company', 'The company field must have a value.'],
            'a company beside platform only' => [['company' => '019b2f4e-0000-7000-8000-000000000001', 'platformOnly' => 'true'], 'company', 'The company field is prohibited when platform only is true.'],
            'an empty platform only' => [['platformOnly' => ''], 'platformOnly', 'The platform only field must have a value.'],
            'platform only not a flag' => [['platformOnly' => 'yes'], 'platformOnly', 'The selected platform only is invalid.'],
            'a malformed date range' => [['within' => '2026-12-01'], 'within', 'The within filter must be two ISO-8601 (YYYY-MM-DD) dates separated by a comma.'],
            'an empty person' => [['actor' => ''], 'actor', 'The actor field must have a value.'],
            'a person who is not staff with no company picked' => [['actor' => '019b2f4e-0000-7000-8000-000000000002'], 'actor', 'The actor filter must be all Lesily staff, one of them, or a member of the picked company.'],
            'a subject without its type' => [['subjectId' => '019b2f4e-0000-7000-8000-000000000003'], 'subject_type', 'The subject type field is required when subject id is present.'],
            'an empty subject' => [['subject_type' => 'invoice', 'subjectId' => ''], 'subjectId', 'The subject id field must have a value.'],
            'a subject that is not an id' => [['subject_type' => 'invoice', 'subjectId' => 'INV-2026-000101'], 'subjectId', 'The subject id field must be a valid UUID.'],
        ];
    }

    /**
     * @param  array<string, string>  $input
     * @return LengthAwarePaginator<int, AuditEntry>
     */
    protected function listTheAuditTrailAsStaff(array $input): LengthAwarePaginator
    {
        return app(ListAuditTrailAsAdminInteractor::class)->execute(
            ListAuditTrailAsAdminCommand::validateAndCreate($input),
            $this->platformAdmin,
            new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID),
        );
    }

    protected function assertRefusedWithoutRecord(ValidationException $validationException, string $field, string $message): void
    {
        $this->assertContains($message, $validationException->errors()[$field] ?? []);
        $this->assertDatabaseMissing('audit_trail', ['action' => 'audit_trail_viewed']);
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    public static function provideFiltersMatchingNothing(): array
    {
        return [
            'a date range before any row' => [['within' => '2026-11-01,2026-11-30'], ['within' => '2026-11-01,2026-11-30']],
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, AuditEntry>  $listedAuditEntries
     * @param  array<int, AuditEntry>  $auditEntries
     */
    protected function assertTrailOpensWith(LengthAwarePaginator $listedAuditEntries, array $auditEntries, int $total): void
    {
        $this->assertSame(
            array_values(array_map(fn (AuditEntry $auditEntry): mixed => $auditEntry->getKey(), $auditEntries)),
            array_slice($listedAuditEntries->getCollection()->map(fn (AuditEntry $auditEntry): mixed => $auditEntry->getKey())->all(), 0, count($auditEntries)),
        );
        $this->assertSame($total, $listedAuditEntries->total());
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function assertTrailViewRecorded(array $metadata, ?Company $company): void
    {
        $auditEntry = AuditEntry::query()->where('action', AuditAction::AuditTrailViewed)->sole();
        $this->assertSame(['AuditTrailViewed', AuditSubjectType::AuditTrail, null, $company?->getKey(), 'Platform admin viewed the audit trail.'], [$auditEntry->event_class, $auditEntry->subject_type, $auditEntry->subject_id, $auditEntry->company_id, $auditEntry->description]);
        $this->assertSame([$this->platformAdmin->getKey(), AuditEntry::STAFF_ROLE_CODE, $this->platformAdmin->name, 'info'], [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label, $auditEntry->severity]);
        $this->assertSame([self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID], [$auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id]);
        $this->assertEquals($metadata, $auditEntry->metadata);
    }

    /**
     * @return array{AuditEntry, AuditEntry}
     */
    protected function rowsRecordedInOneSecond(): array
    {
        $this->travelTo(now()->addDay()->startOfSecond());
        $auditEntries = [AuditEntry::factory()->platformLevel()->system()->create(), AuditEntry::factory()->platformLevel()->system()->create()];
        $this->travelBack();

        return $auditEntries;
    }

    /**
     * @return array{AuditEntry, AuditEntry, AuditEntry}
     */
    protected function rowsAroundTheRange(): array
    {
        return [
            AuditEntry::factory()->platformLevel()->system()->recordedAt(CarbonImmutable::parse('2026-11-30 23:59:59'))->create(),
            AuditEntry::factory()->platformLevel()->system()->recordedAt(CarbonImmutable::parse('2026-12-15 23:30:00'))->create(),
            AuditEntry::factory()->platformLevel()->system()->recordedAt(CarbonImmutable::parse('2026-12-16 00:00:00'))->create(),
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, AuditEntry>  $listedAuditEntries
     * @param  list<AuditEntry>  $auditEntries
     */
    protected function assertTrailLeavesOut(LengthAwarePaginator $listedAuditEntries, array $auditEntries): void
    {
        $listedIds = $listedAuditEntries->getCollection()->map(fn (AuditEntry $auditEntry): mixed => $auditEntry->getKey())->all();
        $this->assertNotEmpty($auditEntries);
        $this->assertSame([], array_values(array_intersect(array_map(fn (AuditEntry $auditEntry): mixed => $auditEntry->getKey(), $auditEntries), $listedIds)));
    }

    /**
     * @return array{AuditEntry, AuditEntry, AuditEntry}
     */
    protected function rowsOfTheAdminInBothCompanies(): array
    {
        $this->attachMember($this->otherCompany, $this->admin, Role::query()->where('code', 'admin')->sole());

        return [
            AuditEntry::factory()->forCompany($this->company)->byMember($this->admin, 'admin')->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_ITS_ADMIN_AT))->create(),
            AuditEntry::factory()->forCompany($this->otherCompany)->byMember($this->admin, 'admin')->recordedAt(CarbonImmutable::parse(self::OTHER_COMPANY_BY_ITS_MEMBER_AT))->create(),
            AuditEntry::factory()->forCompany($this->company)->byMember($this->member, 'employee')->recordedAt(CarbonImmutable::parse(self::CONTOSO_BY_STAFF_AT))->create(),
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, AuditEntry>  $listedAuditEntries
     * @param  list<array{?string, ?string}>  $expectedNames
     */
    protected function assertRowsNameTheirCompanyAndRole(LengthAwarePaginator $listedAuditEntries, array $expectedNames): void
    {
        $this->assertSame($expectedNames, array_slice($listedAuditEntries->getCollection()->map(
            fn (AuditEntry $auditEntry): array => [$auditEntry->getAttribute('company_name'), $auditEntry->getAttribute('actor_role_name')],
        )->all(), 0, count($expectedNames)));
    }

    /**
     * @return array<string, array{array<string, string>, list<string>, array<string, bool|string>}>
     */
    public static function provideFilters(): array
    {
        return [
            'platform only' => [['platformOnly' => 'true'], ['platform by the system', 'platform by the second staff member', 'platform by staff'], ['platform_only' => true]],
            'an action' => [['action' => 'member_removed'], ['contoso by its admin'], ['action' => 'member_removed']],
            'a subject type' => [['subject_type' => 'breach_incident'], ['platform by the system', 'platform by staff'], ['subject_type' => 'breach_incident']],
            'all Lesily staff' => [['actor' => 'lesily_support'], ['platform by the second staff member', 'contoso by staff', 'platform by staff'], ['actor' => 'lesily_support']],
        ];
    }
}
