<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Companies\Enums\RejectionReasonCode;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use Illuminate\Database\Events\TransactionBeginning;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class RejectOwnershipTransferCaseTest extends OwnershipTransferCasesTestCase
{
    // Sad
    #[Test]
    public function when_no_token_is_presented_then_the_reject_request_is_rejected_as_unauthenticated(): void
    {
        // Given no authenticated caller at all
        // When the reject endpoint is called as a guest
        $response = $this->rejectCase(null, (string) Str::uuid7());

        // Then the request is rejected as unauthenticated and nothing is audited beyond the ready-made company's rows
        $this->assertUnauthenticated($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_a_non_allowlisted_caller_attempts_to_reject_a_case_then_the_admin_surface_is_not_acknowledged(): void
    {
        // Given Contoso's owner and HER OWN company's open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When she calls the reject endpoint for that case
        $response = $this->rejectCase($this->owner, $ownershipTransferCase->getKey());

        // Then the admin surface is never acknowledged and nothing was rejected
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertNothingRejected($ownershipTransferCase, $this->owner->getKey());
    }

    #[Test]
    public function when_the_case_id_is_unknown_then_nothing_is_found_and_no_rejection_is_recorded(): void
    {
        // Given an allowlisted platform admin and no case at all
        // When they reject an unknown case id
        $response = $this->rejectCase($this->platformAdmin, (string) Str::uuid7());

        // Then nothing is found and nothing is audited beyond the ready-made company's rows (find-before-audit)
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_case_id_is_not_a_uuid_then_the_rejection_is_refused_as_invalid(): void
    {
        // Given an allowlisted platform admin and a case reference that is not a UUID
        // When they reject it
        $response = $this->rejectCase($this->platformAdmin, 'not-a-uuid');

        // Then the reference is refused as invalid and nothing is audited beyond the ready-made company's rows
        $this->assertValidationRejected($response, 'caseId', 'The case id field must be a valid UUID.');
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    #[DataProvider('invalidRejectionProvider')]
    public function when_the_rejection_reason_or_code_is_invalid_then_the_rejection_is_refused(array $payload, string $field, string $message): void
    {
        // Given an open case an allowlisted platform admin could otherwise reject
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When the platform admin submits the invalid rejection
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey(), $payload);

        // Then the rejection is refused on the offending field and nothing was written
        $this->assertValidationRejected($response, $field, $message);
        $this->assertNothingRejected($ownershipTransferCase, $this->company->owner_id);
    }

    #[Test]
    #[DataProvider('closedCaseProvider')]
    public function when_the_case_is_already_closed_then_the_rejection_is_refused_with_the_current_state_named(OwnershipTransferCaseOutcome $ownershipTransferCaseOutcome): void
    {
        // Given a case already closed, whichever way it ended
        $ownershipTransferCase = $this->aClosedCaseFor($this->company, $ownershipTransferCaseOutcome);

        // When the platform admin attempts to reject it
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then the refusal names the closed state and nothing was written
        $response->assertConflict();
        $response->assertJsonPath('error_code', 'STATE_GUARD_VIOLATION');
        $response->assertJsonPath('message', 'Only an open or verified ownership-transfer case can be rejected; this case is closed.');
        $this->assertCaseUnchanged($ownershipTransferCase);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        $this->assertNoOwnershipMoved($ownershipTransferCase, $this->company->owner_id);
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_whole_rejection_rolls_back(): void
    {
        // Given an open case and an audit write that will fail AFTER its row
        // is inserted (the post-insert oracle)
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When the platform admin rejects the case
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then the ONE transaction takes back the close, the reason stamp and
        // the already-inserted audit row together
        $this->assertFailedClosed($response);
        $this->assertNothingRejected($ownershipTransferCase, $this->company->owner_id);
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('contentionProvider')]
    public function when_the_rejection_hits_lock_contention_then_it_is_refused_as_a_conflict(
        array $failure,
        int $expectedStatus,
        ApiErrorCode $apiErrorCode,
    ): void {
        // Given an open case and a write inside the locked transaction that
        // dies the way the driver reports it
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw $this->syntheticQueryException($failure));

        // When the platform admin rejects the case
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then contention answers as a conflict; anything else passes through
        // (render only — the audit-veto row is the atomicity net)
        $this->assertRefusedWith($response, $expectedStatus, $apiErrorCode);
    }

    // Edge
    #[Test]
    public function when_the_reason_is_exactly_at_the_limit_then_the_rejection_succeeds(): void
    {
        // Given an open case and a reason at exactly the 1000-character bound
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $reason = str_repeat('a', 1000);

        // When the platform admin rejects with the at-limit reason
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey(), [
            'reason' => $reason,
            'reasonCode' => 'other',
        ]);

        // Then the rejection succeeds and the reason is stored verbatim
        $response->assertOk();
        $this->assertCaseClosedRejected($ownershipTransferCase, $reason, RejectionReasonCode::Other);
    }

    #[Test]
    #[DataProvider('acceptedReasonCodeProvider')]
    public function when_any_accepted_reason_code_is_cited_then_the_rejection_records_it(RejectionReasonCode $rejectionReasonCode): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When the platform admin rejects citing this row's code
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey(), [
            'reason' => 'Recorded under the cited reason code',
            'reasonCode' => $rejectionReasonCode->value,
        ]);

        // Then the rejection succeeds with the code recorded
        $response->assertOk();
        $this->assertCaseClosedRejected($ownershipTransferCase, 'Recorded under the cited reason code', $rejectionReasonCode);
    }

    #[Test]
    public function when_a_case_is_rejected_then_the_close_decides_under_the_case_row_lock(): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When the rejection runs with every statement's depth recorded
        $capture = $this->recordedQueriesDuring(function () use ($ownershipTransferCase): void {
            $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey())->assertOk();
        });

        // Then the close decision is made against the locked case row
        $this->assertCloseDecidedUnderCaseRowLock($capture);
    }

    #[Test]
    public function when_a_verified_case_is_rejected_then_no_ownership_change_is_persisted(): void
    {
        // Given a VERIFIED case naming Contoso's employee, a live member — everything an
        // execute would need is present, yet reject must move nothing
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When the platform admin rejects it citing target ineligibility
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey(), [
            'reason' => 'Target is not eligible to assume ownership',
            'reasonCode' => 'target_ineligible',
        ]);

        // Then the case closes rejected with its verification evidence
        // preserved, the rejection is audited, and ownership never moved
        $response->assertOk();
        $this->assertCaseClosedRejected($ownershipTransferCase, 'Target is not eligible to assume ownership', RejectionReasonCode::TargetIneligible);
        $this->assertRejectionAudited($ownershipTransferCase, $response);
        $this->assertNoOwnershipMoved($ownershipTransferCase, $this->company->owner_id);
    }

    // Happy
    #[Test]
    public function when_an_open_case_is_rejected_then_it_closes_with_the_reason_on_the_record(): void
    {
        // Given Contoso's open case, its owner holding her owner pivot
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When the platform admin rejects it for failed identity evidence
        $response = $this->rejectCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then the case closes rejected with the reason verbatim on the
        // record, exactly one audit row names the platform admin, no domain event
        // beyond the ready-made company's exists, the owner keeps her seat AND her pivot, and the wire carries the code
        $this->assertCaseClosedRejected($ownershipTransferCase, 'Requester could not evidence the claimed relationship', RejectionReasonCode::IdentityFailed);
        $this->assertRejectionAudited($ownershipTransferCase, $response);
        $this->assertNoOwnershipMoved($ownershipTransferCase, $this->owner->getKey());
        $companyUser = CompanyUser::query()
            ->where('company_id', $ownershipTransferCase->company_id)
            ->where('user_id', $this->owner->getKey())
            ->sole();
        $this->assertSame($this->seededRole('owner')->getKey(), $companyUser->role_id);
        $this->assertRejectedCaseOnTheWire($response, $ownershipTransferCase);
    }

    /**
     * Call the REAL admin reject endpoint (UC-1-128) as $actor, or as a guest
     * when null. The default payload is a valid rejection; rows override or
     * strip keys. Deliberately NO X-Company-Context — the /api/v1/admin/*
     * family is cross-tenant by design (cd-foundation-http §3).
     */
    protected function rejectCase(?User $actor, string $caseId, array $payload = [
        'reason' => 'Requester could not evidence the claimed relationship',
        'reasonCode' => 'identity_failed',
    ]): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->patchJson("/api/v1/admin/ownership-transfer-cases/{$caseId}/reject", $payload);
    }

    /**
     * Nothing was rejected — the case row is exactly as arranged with its
     * rejection columns still empty, no domain event and no audit row exist
     * beyond the ready-made company's, the company's owner column still names $ownerUserId, and
     * nobody else holds an owner-role pivot (a rejection must never move
     * ownership on ANY path — the UC's Minimal Guarantee).
     */
    protected function assertNothingRejected(OwnershipTransferCase $ownershipTransferCase, string $ownerUserId): void
    {
        $this->assertCaseUnchanged($ownershipTransferCase);

        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertNull($freshOwnershipTransferCase->rejection_reason);
        $this->assertNull($freshOwnershipTransferCase->rejection_reason_code);

        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);

        $this->assertNoOwnershipMoved($ownershipTransferCase, $ownerUserId);
    }

    /**
     * No ownership change was persisted: the event store holds only the
     * ready-made company's events on ANY stream (the plain-write invariant —
     * the case fixtures record none), the owner column still names $ownerUserId,
     * nobody else holds an owner-role pivot, and no membership pivot of the
     * company was soft-deleted by the rejection.
     */
    protected function assertNoOwnershipMoved(OwnershipTransferCase $ownershipTransferCase, string $ownerUserId): void
    {
        $this->assertSame(self::READY_MADE_EVENTS, LesilyStoredEvent::query()->count());

        $this->assertSame($ownerUserId, Company::query()->whereKey($ownershipTransferCase->company_id)->sole()->owner_id);

        $this->assertSame(0, CompanyUser::query()
            ->where('company_id', $ownershipTransferCase->company_id)
            ->where('role_id', $this->seededRole('owner')->getKey())
            ->where('user_id', '!=', $ownerUserId)
            ->withTrashed()
            ->count());

        $this->assertSame(0, CompanyUser::query()
            ->where('company_id', $ownershipTransferCase->company_id)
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
     * The case closed rejected: outcome + the reason stored verbatim beside
     * its code (the enum cast round-trips), the verification evidence
     * preserved exactly as arranged, and the executed columns untouched.
     */
    protected function assertCaseClosedRejected(OwnershipTransferCase $ownershipTransferCase, string $reason, RejectionReasonCode $rejectionReasonCode): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);

        $this->assertSame('closed', $freshOwnershipTransferCase->status->value);
        $this->assertSame('rejected', $freshOwnershipTransferCase->closed_outcome?->value);
        $this->assertSame($reason, $freshOwnershipTransferCase->rejection_reason);
        $this->assertSame($rejectionReasonCode, $freshOwnershipTransferCase->rejection_reason_code);
        $this->assertSame($ownershipTransferCase->verified_at?->toDateTimeString(), $freshOwnershipTransferCase->verified_at?->toDateTimeString());
        $this->assertSame($ownershipTransferCase->verified_by, $freshOwnershipTransferCase->verified_by);
        $this->assertNull($freshOwnershipTransferCase->executed_at);
        $this->assertNull($freshOwnershipTransferCase->executed_by);
    }

    /**
     * Every accepted reason code, derived from the enum itself — a future
     * case joins the matrix without this provider changing.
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

    /**
     * Record every SQL statement run during $act with the transaction depth
     * it ran at, plus how many TOP-LEVEL transactions began during the act (DB::listen
     * + per-statement DB::transactionLevel() — the T2 oracle idiom: SQL text
     * alone cannot see transaction boundaries, and RefreshDatabase's ambient
     * wrapper supplies the depth baseline).
     *
     * @return array{ambient: int, queries: list<array{sql: string, depth: int}>, transactions: int}
     */
    protected function recordedQueriesDuring(callable $act): array
    {
        $ambient = DB::transactionLevel();
        $queries = [];
        $transactionsBegun = 0;

        DB::listen(function ($query) use (&$queries): void {
            $queries[] = [
                'sql' => strtolower($query->sql),
                'depth' => DB::transactionLevel(),
            ];
        });
        // Top-level begins only (level exactly one above ambient at event
        // time) — the MembershipsTestCase semantics: interior savepoints are
        // not a second transaction.
        Event::listen(TransactionBeginning::class, function () use (&$transactionsBegun, $ambient): void {
            if (DB::transactionLevel() === $ambient + 1) {
                $transactionsBegun++;
            }
        });

        $act();

        return ['ambient' => $ambient, 'queries' => $queries, 'transactions' => $transactionsBegun];
    }

    /**
     * The close decision was made under the case-row lock, inside ONE
     * transaction: the FIRST read of ownership_transfer_cases is the locked
     * one (no unlocked pre-read may feed the guard), it runs at depth above
     * ambient, the closing update follows it at depth above ambient, and
     * exactly one transaction spans the whole act — a lock released before
     * the write, or a stale unlocked snapshot, fails here.
     */
    protected function assertCloseDecidedUnderCaseRowLock(array $capture): void
    {
        $lockIndex = null;
        $updateIndex = null;

        foreach ($capture['queries'] as $index => $query) {
            $readsCases = str_starts_with($query['sql'], 'select')
                && str_contains($query['sql'], 'from `ownership_transfer_cases`');

            if ($lockIndex === null && $readsCases) {
                $this->assertStringContainsString('for update', $query['sql'], 'The FIRST read of ownership_transfer_cases must be the locked one.');
                $this->assertGreaterThan($capture['ambient'], $query['depth']);
                $lockIndex = $index;
            }

            if ($updateIndex === null && str_starts_with($query['sql'], 'update `ownership_transfer_cases`')) {
                $this->assertGreaterThan($capture['ambient'], $query['depth']);
                $updateIndex = $index;
            }
        }

        $this->assertNotNull($lockIndex, 'No locked read of ownership_transfer_cases was recorded.');
        $this->assertNotNull($updateIndex, 'No closing update of ownership_transfer_cases was recorded.');
        $this->assertGreaterThan($lockIndex, $updateIndex);
        $this->assertSame(1, $capture['transactions'], 'Expected exactly ONE top-level transaction to span the whole rejection.');
    }

    /**
     * Exactly one audit row evidences the rejection, in the cd-audit-trail
     * shape: action case_rejected on the case subject, stored_event_id NULL
     * (the rejection records no domain event — nothing about the company changed), actor
     * trio pinned, and the request-context columns IDENTITY-pinned.
     */
    protected function assertRejectionAudited(OwnershipTransferCase $ownershipTransferCase, TestResponse $response): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'event_class' => 'OwnershipTransferCaseRejected',
            'subject_type' => 'ownership_transfer_case',
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => 'case_rejected',
            'description' => 'Platform admin rejected an ownership-transfer case.',
            'company_id' => $ownershipTransferCase->company_id,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'stored_event_id' => null,
            'metadata' => null,
            'severity' => 'info',
            'ip_address' => '127.0.0.1',
        ]);

        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $auditEntry = AuditEntry::query()->where('request_id', $correlationId)->sole();
        $this->assertSame('Symfony', $auditEntry->user_agent);
    }

    /**
     * The rejected case on the wire — 200 with the FULL admin contract locked
     * byte-for-byte (12 keys as of T8: + rejection_reason_code; the prose
     * rejection_reason stays OFF the wire, notes/artefacts/event-id parity).
     */
    protected function assertRejectedCaseOnTheWire(TestResponse $response, OwnershipTransferCase $ownershipTransferCase): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);

        $response->assertOk();
        $response->assertExactJson(['data' => [
            'id' => $freshOwnershipTransferCase->getKey(),
            'company_id' => $freshOwnershipTransferCase->company_id,
            'status' => 'closed',
            'closed_outcome' => 'rejected',
            'rejection_reason_code' => 'identity_failed',
            'new_owner_user_id' => $freshOwnershipTransferCase->new_owner_user_id,
            'requested_context' => $freshOwnershipTransferCase->requested_context,
            'verified_at' => null,
            'verified_by' => null,
            'executed_at' => null,
            'executed_by' => null,
            'created_at' => $freshOwnershipTransferCase->created_at->toISOString(),
        ]]);
    }
}
