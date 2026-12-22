<?php

namespace Tests\Feature\PlatformAdmin;

use RuntimeException;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Enums\RejectionReasonCode;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseAsAdminCommand;
use App\Companies\UseCases\Interactors\ReviewOwnershipTransferCaseAsAdminInteractor;

class ReviewOwnershipTransferCaseAsAdminTest extends OwnershipTransferCasesTestCase
{
    // Sad
    #[Test]
    #[DataProvider('provideUnknownCaseIds')]
    public function when_the_case_is_unknown_then_it_is_refused_and_no_read_is_recorded(string $unknownCaseId): void
    {
        // Given a case that is not the one asked for
        $this->anOpenCaseFor($this->company);

        try {
            // When staff review an id no case has
            $this->reviewCase($unknownCaseId);
            $this->fail('An unknown case was reviewed.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then no case is found and no read is recorded
            $this->assertRefusedAsUnknownCase($modelNotFoundException);
        }
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_case_read_is_refused_and_nothing_is_recorded(): void
    {
        // Given a case, and an audit write that fails after its row is inserted
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff review the case
            $this->reviewCase($ownershipTransferCase->getKey());
            $this->fail('The read was not refused.');
        } catch (RuntimeException $runtimeException) {
            // Then the read is refused and the inserted row is rolled back with it
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    // Edge
    #[Test]
    public function when_staff_review_a_closed_case_then_its_outcome_is_returned(): void
    {
        // Given a case that was turned down
        $ownershipTransferCase = $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected);

        // When staff review it
        $reviewedOwnershipTransferCase = $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->reviewCase($ownershipTransferCase->getKey()));

        // Then it comes back closed with its outcome, and the read is recorded
        $this->assertReturnedAsTurnedDown($reviewedOwnershipTransferCase);
        $this->assertCaseReadAudited($ownershipTransferCase, $this->staffOrigin());
    }

    #[Test]
    public function when_cases_exist_in_two_companies_then_the_one_asked_for_is_returned_and_recorded_against_its_company(): void
    {
        // Given Contoso's case, and then a case of another company
        $this->anOpenCaseFor($this->company);
        $otherOwnershipTransferCase = $this->anOpenCaseFor(Company::factory()->create());

        // When staff review the other company's case
        $reviewedOwnershipTransferCase = $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->reviewCase($otherOwnershipTransferCase->getKey()));

        // Then that case comes back, and the read is recorded against its company
        $this->assertTrue($reviewedOwnershipTransferCase->is($otherOwnershipTransferCase));
        $this->assertCaseReadAudited($otherOwnershipTransferCase, $this->staffOrigin());
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_case_read_keeps_them_cut_to_size(): void
    {
        // Given a case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff review it from a browser whose name and request id are 300 characters each
        $this->reviewCase($ownershipTransferCase->getKey(), $this->oversizedStaffOrigin());

        // Then the read is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::CaseViewed);
    }

    // Happy
    #[Test]
    public function when_staff_review_a_case_then_it_is_returned_and_the_read_is_recorded(): void
    {
        // Given a verified case naming Contoso's member
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When staff review it
        $reviewedOwnershipTransferCase = $this->reviewCase($ownershipTransferCase->getKey());

        // Then the case is returned, the read is recorded against it, and the case is untouched
        $this->assertTrue($reviewedOwnershipTransferCase->is($ownershipTransferCase));
        $this->assertCaseReadAudited($ownershipTransferCase, $this->staffOrigin());
        $this->assertCaseUnchanged($ownershipTransferCase);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnknownCaseIds(): array
    {
        return [
            'an id no case has' => ['0198f0a1-0000-7000-8000-000000000000'],
            'malformed text' => ['not-a-uuid'],
            'a number' => ['12345'],
        ];
    }

    protected function reviewCase(string $caseId, ?RequestOrigin $requestOrigin = null): OwnershipTransferCase
    {
        return app(ReviewOwnershipTransferCaseAsAdminInteractor::class)->execute(
            ReviewOwnershipTransferCaseAsAdminCommand::validateAndCreate(['case' => $caseId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function assertReturnedAsTurnedDown(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertSame(OwnershipTransferCaseStatus::Closed, $ownershipTransferCase->status);
        $this->assertSame(OwnershipTransferCaseOutcome::Rejected, $ownershipTransferCase->closed_outcome);
        $this->assertSame(RejectionReasonCode::IdentityFailed, $ownershipTransferCase->rejection_reason_code);
    }
}
