<?php

namespace Tests\Feature\PlatformAdmin;

use PDOException;
use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use App\Consent\Events\ConsentRecorded;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\Exceptions\TargetNotMemberException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\Events\CompanyOwnershipVerificationRecorded;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\Exceptions\OwnershipTransferCaseNotOpenException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\UseCases\Commands\VerifyOwnershipTransferCaseCommand;
use App\Companies\UseCases\Interactors\VerifyOwnershipTransferCaseInteractor;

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
    public function when_the_case_is_unknown_then_it_is_refused_and_no_verification_is_recorded(): void
    {
        // Given an open case that is not the one asked for
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        try {
            // When staff verify an id no case has
            $this->verifyCase('0198f0a1-0000-7000-8000-000000000000', $this->aValidVerificationPayload($this->member));
            $this->fail('An unknown case was verified.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then no case is found and nothing is written
            $this->assertRefusedAsUnknownCase($modelNotFoundException);
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    #[Test]
    public function when_the_case_id_is_not_a_uuid_then_verification_is_refused_as_invalid(): void
    {
        // Given a case reference that is not a UUID and an otherwise valid payload
        $payload = $this->aValidVerificationPayload($this->member);

        try {
            // When staff verify it
            $this->verifyCase('not-a-uuid', $payload);
            $this->fail('The case was verified.');
        } catch (ValidationException $validationException) {
            // Then the reference is refused and nothing is audited
            $this->assertFieldRefused($validationException, 'caseId', 'The case id field must be a valid UUID.');
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    #[Test]
    #[DataProvider('invalidVerificationPayloadProvider')]
    public function when_the_verification_payload_is_invalid_then_the_verification_is_refused(array $overrides, string $field, string $message): void
    {
        // Given the clock on 10 August 2026, an open case, and a payload carrying this row's defect
        $this->travelTo(CarbonImmutable::parse('2026-08-10 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $payload = $this->aValidVerificationPayload($this->member, $overrides);

        try {
            // When staff submit the verification
            $this->verifyCase($ownershipTransferCase->getKey(), $payload);
            $this->fail('The case was verified.');
        } catch (ValidationException $validationException) {
            // Then it is refused on the offending field and nothing is written
            $this->assertFieldRefused($validationException, $field, $message);
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    #[Test]
    #[DataProvider('nonOpenCaseProvider')]
    public function when_the_case_is_not_open_then_the_verification_is_refused_with_the_current_state_named(string $fixture, string $stateName): void
    {
        // Given a case that is no longer open, and a live member of its company
        $ownershipTransferCase = match ($fixture) {
            'verified' => $this->aVerifiedCaseFor($this->company),
            'closedExecuted' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Executed),
            'closedRejected' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected),
            default => $this->fail('Unknown case fixture token: '.$fixture),
        };

        try {
            // When staff verify it
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));
            $this->fail('The case was verified.');
        } catch (OwnershipTransferCaseNotOpenException $ownershipTransferCaseNotOpenException) {
            // Then the refusal names the case's state and nothing new is recorded
            $this->assertSame('Only an open ownership-transfer case can be verified; this case is '.$stateName.'.', $ownershipTransferCaseNotOpenException->getMessage());
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    #[Test]
    public function when_a_non_open_case_names_a_non_member_then_the_refusal_names_the_case_state(): void
    {
        // Given a verified case, and a person who is no member of its company, so both checks would refuse
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company);
        $newOwner = $this->aCompanyMember(Company::factory()->create());

        try {
            // When staff verify it naming them
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($newOwner));
            $this->fail('The case was verified.');
        } catch (OwnershipTransferCaseNotOpenException|TargetNotMemberException $refusal) {
            // Then the case's state is the reason given
            $this->assertInstanceOf(OwnershipTransferCaseNotOpenException::class, $refusal);
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    #[Test]
    public function when_the_named_incoming_owner_holds_only_a_removed_membership_then_the_verification_is_refused(): void
    {
        // Given an open case, and Contoso's member, whose membership was removed
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->softDeleteMembership($this->company, $this->member);

        try {
            // When staff verify the case naming them
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));
            $this->fail('The case was verified.');
        } catch (TargetNotMemberException $targetNotMemberException) {
            // Then the person is refused and nothing is written
            $this->assertSame(self::NOT_A_MEMBER, $targetNotMemberException->getMessage());
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    #[Test]
    public function when_the_named_incoming_owner_is_not_an_active_member_then_the_verification_is_refused(): void
    {
        // Given Contoso's open case, and a live member of another company
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $newOwner = $this->aCompanyMember(Company::factory()->create());

        try {
            // When staff verify the case naming them
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($newOwner));
            $this->fail('The case was verified.');
        } catch (TargetNotMemberException $targetNotMemberException) {
            // Then the person is refused and nothing is written
            $this->assertSame(self::NOT_A_MEMBER, $targetNotMemberException->getMessage());
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('provideLockFights')]
    public function when_the_verification_hits_lock_contention_then_it_is_refused_as_a_conflict(array $failure): void
    {
        // Given an open case, and a write inside the transaction that dies as the driver reports a lost lock
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw $this->syntheticQueryException($failure));

        try {
            // When staff verify the case
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));
            $this->fail('The case was verified.');
        } catch (OwnershipTransferContentionException|PDOException $refusal) {
            // Then it is refused as a lost lock fight that keeps its cause
            $this->assertLostToALockFight($refusal, $failure);
        }
    }

    #[Test]
    public function when_another_database_failure_hits_the_verification_then_it_is_passed_on_unchanged(): void
    {
        // Given an open case, and a write inside the transaction that dies on a duplicate key
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $queryException = $this->aDuplicateKeyFailure();
        AuditEntry::created(fn () => throw $queryException);

        try {
            // When staff verify the case
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));
            $this->fail('The case was verified.');
        } catch (OwnershipTransferContentionException|QueryException $refusal) {
            // Then the very same failure comes out
            $this->assertSame($queryException, $refusal);
        }
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_whole_verification_rolls_back(): void
    {
        // Given an open case, and an audit write that fails after its row is inserted
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff verify the case
            $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));
            $this->fail('The case was verified.');
        } catch (RuntimeException $runtimeException) {
            // Then the event, the case and the audit row are all rolled back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertNothingVerified($ownershipTransferCase);
        }
    }

    // Edge
    #[Test]
    public function when_a_verification_is_recorded_then_the_prose_notes_never_reach_the_event_or_the_audit_row(): void
    {
        // Given an open case, and a proof item smuggling an extra note
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $payload = $this->aValidVerificationPayload($this->member, [
            'artefacts' => [[...$this->artefact, 'note' => 'smuggled prose that must not survive']],
        ]);

        // When staff verify the case with notes and that item
        $this->verifyCase($ownershipTransferCase->getKey(), $payload);

        // Then the notes are readable only on the case row
        $this->assertNotesStayOnTheRowOnly($ownershipTransferCase);
    }

    #[Test]
    public function when_a_second_case_for_the_same_company_is_verified_then_its_record_cites_its_own_event(): void
    {
        // Given Contoso's first case already verified, and a second one open
        $firstOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $secondOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $this->verifyCase($firstOwnershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));

        // When staff verify the second case
        $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->verifyCase($secondOwnershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member)));

        // Then the case and its audit row cite the second case's own event
        $this->assertCitesItsOwnVerificationEvent($secondOwnershipTransferCase);
    }

    #[Test]
    public function when_a_case_is_verified_then_the_decision_is_made_under_the_case_row_lock(): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff verify it with every statement recorded
        $capture = $this->recordedQueriesDuring(fn (): OwnershipTransferCase => $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member)));

        // Then the case row is read under its lock before it is changed
        $this->assertCaseDecidedUnderItsRowLock($capture);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_verification_keeps_them_cut_to_size(): void
    {
        // Given an open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff verify it from a browser whose name and request id are 300 characters each
        $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member), $this->oversizedStaffOrigin());

        // Then the verification is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::CaseVerified);
    }

    #[Test]
    public function when_the_case_proposed_another_incoming_owner_then_the_verification_names_the_person_verified(): void
    {
        // Given the clock on 10 August 2026, and an open case that proposed Contoso's admin
        $this->travelTo(CarbonImmutable::parse('2026-08-10 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->admin);

        // When staff verify it naming Contoso's member
        $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));

        // Then the case names the member as its incoming owner, beside its own event
        $eventId = $this->assertVerificationEventRecorded($ownershipTransferCase);
        $this->assertCaseRowStampedVerified($ownershipTransferCase, $eventId);
    }

    // Happy
    #[Test]
    public function when_staff_verify_an_open_case_then_the_verification_is_recorded_whole(): void
    {
        // Given the clock on 10 August 2026, and an open case with no incoming owner yet
        $this->travelTo(CarbonImmutable::parse('2026-08-10 09:00:00'));
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff verify it naming Contoso's member
        $this->verifyCase($ownershipTransferCase->getKey(), $this->aValidVerificationPayload($this->member));

        // Then the event, the case row and the audit row land together
        $eventId = $this->assertVerificationEventRecorded($ownershipTransferCase);
        $this->assertCaseRowStampedVerified($ownershipTransferCase, $eventId);
        $this->assertVerificationAudited($ownershipTransferCase, $eventId);
    }

    protected function verifyCase(string $caseId, array $payload, ?RequestOrigin $requestOrigin = null): OwnershipTransferCase
    {
        return app(VerifyOwnershipTransferCaseInteractor::class)->execute(
            VerifyOwnershipTransferCaseCommand::validateAndCreate([...$payload, 'caseId' => $caseId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    /**
     * A valid verification naming $newOwner; $overrides replace its keys.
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
     * The case is as it was arranged, Contoso's history gained no event, and no audit row was written.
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
            'artefact overlong reference' => [
                ['artefacts' => [[...$artefact, 'reference' => str_repeat('a', 256)]]],
                'artefacts.0.reference',
                'The artefacts.0.reference field must not be greater than 255 characters.',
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
                ['artefacts' => [[...$artefact, 'capturedAt' => '2026-08-10T09:00:01Z']]],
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
     * The event holds only its closed set of keys, each proof item only its
     * three, the audit row the notes nowhere, and the case row the notes word for word.
     */
    protected function assertNotesStayOnTheRowOnly(OwnershipTransferCase $ownershipTransferCase): void
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipVerificationRecorded::class)
            ->sole();
        $properties = $eloquentStoredEvent->event_properties;
        $this->assertEqualsCanonicalizing(['caseId', 'verifiedBy', 'artefacts', 'verifiedAt'], array_keys($properties));
        $this->assertSame([$this->artefact], $properties['artefacts']);

        $auditEntry = AuditEntry::query()->where('action', AuditAction::CaseVerified)->sole();
        $this->assertStringNotContainsString($this->notes, (string) json_encode($auditEntry->getAttributes()));

        $this->assertDatabaseHas('ownership_transfer_cases', ['id' => $ownershipTransferCase->getKey(), 'verification_notes' => $this->notes]);
    }

    protected function assertCitesItsOwnVerificationEvent(OwnershipTransferCase $ownershipTransferCase): void
    {
        $ownEloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_properties->caseId', $ownershipTransferCase->getKey())
            ->sole();
        $this->assertSame((int) $ownEloquentStoredEvent->getKey(), $ownershipTransferCase->fresh()?->verification_event_id);
        $this->assertSame((int) $ownEloquentStoredEvent->getKey(), (int) AuditEntry::query()
            ->where('subject_id', $ownershipTransferCase->getKey())
            ->sole()
            ->stored_event_id);
    }

    /**
     * One verification event sits in Contoso's history, naming the case, the
     * staff person, the proof and the time; its id is returned.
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
     * The case row holds the whole verification: its state, who and when, the
     * incoming owner, the notes word for word, the proof and the event's id.
     */
    protected function assertCaseRowStampedVerified(OwnershipTransferCase $ownershipTransferCase, int $verificationEventId): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertSame(OwnershipTransferCaseStatus::Verified, $freshOwnershipTransferCase->status);
        $this->assertSame([$this->platformAdmin->getKey(), '2026-08-10 09:00:00'], [$freshOwnershipTransferCase->verified_by, $freshOwnershipTransferCase->verified_at?->toDateTimeString()]);
        $this->assertSame([$this->member->getKey(), $this->notes], [$freshOwnershipTransferCase->new_owner_user_id, $freshOwnershipTransferCase->verification_notes]);
        $this->assertSame([$this->artefact], $freshOwnershipTransferCase->verification_artefacts);
        $this->assertSame($verificationEventId, $freshOwnershipTransferCase->verification_event_id);
    }

    protected function assertVerificationAudited(OwnershipTransferCase $ownershipTransferCase, int $storedEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertCaseActionAudited($ownershipTransferCase, $this->staffOrigin(), [
            'event_class' => 'CompanyOwnershipVerificationRecorded',
            'action' => 'case_verified',
            'description' => 'Platform admin recorded identity verification on an ownership-transfer case.',
            'stored_event_id' => $storedEventId,
            'severity' => 'critical',
        ]);
    }
}
