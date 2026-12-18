<?php

namespace Tests\Feature\Foundation\AuditTrail\StaffConsole;

use RuntimeException;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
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
            'platform only not a flag' => [['platformOnly' => 'yes'], 'platformOnly', 'The selected platform only is invalid.'],
            'a malformed date range' => [['within' => '2026-12-01'], 'within', 'The within filter must be two ISO-8601 (YYYY-MM-DD) dates separated by a comma.'],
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
            'a person with no rows' => [['actor' => '019b2f4e-0000-7000-8000-000000000002'], ['actor' => '019b2f4e-0000-7000-8000-000000000002']],
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, AuditEntry>  $listedAuditEntries
     * @param  list<AuditEntry>  $auditEntries
     */
    protected function assertTrailOpensWith(LengthAwarePaginator $listedAuditEntries, array $auditEntries, int $total): void
    {
        $this->assertSame(
            array_map(fn (AuditEntry $auditEntry): mixed => $auditEntry->getKey(), $auditEntries),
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
     * @param  LengthAwarePaginator<int, AuditEntry>  $listedAuditEntries
     * @param  list<array{?string, ?string}>  $expectedNames
     */
    protected function assertRowsNameTheirCompanyAndRole(LengthAwarePaginator $listedAuditEntries, array $expectedNames): void
    {
        $this->assertSame($expectedNames, array_slice($listedAuditEntries->getCollection()->map(
            fn (AuditEntry $auditEntry): array => [$auditEntry->getAttribute('company_name'), $auditEntry->getAttribute('actor_role_name')],
        )->all(), 0, count($expectedNames)));
    }
}
