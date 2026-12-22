<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use RuntimeException;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseOutcome;

class ReviewOwnershipTransferCaseAsAdminTest extends OwnershipTransferCasesTestCase
{
    // Sad
    #[Test]
    public function when_no_token_is_presented_then_the_detail_request_is_rejected_as_unauthenticated(): void
    {
        // Given no authenticated caller at all
        // When a case detail is requested as a guest
        $response = $this->showCase(null, (string) Str::uuid());

        // Then the request is rejected as unauthenticated and nothing is audited beyond the ready-made company's rows
        $this->assertUnauthenticated($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_a_non_allowlisted_caller_requests_a_case_then_the_admin_surface_is_not_acknowledged(): void
    {
        // Given Contoso's owner outside the allowlist and her company's own case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When she requests that case by id
        $response = $this->showCase($this->owner, $ownershipTransferCase->getKey());

        // Then even her own company's case is not acknowledged and nothing is audited beyond the ready-made company's rows
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_case_id_is_unknown_then_nothing_is_found_and_no_read_is_recorded(): void
    {
        // Given an allowlisted platform admin and no such case
        // When an unknown case id is requested
        $response = $this->showCase($this->platformAdmin, (string) Str::uuid());

        // Then nothing is found and no evidence is written —
        // no audit row beyond the ready-made company's, for a read that didn't happen
        $this->assertResourceNotFoundNoLeak($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_case_detail_returns_no_case_data(): void
    {
        // Given a case and an audit write that fails AFTER its row is
        // inserted — only the read's transaction can take the row back out
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When the case detail is requested
        $response = $this->showCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then the read fails closed — no case data, and the inserted
        // evidence row was rolled back with the read
        $this->assertFailedClosed($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    // Edge
    #[Test]
    public function when_the_admin_opens_a_closed_case_then_the_outcome_is_rendered(): void
    {
        // Given a case closed rejected
        $ownershipTransferCase = $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected);

        // When the platform admin opens it
        $response = $this->showCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then the closed state carries its outcome
        $response->assertOk();
        $response->assertJsonPath('data.status', 'closed');
        $response->assertJsonPath('data.closed_outcome', 'rejected');
    }

    // Happy
    #[Test]
    public function when_the_admin_opens_a_case_then_the_case_is_returned_and_the_read_is_recorded(): void
    {
        // Given a VERIFIED case proposing Alex (the UC scenario's Given —
        // the state whose notes/artefacts/verifier columns exist to leak)
        $newOwner = User::factory()->create();
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $newOwner);

        // When the platform admin opens the case by id
        $response = $this->showCase($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then EXACTLY the admin contract returns (11-key as of T7) — the
        // verification prose stays off the wire — the read is recorded
        // against the case, and the case itself is untouched
        $response->assertExactJson(['data' => [
            'id' => $ownershipTransferCase->getKey(),
            'company_id' => $this->company->getKey(),
            'status' => 'verified',
            'closed_outcome' => null,
            'rejection_reason_code' => null,
            'new_owner_user_id' => $newOwner->getKey(),
            'requested_context' => $ownershipTransferCase->requested_context,
            'verified_at' => $ownershipTransferCase->verified_at?->toISOString(),
            'verified_by' => $ownershipTransferCase->verified_by,
            'executed_at' => null,
            'executed_by' => null,
            'created_at' => $ownershipTransferCase->created_at->toISOString(),
        ]]);
        $this->assertCaseReadAudited($ownershipTransferCase, $this->consoleRequestOriginOf($response));
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertCaseUnchanged($ownershipTransferCase);
    }
}
