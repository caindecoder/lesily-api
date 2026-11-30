<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Consent\Events\ConsentRecorded;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class OpenOwnershipTransferCaseTest extends OwnershipTransferCasesTestCase
{
    // Sad
    #[Test]
    public function when_a_non_allowlisted_caller_attempts_to_open_a_case_then_the_admin_surface_is_not_acknowledged(): void
    {
        // Given Contoso's owner, outside the platform-admin allowlist
        // When they call the open-case endpoint with a valid payload
        $response = $this->openCase($this->owner, $this->validPayload());

        // Then the admin surface is never acknowledged and nothing is written
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertNoCaseOpened();
    }

    #[Test]
    public function when_an_unauthenticated_caller_attempts_to_open_a_case_then_the_request_is_rejected(): void
    {
        // Given no authenticated caller at all
        // When the open-case endpoint is called as a guest
        $response = $this->openCase(null, $this->validPayload());

        // Then the request is rejected as unauthenticated and nothing is written
        $this->assertUnauthenticated($response);
        $this->assertNoCaseOpened();
    }

    #[Test]
    #[DataProvider('invalidCasePayloadProvider')]
    public function when_the_case_payload_is_invalid_then_the_case_is_refused(array $overrides, string $field, string $message): void
    {
        // Given an allowlisted platform admin
        // When they submit a payload carrying this row's defect
        $response = $this->openCase($this->platformAdmin, $this->validPayload($overrides));

        // Then the case is refused naming the offending field and nothing is written
        $this->assertValidationRejected($response, $field, $message);
        $this->assertNoCaseOpened();
    }

    #[Test]
    public function when_the_proposed_incoming_owner_is_not_a_member_of_the_company_then_the_case_is_refused(): void
    {
        // Given a live member of a DIFFERENT company — membership elsewhere
        // must not satisfy the named company's rule (the discriminating
        // arrange: only the company_id scoping can reject this user)
        $newOwner = $this->aCompanyMember(Company::factory()->create(), 'employee');

        // When the platform admin proposes them as the incoming owner
        $response = $this->openCase($this->platformAdmin, $this->validPayload([
            'newOwnerUserId' => $newOwner->getKey(),
        ]));

        // Then the case is refused on the proposed owner and nothing is written
        $this->assertValidationRejected($response, 'newOwnerUserId', 'The selected new owner user id is invalid.');
        $this->assertNoCaseOpened();
    }

    #[Test]
    public function when_the_proposed_incoming_owner_holds_only_a_removed_membership_then_the_case_is_refused(): void
    {
        // Given Contoso's employee, whose membership in the company was removed
        $this->softDeleteMembership($this->company, $this->member);

        // When the platform admin proposes them as the incoming owner
        $response = $this->openCase($this->platformAdmin, $this->validPayload([
            'newOwnerUserId' => $this->member->getKey(),
        ]));

        // Then the case is refused — an active member means a live pivot
        $this->assertValidationRejected($response, 'newOwnerUserId', 'The selected new owner user id is invalid.');
        $this->assertNoCaseOpened();
    }

    #[Test]
    public function when_the_audit_write_fails_then_no_case_row_survives(): void
    {
        // Given the audit write will fail
        AuditEntry::creating(fn () => throw new RuntimeException('induced audit failure'));

        // When the platform admin opens a case
        $response = $this->openCase($this->platformAdmin, $this->validPayload());

        // Then the whole transaction rolls back — a case exists only alongside its audit row
        $this->assertOpenFailedSafely($response);
        $this->assertNoCaseOpened();
    }

    // Edge
    #[Test]
    public function when_the_incoming_owner_is_not_yet_known_then_the_case_opens_without_one(): void
    {
        // Given the incoming owner is not yet known
        // When the platform admin opens a case with only the company and the context
        $response = $this->openCase($this->platformAdmin, $this->validPayload());

        // Then the case is open with no incoming owner and the audit row is present
        $this->assertCaseOpened($response, ['new_owner_user_id' => null]);
        $this->assertCaseOpenAudited($this->platformAdmin, $response);
    }

    #[Test]
    public function when_a_case_is_opened_with_a_blank_new_owner_then_it_opens_without_a_designated_successor(): void
    {
        // Given the incoming owner is sent as a blank value rather than omitted
        // When the platform admin opens the case
        $response = $this->openCase($this->platformAdmin, $this->validPayload(['newOwnerUserId' => '']));

        // Then the case is open with no incoming owner and the audit row is present
        $this->assertCaseOpened($response, ['new_owner_user_id' => null]);
        $this->assertCaseOpenAudited($this->platformAdmin, $response);
    }

    // Happy
    #[Test]
    public function when_a_case_is_opened_then_the_companys_live_owner_is_recorded_as_its_expected_owner(): void
    {
        // Given company Contoso owned by its live owner
        // When the platform admin opens a case for it
        $response = $this->openCase($this->platformAdmin, $this->validPayload());

        // Then the case records that owner as the expected owner of the handover
        $this->assertExpectedOwnerRecorded($response, $this->company);
    }

    #[Test]
    public function when_a_platform_admin_opens_a_case_for_a_company_then_the_case_is_on_the_record(): void
    {
        // Given company Contoso and its employee, a live member proposed as incoming owner
        // When the platform admin opens the case naming the employee
        $response = $this->openCase($this->platformAdmin, $this->validPayload([
            'newOwnerUserId' => $this->member->getKey(),
        ]));

        // Then the case is on the record, exactly one audit row names the
        // platform admin, and nothing about the company changed
        $this->assertCaseOpened($response, ['new_owner_user_id' => $this->member->getKey()]);
        $this->assertCaseOpenAudited($this->platformAdmin, $response);
        $this->assertCompanyUntouched($this->company, $this->member);
    }

    /**
     * Call the REAL admin open-case endpoint (UC-1-140) as $actor, or as a
     * guest when null. Deliberately NO X-Company-Context header — the
     * /api/v1/admin/* family is cross-tenant by design, with no auth.company
     * in its chain (cd-foundation-http §3).
     */
    protected function openCase(?User $actor, array $body): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->postJson('/api/v1/admin/ownership-transfer-cases', $body);
    }

    /**
     * A shape-valid open-case body for the shared company; rows override or
     * remove keys to arrange their defect.
     */
    protected function validPayload(array $overrides = []): array
    {
        return [
            'companyId' => $this->company->getKey(),
            'requestedContext' => 'Owner deceased; brother called support claiming next-of-kin, death certificate offered.',
            ...$overrides,
        ];
    }

    /**
     * Nothing was opened — zero case rows and no audit row beyond the
     * ready-made company's (the UC-1-140
     * refusal invariant: no case without its audit evidence, no evidence
     * without a case).
     */
    protected function assertNoCaseOpened(): void
    {
        $this->assertDatabaseCount('ownership_transfer_cases', 0);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidCasePayloadProvider(): array
    {
        return [
            'null companyId' => [['companyId' => null], 'companyId', 'The company id field is required.'],
            'unknown companyId' => [['companyId' => '01980000-0000-7000-8000-000000000000'], 'companyId', 'The selected company id is invalid.'],
            'empty requestedContext' => [['requestedContext' => ''], 'requestedContext', 'The requested context field is required.'],
            'overlong requestedContext' => [['requestedContext' => str_repeat('a', 1001)], 'requestedContext', 'The requested context field must not be greater than 1000 characters.'],
            'malformed newOwnerUserId' => [['newOwnerUserId' => 'not-a-uuid'], 'newOwnerUserId', 'The new owner user id field must be a valid UUID.'],
        ];
    }

    /**
     * The open failed safely — generic 500 §S21 envelope, no internal details
     * (debug is off in setUp, so the production Throwable catch-all renders).
     */
    protected function assertOpenFailedSafely(TestResponse $response): void
    {
        $response->assertInternalServerError();
        $response->assertJsonPath('error_code', 'INTERNAL_ERROR');
    }

    /**
     * The case is on the record — 201 with the created case as the FULL admin
     * contract, locked byte-for-byte (§8.2 data envelope, snake_case response
     * keys per the built Resource convention — exact-envelope leak-guard, the
     * ReviewInvoiceAsAdminTest idiom), and exactly ONE open case row carrying
     * the shared company + the verbatim context plus $expected's overrides.
     */
    protected function assertCaseOpened(TestResponse $response, array $expected): void
    {
        $response->assertCreated();
        $this->assertDatabaseCount('ownership_transfer_cases', 1);
        $this->assertDatabaseHas('ownership_transfer_cases', [
            'company_id' => $this->company->getKey(),
            'status' => 'open',
            'closed_outcome' => null,
            'requested_context' => $this->validPayload()['requestedContext'],
            ...$expected,
        ]);

        $ownershipTransferCase = OwnershipTransferCase::query()->sole();
        $response->assertExactJson(['data' => [
            'id' => $ownershipTransferCase->getKey(),
            'company_id' => $ownershipTransferCase->company_id,
            'status' => 'open',
            'closed_outcome' => null,
            'rejection_reason_code' => null,
            'requested_context' => $ownershipTransferCase->requested_context,
            'new_owner_user_id' => $ownershipTransferCase->new_owner_user_id,
            'verified_at' => null,
            'verified_by' => null,
            'executed_at' => null,
            'executed_by' => null,
            'created_at' => $ownershipTransferCase->created_at->toISOString(),
        ]]);
    }

    /**
     * Exactly ONE audit row records the open, in the cd-audit-trail
     * Direct-write shape (stored_event_id NULL — opening a case records no
     * domain event; metadata NULL — an open has no query context to record,
     * unlike the queue read's row, which carries validated
     * {filters, result_count, page}), actor + subject + description pinned to
     * the sibling assertAdminReviewAuditRecorded standard, and the
     * request-context columns IDENTITY-pinned (ip = the test client's
     * loopback, request_id = the very Correlation-Id the response carries) —
     * presence-only asserts could not catch the interactor threading nulls.
     */
    protected function assertCaseOpenAudited(User $actor, TestResponse $response): void
    {
        $caseId = $response->json('data.id');
        $this->assertIsString($caseId);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'event_class' => 'OwnershipTransferCaseOpened',
            'subject_type' => 'ownership_transfer_case',
            'subject_id' => $caseId,
            'subject_label' => null,
            'action' => 'case_opened',
            'description' => 'Platform admin opened an ownership-transfer case.',
            'company_id' => $this->company->getKey(),
            'actor_user_id' => $actor->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $actor->name,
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
     * The open stamped the company's live owner as the case's expected owner
     * (UC-1-093 precondition, s174 GAP-1 ruling) — the column the execute
     * path's stale-owner guard compares against.
     */
    protected function assertExpectedOwnerRecorded(TestResponse $response, Company $company): void
    {
        $response->assertCreated();
        $caseId = $response->json('data.id');
        $this->assertIsString($caseId);
        $this->assertDatabaseHas('ownership_transfer_cases', [
            'id' => $caseId,
            'expected_owner_user_id' => $company->owner_id,
        ]);
    }

    /**
     * Opening a case changed nothing about the company (UC-1-140
     * postcondition): the owner column still names the pre-act owner, the
     * company's stream holds no non-consent domain event beyond the
     * ready-made company's, and the proposed owner's
     * pivot role is untouched — a case is a record, never a transfer.
     */
    protected function assertCompanyUntouched(Company $company, User $newOwner): void
    {
        $ownerBefore = $company->owner_id;
        $this->assertSame($ownerBefore, $company->refresh()->owner_id);

        $this->assertSame(self::READY_MADE_NON_CONSENT_EVENTS, LesilyStoredEvent::query()
            ->whereForCompany($company->getKey())
            ->where('event_class', '!=', ConsentRecorded::class)
            ->count());

        $this->assertSame(
            $this->seededRole('employee')->getKey(),
            CompanyUser::query()
                ->where('company_id', $company->getKey())
                ->where('user_id', $newOwner->getKey())
                ->sole()
                ->role_id,
        );
    }
}
