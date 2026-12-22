<?php

namespace Tests\Feature\PlatformAdmin;

use PDOException;
use App\Models\User;
use RuntimeException;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use Illuminate\Database\QueryException;
use App\Companies\Enums\RejectionReasonCode;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\UseCases\Commands\RejectOwnershipTransferCaseCommand;
use App\Companies\Exceptions\OwnershipTransferCaseAlreadyClosedException;
use App\Companies\UseCases\Interactors\RejectOwnershipTransferCaseInteractor;

class RejectOwnershipTransferCaseTest extends OwnershipTransferCasesTestCase
{
    protected const array FAILED_IDENTITY = [
        'reason' => 'Requester could not evidence the claimed relationship',
        'reasonCode' => 'identity_failed',
    ];

    // Sad
    #[Test]
    public function when_the_case_is_unknown_then_it_is_refused_and_no_rejection_is_recorded(): void
    {
        // Given an open case that is not the one asked for
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        try {
            // When staff turn down an id no case has
            $this->rejectCase('0198f0a1-0000-7000-8000-000000000000');
            $this->fail('An unknown case was turned down.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then no case is found and nothing is written
            $this->assertRefusedAsUnknownCase($modelNotFoundException);
            $this->assertNothingRejected($ownershipTransferCase);
        }
    }

    #[Test]
    public function when_the_case_id_is_not_a_uuid_then_the_rejection_is_refused_as_invalid(): void
    {
        // Given a case reference that is not a UUID
        $caseId = 'not-a-uuid';

        try {
            // When staff turn it down
            $this->rejectCase($caseId);
            $this->fail('The case was turned down.');
        } catch (ValidationException $validationException) {
            // Then the reference is refused and nothing is audited
            $this->assertFieldRefused($validationException, 'caseId', 'The case id field must be a valid UUID.');
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    #[Test]
    #[DataProvider('invalidRejectionProvider')]
    public function when_the_rejection_reason_or_code_is_invalid_then_the_rejection_is_refused(array $payload, string $field, string $message): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        try {
            // When staff turn it down with this row's defect
            $this->rejectCase($ownershipTransferCase->getKey(), $payload);
            $this->fail('The case was turned down.');
        } catch (ValidationException $validationException) {
            // Then it is refused on the offending field and nothing is written
            $this->assertFieldRefused($validationException, $field, $message);
            $this->assertNothingRejected($ownershipTransferCase);
        }
    }

    #[Test]
    #[DataProvider('closedCaseProvider')]
    public function when_the_case_is_already_closed_then_the_rejection_is_refused_with_the_current_state_named(OwnershipTransferCaseOutcome $ownershipTransferCaseOutcome): void
    {
        // Given a case already closed, whichever way it ended
        $ownershipTransferCase = $this->aClosedCaseFor($this->company, $ownershipTransferCaseOutcome);

        try {
            // When staff turn it down
            $this->rejectCase($ownershipTransferCase->getKey());
            $this->fail('The case was turned down.');
        } catch (OwnershipTransferCaseAlreadyClosedException $ownershipTransferCaseAlreadyClosedException) {
            // Then the refusal names the closed state and nothing is written
            $this->assertSame('Only an open or verified ownership-transfer case can be rejected; this case is closed.', $ownershipTransferCaseAlreadyClosedException->getMessage());
            $this->assertNothingRejected($ownershipTransferCase);
        }
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('provideLockFights')]
    public function when_the_rejection_hits_lock_contention_then_it_is_refused_as_a_conflict(array $failure): void
    {
        // Given an open case, and a write inside the transaction that dies as the driver reports a lost lock
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw $this->syntheticQueryException($failure));

        try {
            // When staff turn it down
            $this->rejectCase($ownershipTransferCase->getKey());
            $this->fail('The case was turned down.');
        } catch (OwnershipTransferContentionException|PDOException $refusal) {
            // Then it is refused as a lost lock fight that keeps its cause
            $this->assertLostToALockFight($refusal, $failure);
        }
    }

    #[Test]
    public function when_another_database_failure_hits_the_rejection_then_it_is_passed_on_unchanged(): void
    {
        // Given an open case, and a write inside the transaction that dies on a duplicate key
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $queryException = $this->aDuplicateKeyFailure();
        AuditEntry::created(fn () => throw $queryException);

        try {
            // When staff turn it down
            $this->rejectCase($ownershipTransferCase->getKey());
            $this->fail('The case was turned down.');
        } catch (OwnershipTransferContentionException|QueryException $refusal) {
            // Then the very same failure comes out
            $this->assertSame($queryException, $refusal);
        }
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_whole_rejection_rolls_back(): void
    {
        // Given an open case, and an audit write that fails after its row is inserted
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff turn it down
            $this->rejectCase($ownershipTransferCase->getKey());
            $this->fail('The case was turned down.');
        } catch (RuntimeException $runtimeException) {
            // Then the close, the reason and the audit row are all rolled back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertNothingRejected($ownershipTransferCase);
        }
    }

    // Edge
    #[Test]
    public function when_the_reason_is_exactly_at_the_limit_then_the_rejection_succeeds(): void
    {
        // Given an open case, and a reason of exactly 1,000 characters
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $reason = str_repeat('a', 1000);

        // When staff turn it down with that reason
        $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->rejectCase($ownershipTransferCase->getKey(), ['reason' => $reason, 'reasonCode' => 'other']));

        // Then the case closes with the reason word for word
        $this->assertCaseClosedRejected($ownershipTransferCase, $reason, RejectionReasonCode::Other);
    }

    #[Test]
    #[DataProvider('acceptedReasonCodeProvider')]
    public function when_any_accepted_reason_code_is_cited_then_the_rejection_records_it(RejectionReasonCode $rejectionReasonCode): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff turn it down citing this row's code
        $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->rejectCase($ownershipTransferCase->getKey(), [
            'reason' => 'Recorded under the cited reason code',
            'reasonCode' => $rejectionReasonCode->value,
        ]));

        // Then the case closes with that code
        $this->assertCaseClosedRejected($ownershipTransferCase, 'Recorded under the cited reason code', $rejectionReasonCode);
    }

    #[Test]
    public function when_a_case_is_rejected_then_the_close_decides_under_the_case_row_lock(): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff turn it down with every statement recorded
        $capture = $this->recordedQueriesDuring(fn (): OwnershipTransferCase => $this->rejectCase($ownershipTransferCase->getKey()));

        // Then the case row is read under its lock before it is changed
        $this->assertCaseDecidedUnderItsRowLock($capture);
    }

    #[Test]
    public function when_a_verified_case_is_rejected_then_no_ownership_change_is_persisted(): void
    {
        // Given a verified case naming Contoso's member, with everything a transfer would need
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When staff turn it down because the member is not eligible
        $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->rejectCase($ownershipTransferCase->getKey(), [
            'reason' => 'Target is not eligible to assume ownership',
            'reasonCode' => 'target_ineligible',
        ]));

        // Then the case closes with its verification kept, the rejection is recorded, and ownership stays
        $this->assertCaseClosedRejected($ownershipTransferCase, 'Target is not eligible to assume ownership', RejectionReasonCode::TargetIneligible);
        $this->assertRejectionAudited($ownershipTransferCase);
        $this->assertNoOwnershipMoved($this->owner);
    }

    #[Test]
    public function when_another_open_case_stands_beside_then_only_the_named_case_closes(): void
    {
        // Given two open cases of Contoso's
        $otherOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff turn down the second
        $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->rejectCase($ownershipTransferCase->getKey()));

        // Then the second closes and the first is as it was
        $this->assertCaseClosedRejected($ownershipTransferCase, self::FAILED_IDENTITY['reason'], RejectionReasonCode::IdentityFailed);
        $this->assertCaseUnchanged($otherOwnershipTransferCase);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_rejection_keeps_them_cut_to_size(): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff turn it down from a browser whose name and request id are 300 characters each
        $this->rejectCase($ownershipTransferCase->getKey(), requestOrigin: $this->oversizedStaffOrigin());

        // Then the rejection is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::CaseRejected);
    }

    // Happy
    #[Test]
    public function when_an_open_case_is_rejected_then_it_closes_with_the_reason_on_the_record(): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff turn it down for failed identity evidence
        $this->rejectCase($ownershipTransferCase->getKey());

        // Then the case closes with the reason word for word, the rejection is recorded, and the owner keeps Contoso and their role
        $this->assertCaseClosedRejected($ownershipTransferCase, self::FAILED_IDENTITY['reason'], RejectionReasonCode::IdentityFailed);
        $this->assertRejectionAudited($ownershipTransferCase);
        $this->assertNoOwnershipMoved($this->owner);
    }

    protected function rejectCase(string $caseId, array $payload = self::FAILED_IDENTITY, ?RequestOrigin $requestOrigin = null): OwnershipTransferCase
    {
        return app(RejectOwnershipTransferCaseInteractor::class)->execute(
            RejectOwnershipTransferCaseCommand::validateAndCreate([...$payload, 'caseId' => $caseId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    /**
     * The case is as it was arranged, its reason columns too, no audit row was
     * written, and Contoso's ownership stayed.
     */
    protected function assertNothingRejected(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertCaseUnchanged($ownershipTransferCase);

        $this->assertDatabaseHas('ownership_transfer_cases', [
            'id' => $ownershipTransferCase->getKey(),
            'rejection_reason' => $ownershipTransferCase->rejection_reason,
            'rejection_reason_code' => $ownershipTransferCase->rejection_reason_code?->value,
        ]);

        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);

        $this->assertNoOwnershipMoved($this->owner);
    }

    /**
     * No event joined the store, $owner still owns Contoso and alone holds the
     * owner role, and nobody's membership was removed.
     */
    protected function assertNoOwnershipMoved(User $owner): void
    {
        $this->assertSame(self::READY_MADE_EVENTS, LesilyStoredEvent::query()->count());

        $this->assertSame($owner->getKey(), Company::query()->whereKey($this->company->getKey())->sole()->owner_id);

        $this->assertSame([$owner->getKey()], CompanyUser::query()
            ->where('company_id', $this->company->getKey())
            ->where('role_id', $this->seededRole('owner')->getKey())
            ->withTrashed()
            ->pluck('user_id')
            ->all());

        $this->assertSame(0, CompanyUser::query()
            ->where('company_id', $this->company->getKey())
            ->onlyTrashed()
            ->count());
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function invalidRejectionProvider(): array
    {
        return [
            'missing reason' => [['reasonCode' => 'identity_failed'], 'reason', 'The reason field is required.'],
            'empty reason' => [['reason' => '', 'reasonCode' => 'identity_failed'], 'reason', 'The reason field is required.'],
            'whitespace-only reason' => [['reason' => '   ', 'reasonCode' => 'identity_failed'], 'reason', 'The reason field is required.'],
            'overlong reason' => [['reason' => str_repeat('a', 1001), 'reasonCode' => 'identity_failed'], 'reason', 'The reason field must not be greater than 1000 characters.'],
            'missing reason code' => [['reason' => 'Requester could not evidence the claimed relationship'], 'reasonCode', 'The reason code field is required.'],
            'unknown reason code' => [['reason' => 'Requester could not evidence the claimed relationship', 'reasonCode' => 'because'], 'reasonCode', 'The selected reason code is invalid.'],
        ];
    }

    /**
     * @return array<string, array{OwnershipTransferCaseOutcome}>
     */
    public static function closedCaseProvider(): array
    {
        return [
            'closed executed' => [OwnershipTransferCaseOutcome::Executed],
            'closed rejected' => [OwnershipTransferCaseOutcome::Rejected],
        ];
    }

    /**
     * The case is closed as rejected with its reason word for word and its
     * code, who verified it and when left as they were, and nothing executed.
     */
    protected function assertCaseClosedRejected(OwnershipTransferCase $ownershipTransferCase, string $reason, RejectionReasonCode $rejectionReasonCode): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);

        $this->assertSame(['closed', 'rejected'], [$freshOwnershipTransferCase->status->value, $freshOwnershipTransferCase->closed_outcome?->value]);
        $this->assertSame([$reason, $rejectionReasonCode], [$freshOwnershipTransferCase->rejection_reason, $freshOwnershipTransferCase->rejection_reason_code]);
        $this->assertSame([$ownershipTransferCase->verified_by, $ownershipTransferCase->verified_at?->toDateTimeString()], [$freshOwnershipTransferCase->verified_by, $freshOwnershipTransferCase->verified_at?->toDateTimeString()]);
        $this->assertSame([null, null], [$freshOwnershipTransferCase->executed_at, $freshOwnershipTransferCase->executed_by]);
    }

    /**
     * Every accepted code, read off the enum, so a new case joins by itself.
     *
     * @return array<string, array{RejectionReasonCode}>
     */
    public static function acceptedReasonCodeProvider(): array
    {
        $rows = [];
        foreach (RejectionReasonCode::cases() as $rejectionReasonCode) {
            $rows[$rejectionReasonCode->value] = [$rejectionReasonCode];
        }

        return $rows;
    }

    protected function assertRejectionAudited(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertCaseActionAudited($ownershipTransferCase, $this->staffOrigin(), [
            'event_class' => 'OwnershipTransferCaseRejected',
            'action' => 'case_rejected',
            'description' => 'Platform admin rejected an ownership-transfer case.',
            'stored_event_id' => null,
            'severity' => 'critical',
        ]);
    }
}
