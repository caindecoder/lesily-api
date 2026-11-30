<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Consent\Events\ConsentRecorded;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\Events\CompanyOwnershipVerificationRecorded;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class VerifyOwnershipTransferCaseTest extends OwnershipTransferCasesTestCase
{
    protected string $notes = 'Death certificate matched the registered Owner';

    /**
     * @var array{type: string, reference: string, capturedAt: string}
     */
    protected array $artefact = [
        'type' => 'id_document',
        'reference' => 'NIC 199012345678 sighted via notarised copy',
        'capturedAt' => '2026-08-09T10:30:00Z',
    ];

    // Sad
    #[Test]
    public function when_no_token_is_presented_then_the_verify_request_is_rejected_as_unauthenticated(): void
    {
        // Given no authenticated caller at all
        // When the verify endpoint is called as a guest
        $response = $this->verifyCase(null, (string) Str::uuid7());

        // Then the request is rejected as unauthenticated and nothing is audited beyond the ready-made company's rows
        $this->assertUnauthenticated($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_a_non_allowlisted_caller_attempts_to_verify_a_case_then_the_admin_surface_is_not_acknowledged(): void
    {
        // Given Contoso's owner and an open case for HER OWN company
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When she calls the verify endpoint for her company's case
        $response = $this->verifyCase($this->owner, $ownershipTransferCase->getKey());

        // Then the admin surface is never acknowledged and nothing is written
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertNothingVerified($ownershipTransferCase);
    }

    #[Test]
    public function when_the_case_id_is_unknown_then_nothing_is_found_and_no_verification_is_recorded(): void
    {
        // Given an allowlisted platform admin and no case at all
        $newOwner = User::factory()->create();

        // When they verify an id that names no case
        $response = $this->verifyCase(
            $this->platformAdmin,
            (string) Str::uuid7(),
            $this->aValidVerificationPayload($newOwner),
        );

        // Then nothing is found and no verification evidence is written
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_case_id_is_not_a_uuid_then_verification_is_refused_as_invalid(): void
    {
        // Given an allowlisted platform admin, a case reference that is not a UUID, and an otherwise valid payload
        $newOwner = User::factory()->create();

        // When they verify it
        $response = $this->verifyCase($this->platformAdmin, 'not-a-uuid', $this->aValidVerificationPayload($newOwner));

        // Then the reference is refused as invalid and nothing is audited beyond the ready-made company's rows
        $this->assertValidationRejected($response, 'caseId', 'The case id field must be a valid UUID.');
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    #[DataProvider('invalidVerificationPayloadProvider')]
    public function when_the_verification_payload_is_invalid_then_the_verification_is_refused(array $overrides, string $field, string $message): void
    {
        // Given an open case and a payload carrying this row's defect
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $newOwner = User::factory()->create();

        // When the platform admin submits the verification
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($newOwner, $overrides),
        );

        // Then the verification is refused naming the offending field and nothing is written
        $this->assertValidationRejected($response, $field, $message);
        $this->assertNothingVerified($ownershipTransferCase);
    }

    #[Test]
    #[DataProvider('nonOpenCaseProvider')]
    public function when_the_case_is_not_open_then_the_verification_is_refused_with_the_current_state_named(string $fixture, string $stateName): void
    {
        // Given a case that is no longer open and a live member of its company
        $ownershipTransferCase = match ($fixture) {
            'verified' => $this->aVerifiedCaseFor($this->company),
            'closedExecuted' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Executed),
            'closedRejected' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected),
            default => $this->fail('Unknown case fixture token: '.$fixture),
        };

        // When the platform admin attempts to verify it
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($this->member),
        );

        // Then the refusal names the case's current state and nothing new is recorded
        $response->assertConflict();
        $response->assertJsonPath('error_code', 'STATE_GUARD_VIOLATION');
        $response->assertJsonPath('message', 'Only an open ownership-transfer case can be verified; this case is '.$stateName.'.');
        $this->assertNothingVerified($ownershipTransferCase);
    }

    #[Test]
    public function when_a_non_open_case_names_a_non_member_then_the_refusal_names_the_case_state(): void
    {
        // Given a VERIFIED case and a target who is no member of its company
        // — both guards would fire; the case state is the real reason
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company);
        $newOwner = $this->aCompanyMember(Company::factory()->create(), 'employee');

        // When the platform admin attempts to verify it naming the non-member
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($newOwner),
        );

        // Then the refusal is the state guard's, not the target guard's
        $response->assertConflict();
        $response->assertJsonPath('error_code', 'STATE_GUARD_VIOLATION');
        $this->assertNothingVerified($ownershipTransferCase);
    }

    #[Test]
    public function when_the_named_incoming_owner_holds_only_a_removed_membership_then_the_verification_is_refused(): void
    {
        // Given an open case and a user whose membership in the case's
        // company was removed — an active member means a live pivot
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->softDeleteMembership($this->company, $this->member);

        // When the platform admin verifies naming them as the incoming owner
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($this->member),
        );

        // Then the verification is refused on the target and nothing is written
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'TARGET_NOT_MEMBER');
        $this->assertNothingVerified($ownershipTransferCase);
    }

    #[Test]
    public function when_the_named_incoming_owner_is_not_an_active_member_then_the_verification_is_refused(): void
    {
        // Given an open case for Contoso and a live member of a DIFFERENT
        // company — membership elsewhere must not satisfy the case's company
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $newOwner = $this->aCompanyMember(Company::factory()->create(), 'employee');

        // When the platform admin verifies naming them as the incoming owner
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($newOwner),
        );

        // Then the verification is refused on the target and nothing is written
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'TARGET_NOT_MEMBER');
        $this->assertNothingVerified($ownershipTransferCase);
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('contentionProvider')]
    public function when_the_verification_hits_lock_contention_then_it_is_refused_as_a_conflict(
        array $failure,
        int $expectedStatus,
        ApiErrorCode $apiErrorCode,
    ): void {
        // Given an open case, a live member, and a write inside the locked
        // transaction that dies the way the driver reports it
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw $this->syntheticQueryException($failure));

        // When the platform admin verifies the case
        $response = $this->verifyCase($this->platformAdmin, $ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));

        // Then contention answers as a conflict; anything else passes
        // through (render only — a synthetic deadlock cannot model MySQL's
        // server-side rollback; the audit-veto row is the atomicity net)
        $this->assertRefusedWith($response, $expectedStatus, $apiErrorCode);
    }

    #[Test]
    public function when_the_verification_loses_contention_then_the_cause_and_family_message_survive(): void
    {
        // Given an open case, a live member, and a lock-wait death inside
        // the locked transaction
        Exceptions::fake();
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw $this->syntheticQueryException(
            ['sqlstate' => 'HY000', 'code' => 1205, 'message' => 'SQLSTATE[HY000]: General error: 1205'],
        ));

        // When the platform admin verifies the case
        $response = $this->verifyCase($this->platformAdmin, $ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));

        // Then the conflict speaks with THIS family's voice and the driver
        // cause rides the reported exception into the log chain
        $response->assertConflict();
        $response->assertJsonPath('message', 'The transfer lost to a concurrent change. Please retry.');
        Exceptions::assertReported(
            fn (OwnershipTransferContentionException $ownershipTransferContentionException): bool => $ownershipTransferContentionException->getPrevious() instanceof QueryException
        );
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_whole_verification_rolls_back(): void
    {
        // Given an open case, a live member, and an audit write that fails
        // AFTER its row is inserted — only the transaction can take it back
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When the platform admin verifies the case
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($this->member),
        );

        // Then the whole verification rolls back — no event, no stamp, no evidence
        $this->assertFailedClosed($response);
        $this->assertNothingVerified($ownershipTransferCase);
    }

    // Edge
    #[Test]
    public function when_a_verification_is_recorded_then_the_prose_notes_never_reach_the_event_or_the_audit_row(): void
    {
        // Given an open case, a live member, and an artefact entry smuggling
        // an extra prose key alongside the closed metadata shape
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When the platform admin verifies with notes and the smuggling entry
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($this->member, [
                'artefacts' => [[...$this->artefact, 'note' => 'smuggled prose that must not survive']],
            ]),
        );

        // Then the notes are readable only on the case row
        $response->assertOk();
        $this->assertNotesStayOnTheRowOnly($ownershipTransferCase, $response);
    }

    #[Test]
    public function when_a_second_case_for_the_same_company_is_verified_then_its_record_cites_its_own_event(): void
    {
        // Given Contoso with case A already verified through this very
        // endpoint, and a second open case B for the same company
        $firstOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $secondOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->verifyCase($this->platformAdmin, $firstOwnershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member))->assertOk();

        // When the platform admin verifies case B
        $response = $this->verifyCase(
            $this->platformAdmin,
            $secondOwnershipTransferCase->getKey(),
            $this->aValidVerificationPayload($this->member),
        );

        // Then B's stamp and B's audit row cite B's OWN event, never A's
        $response->assertOk();
        $ownEloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $this->company->getKey())
            ->where('event_properties->caseId', $secondOwnershipTransferCase->getKey())
            ->sole();
        $this->assertSame((int) $ownEloquentStoredEvent->getKey(), $secondOwnershipTransferCase->fresh()?->verification_event_id);
        $this->assertSame((int) $ownEloquentStoredEvent->getKey(), (int) AuditEntry::query()
            ->where('subject_id', $secondOwnershipTransferCase->getKey())
            ->sole()
            ->stored_event_id);
    }

    // Happy
    #[Test]
    public function when_the_admin_verifies_an_open_case_then_the_verification_is_recorded_whole(): void
    {
        // Given an open case with no incoming owner yet (UC-1-140 alt-2a) and
        // Contoso's employee, a live member of the case's company, on a frozen clock
        $this->travelTo(CarbonImmutable::parse('2026-08-10 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When the platform admin verifies the case naming the employee
        $response = $this->verifyCase(
            $this->platformAdmin,
            $ownershipTransferCase->getKey(),
            $this->aValidVerificationPayload($this->member),
        );

        // Then the event, the stamp and the audit row landed together, and the
        // wire carries the verification facts without the prose
        $eventId = $this->assertVerificationEventRecorded($ownershipTransferCase);
        $this->assertCaseRowStampedVerified($ownershipTransferCase, $this->member, $eventId);
        $this->assertVerificationAudited($ownershipTransferCase, $eventId, $response);
        $this->assertVerifiedCaseOnTheWire($response, $this->member);
    }

    /**
     * Call the REAL admin verify endpoint (UC-1-113) as $actor, or as a
     * guest when null. Deliberately NO X-Company-Context header — the
     * /api/v1/admin/* family is cross-tenant by design (cd-foundation-http §3).
     */
    protected function verifyCase(?User $actor, string $caseId, array $payload = []): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->patchJson('/api/v1/admin/ownership-transfer-cases/'.$caseId.'/verify', $payload);
    }

    /**
     * The refusal left the case exactly as arranged (whatever state that
     * was), recorded no domain event on the case's company stream beyond the
     * ready-made company's, and wrote no audit row beyond the ready-made
     * company's — the UC-1-113 fail-closed invariant.
     */
    protected function assertNothingVerified(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertCaseUnchanged($ownershipTransferCase);

        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertEquals($ownershipTransferCase->verified_at, $freshOwnershipTransferCase->verified_at);
        $this->assertSame($ownershipTransferCase->verification_event_id, $freshOwnershipTransferCase->verification_event_id);

        $this->assertSame(self::READY_MADE_NON_CONSENT_EVENTS, LesilyStoredEvent::query()
            ->whereForCompany($ownershipTransferCase->company_id)
            ->where('event_class', '!=', ConsentRecorded::class)
            ->count());

        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    /**
     * A shape-valid verify body naming $newOwner (§8.1 camelCase request
     * keys, spec §2 artefact shape); rows override or remove keys to arrange
     * their defect.
     */
    protected function aValidVerificationPayload(User $newOwner, array $overrides = []): array
    {
        return [
            'newOwnerUserId' => $newOwner->getKey(),
            'notes' => $this->notes,
            'artefacts' => [$this->artefact],
            ...$overrides,
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidVerificationPayloadProvider(): array
    {
        $capturedAt = '2026-08-09T10:30:00Z';
        $artefact = ['type' => 'id_document', 'reference' => 'NIC sighted', 'capturedAt' => $capturedAt];

        return [
            'empty notes' => [['notes' => ''], 'notes', 'The notes field is required.'],
            'whitespace notes' => [['notes' => '   '], 'notes', 'The notes field is required.'],
            'overlong notes' => [['notes' => str_repeat('a', 1001)], 'notes', 'The notes field must not be greater than 1000 characters.'],
            'missing artefacts' => [['artefacts' => null], 'artefacts', 'The artefacts field is required.'],
            'empty artefacts' => [['artefacts' => []], 'artefacts', 'The artefacts field is required.'],
            'artefacts not arrays' => [['artefacts' => ['not-an-array']], 'artefacts.0', 'The artefacts.0 field must be an array.'],
            'artefact without type' => [
                ['artefacts' => [['reference' => 'NIC sighted', 'capturedAt' => $capturedAt]]],
                'artefacts.0.type',
                'The artefacts.0.type field is required.',
            ],
            'artefact type outside the seven' => [
                ['artefacts' => [['type' => 'hearsay', 'reference' => 'sworn statement', 'capturedAt' => $capturedAt]]],
                'artefacts.0.type',
                'The selected artefacts.0.type is invalid.',
            ],
            'artefact missing reference' => [
                ['artefacts' => [['type' => 'id_document', 'capturedAt' => $capturedAt]]],
                'artefacts.0.reference',
                'The artefacts.0.reference field is required.',
            ],
            'artefact missing capturedAt' => [
                ['artefacts' => [['type' => 'id_document', 'reference' => 'NIC sighted']]],
                'artefacts.0.capturedAt',
                'The artefacts.0.capturedAt field is required.',
            ],
            'artefact relative capturedAt' => [
                ['artefacts' => [[...$artefact, 'capturedAt' => 'tomorrow']]],
                'artefacts.0.capturedAt',
                'The artefacts.0.capturedAt field must match the format Y-m-d\TH:i:sp.',
            ],
            'artefact future capturedAt' => [
                ['artefacts' => [[...$artefact, 'capturedAt' => '2027-01-01T00:00:00Z']]],
                'artefacts.0.capturedAt',
                'The artefacts.0.capturedAt field must be a date before or equal to now.',
            ],
            'artefacts keyed as a map' => [
                ['artefacts' => ['a' => $artefact]],
                'artefacts',
                'The artefacts field must be a list.',
            ],
            'twenty-one artefacts' => [
                ['artefacts' => array_fill(0, 21, $artefact)],
                'artefacts',
                'The artefacts field must not have more than 20 items.',
            ],
            'missing newOwnerUserId' => [['newOwnerUserId' => null], 'newOwnerUserId', 'The new owner user id field is required.'],
            'non-uuid newOwnerUserId' => [['newOwnerUserId' => 'not-a-uuid'], 'newOwnerUserId', 'The new owner user id field must be a valid UUID.'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonOpenCaseProvider(): array
    {
        return [
            'already verified' => ['verified', 'verified'],
            'closed executed' => ['closedExecuted', 'closed'],
            'closed rejected' => ['closedRejected', 'closed'],
        ];
    }

    /**
     * The prose notes live ONLY on the case row (UC-1-113 sc.2): the stored
     * event's payload key-set is exactly the closed metadata set with every
     * artefact entry projected to {type, reference, capturedAt}, the audit
     * row carries the notes text nowhere, and the row holds them verbatim.
     */
    protected function assertNotesStayOnTheRowOnly(OwnershipTransferCase $ownershipTransferCase, TestResponse $response): void
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipVerificationRecorded::class)
            ->sole();
        $this->assertSame(self::READY_MADE_NON_CONSENT_EVENTS + 1, LesilyStoredEvent::query()
            ->whereForCompany($ownershipTransferCase->company_id)
            ->where('event_class', '!=', ConsentRecorded::class)
            ->count());
        $properties = $eloquentStoredEvent->event_properties;
        $this->assertEqualsCanonicalizing(['caseId', 'verifiedBy', 'artefacts', 'verifiedAt'], array_keys($properties));
        foreach ($properties['artefacts'] as $entry) {
            $this->assertEqualsCanonicalizing(['type', 'reference', 'capturedAt'], array_keys($entry));
        }

        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $auditEntry = AuditEntry::query()->where('request_id', $correlationId)->sole();
        $this->assertStringNotContainsString($this->notes, (string) json_encode($auditEntry->getAttributes()));

        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertSame($this->notes, $freshOwnershipTransferCase->verification_notes);
    }

    /**
     * Exactly ONE CompanyOwnershipVerificationRecorded event sits on the
     * case's company stream, its payload pinned to the caseId, the verifying
     * platform admin and the projected artefact metadata; returns the stored-event id
     * so the row stamp and the audit row can be pinned to the same record.
     */
    protected function assertVerificationEventRecorded(OwnershipTransferCase $ownershipTransferCase): int
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('meta_data->company_id', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipVerificationRecorded::class)
            ->sole();

        $properties = $eloquentStoredEvent->event_properties;
        $this->assertSame($ownershipTransferCase->getKey(), $properties['caseId']);
        $this->assertSame($this->platformAdmin->getKey(), $properties['verifiedBy']);
        $this->assertSame([$this->artefact], $properties['artefacts']);
        $this->assertTrue(CarbonImmutable::parse($properties['verifiedAt'])->equalTo(now()));

        return (int) $eloquentStoredEvent->getKey();
    }

    /**
     * The case row carries the whole verification (UC-1-113 postconditions):
     * status verified, the verifying platform admin + timestamp, the incoming owner,
     * the notes verbatim, the projected artefact metadata, and the
     * verification_event_id pinned to the stored event just asserted.
     */
    protected function assertCaseRowStampedVerified(OwnershipTransferCase $ownershipTransferCase, User $newOwner, int $verificationEventId): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertSame(OwnershipTransferCaseStatus::Verified, $freshOwnershipTransferCase->status);
        $verifiedAt = $freshOwnershipTransferCase->verified_at;
        $this->assertNotNull($verifiedAt);
        $this->assertTrue($verifiedAt->equalTo(now()));
        $this->assertSame($this->platformAdmin->getKey(), $freshOwnershipTransferCase->verified_by);
        $this->assertSame($newOwner->getKey(), $freshOwnershipTransferCase->new_owner_user_id);
        $this->assertSame($this->notes, $freshOwnershipTransferCase->verification_notes);
        $this->assertSame([$this->artefact], $freshOwnershipTransferCase->verification_artefacts);
        $this->assertSame($verificationEventId, $freshOwnershipTransferCase->verification_event_id);
    }

    /**
     * Exactly ONE audit row evidences the verification, subject-pinned to the
     * case, stored_event_id pinned to the verification event (the module's
     * FIRST non-null producer — the row references the durable record, never
     * the notes), request-context columns IDENTITY-pinned per the sibling
     * standard.
     */
    protected function assertVerificationAudited(OwnershipTransferCase $ownershipTransferCase, int $storedEventId, TestResponse $response): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'event_class' => 'CompanyOwnershipVerificationRecorded',
            'subject_type' => 'ownership_transfer_case',
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => 'case_verified',
            'description' => 'Platform admin recorded identity verification on an ownership-transfer case.',
            'company_id' => $ownershipTransferCase->company_id,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'stored_event_id' => $storedEventId,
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
     * The wire carries the verification facts — 200, status verified, the
     * incoming owner and the verified_at/verified_by stamps — while the
     * notes and artefacts stay off it (the T5 detail-read invariant).
     */
    protected function assertVerifiedCaseOnTheWire(TestResponse $response, User $newOwner): void
    {
        $response->assertOk();
        $response->assertJsonPath('data.status', 'verified');
        $response->assertJsonPath('data.new_owner_user_id', $newOwner->getKey());
        $response->assertJsonPath('data.verified_by', $this->platformAdmin->getKey());
        $this->assertNotNull($response->json('data.verified_at'));
        $response->assertJsonMissingPath('data.verification_notes');
        $response->assertJsonMissingPath('data.verification_artefacts');
    }
}
