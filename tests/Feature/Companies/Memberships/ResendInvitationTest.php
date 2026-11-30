<?php

namespace Tests\Feature\Companies\Memberships;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Memberships\Entities\Invitation;
use App\Companies\Memberships\Mail\InvitationMail;
use App\Companies\Memberships\Events\UserInvitationResent;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class ResendInvitationTest extends MembershipsTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    public function when_invitation_unknown_then_resend_refused(): void
    {
        // Given an id no invitation carries
        $unknownInvitationId = (string) Str::uuid7();

        // When
        $response = $this->resendInvitation($this->admin, $this->company, $unknownInvitationId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
    }

    #[Test]
    #[DataProvider('provideDeniedResendRoles')]
    public function when_actor_lacks_permission_then_resend_refused(string $roleCode): void
    {
        // Given
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $actor = $this->memberWithRole($roleCode);

        // When
        $response = $this->resendInvitation($actor, $this->company, $invitation->getKey());

        // Then
        $response->assertForbidden();
        $this->assertInvitationNotResent($response, ApiErrorCode::RoleInsufficient, $invitation->token_hash);
    }

    #[Test]
    public function when_invitation_belongs_to_another_company_then_resend_hidden(): void
    {
        // Given
        $otherCompany = Company::factory()->create();
        $inviter = $this->aCompanyMember($otherCompany, 'admin');
        $this->aPendingInvitation($otherCompany, $inviter, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($otherCompany, 'invitee@contoso.lk');

        // When
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then
        $response->assertNotFound();
        $this->assertInvitationNotResent($response, ApiErrorCode::ResourceNotFound, $invitation->token_hash);
    }

    #[Test]
    public function when_invitation_already_accepted_then_resend_refused(): void
    {
        // Given
        $token = $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $this->acceptInvitation($token, $this->validNewUserBody())->assertCreated();
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');

        // When
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then
        $this->assertResendRefusedAsNotPending($response, $invitation->token_hash);
        $this->assertNotAudited(AuditAction::InvitationResent);
    }

    #[Test]
    public function when_invitation_expired_then_resend_refused(): void
    {
        // Given
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->travel(8)->days();

        // When
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then
        $this->assertResendRefusedAsNotPending($response, $invitation->token_hash);
    }

    #[Test]
    public function when_invitation_revoked_then_resend_refused(): void
    {
        // Given — a pending invitation the admin then revoked (UC-1-022)
        $this->aRevokedInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');

        // When — the admin tries to resend the dead invitation
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then — refused as not-pending (a revoked invite is no longer pending, R6)
        $this->assertResendRefusedAsNotPending($response, $invitation->token_hash);
    }

    #[Test]
    public function when_invitation_resent_twice_then_superseded_token_no_longer_accepts(): void
    {
        // Given a pending invitation resent twice
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->resendInvitation($this->admin, $this->company, $invitation->getKey())->assertOk();
        $firstRotated = $this->theRotatedPlaintext('invitee@contoso.lk');
        $this->resendInvitation($this->admin, $this->company, $invitation->getKey())->assertOk();

        // When the invitee tries the superseded first-rotation link
        $response = $this->acceptInvitation($firstRotated, $this->validNewUserBody());

        // Then it is dead — no two tokens are ever live at once (the UC's
        // Minimal Guarantee; each rotation kills every earlier link)
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::InviteInvalid);
        $this->assertInvitationNotConsumed($this->company, 'invitee@contoso.lk');
    }

    #[Test]
    public function when_invite_limit_exhausted_then_resend_throttled(): void
    {
        // Given — the arrange invite consumes 1 of the shared 20/hr budget (R5)
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->exhaustInviteLimit($this->admin, $this->company, 19);

        // When
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then
        $this->assertThrottled($response);
    }

    #[Test]
    public function when_a_resend_is_refused_as_not_pending_then_it_still_spends_the_allowance(): void
    {
        // Given an admin who has sent nineteen invites this hour, one of them since revoked
        $this->aRevokedInvitation($this->company, $this->admin, 'revoked@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'revoked@contoso.lk');
        $this->exhaustInviteLimit($this->admin, $this->company, 18);
        // And who resent the revoked invitation
        $refusedResponse = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // When they send one more invite within the hour
        $response = $this->invite($this->admin, $this->company, [
            'email' => 'one-too-many@contoso.lk',
            'roleCode' => 'employee',
        ]);

        // Then it is throttled — the refused resend was spent
        $this->assertThrottled($response);
        // And that resend had been refused as not pending, not throttled
        $this->assertRefusedWith($refusedResponse, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::InviteNotPending);
    }

    #[Test]
    public function when_the_resend_projection_fails_then_the_token_is_not_rotated_or_mailed(): void
    {
        // Given a pending invitation and an invitations projection that fails mid-resend
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->induceProjectorFailureFor(UserInvitationResent::class);

        // When the admin resends it
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then the resend fails whole: the old token stands, no event, no second email
        $this->assertResendRolledBack($response, $invitation->token_hash);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_the_token_is_not_rotated_or_mailed(): void
    {
        // Given a pending invitation and an audit trail that refuses the resend's row
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->failTheAuditTrail();

        // When the admin resends it
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then the resend fails whole: the old token stands, no event, no second email, no row
        $this->assertResendRolledBack($response, $invitation->token_hash);
        $this->assertNotAudited(AuditAction::InvitationResent);
    }

    #[Test]
    public function when_invitation_resent_then_previous_link_no_longer_accepts(): void
    {
        // Given
        $oldToken = $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->resendInvitation($this->admin, $this->company, $invitation->getKey())->assertOk();

        // When
        $response = $this->acceptInvitation($oldToken, $this->validNewUserBody());

        // Then
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::InviteInvalid);
        $this->assertInvitationNotConsumed($this->company, 'invitee@contoso.lk');
    }

    // Happy
    #[Test]
    #[DataProvider('provideAllowedResendRoles')]
    public function when_pending_invitation_resent_then_token_rotated_and_mail_requeued(string $roleCode): void
    {
        // Given a pending invitation whose 7-day window started two days ago —
        // the clock must move, or the rotation reissues the same expiry to the
        // second and nothing can observe that it happened
        $actor = $this->memberWithRole($roleCode);
        $this->aPendingInvitation($this->company, $actor, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->travel(2)->days();

        // When
        $response = $this->resendInvitation($actor, $this->company, $invitation->getKey());

        // Then
        $this->assertInvitationResourceReturned($response, $invitation->getKey());
        $this->assertTokenRotated($invitation);
        $this->assertResendMailQueued('invitee@contoso.lk');
        $this->assertInvitationResentEventRecorded($actor->getKey());
    }

    #[Test]
    public function when_resent_invitation_accepted_then_invitee_joins(): void
    {
        // Given
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->resendInvitation($this->admin, $this->company, $invitation->getKey())->assertOk();
        $newToken = $this->theRotatedPlaintext('invitee@contoso.lk');

        // When
        $response = $this->acceptInvitation($newToken, $this->validNewUserBody());

        // Then
        $response->assertCreated();
        $this->assertMembershipActivated($this->company, 'invitee@contoso.lk');
        $this->assertNewUserProvisioned($this->company, 'invitee@contoso.lk', 'Nimal Perera');
    }

    #[Test]
    public function when_pending_invitation_resent_then_the_audit_trail_records_the_resend(): void
    {
        // Given an invitation pending as an HR officer and an admin acting from a known device
        $this->invite($this->admin, $this->company, ['email' => 'invitee@contoso.lk', 'roleCode' => 'hr_officer'])->assertCreated();
        $invitation = $this->theInvitation($this->company, 'invitee@contoso.lk');
        $this->fromADevice();

        // When the admin resends it
        $response = $this->resendInvitation($this->admin, $this->company, $invitation->getKey());

        // Then the audit trail records the resend, linked to its own event, by the admin
        $response->assertOk();
        $this->assertInvitationAudited($response, $invitation, AuditAction::InvitationResent);
        $this->assertActedBy(AuditAction::InvitationResent, $this->admin, 'admin');
    }

    /**
     * Resend the invitation $invitationId as $actor acting in $company's context.
     */
    protected function resendInvitation(User $actor, Company $company, string $invitationId): TestResponse
    {
        Sanctum::actingAs($actor);

        return $this->postJson(
            "/api/v1/invitations/{$invitationId}/resend",
            [],
            ['X-Company-Context' => $company->getKey()]
        );
    }

    /**
     * Roles WITHOUT users.invite — resend is denied for them (matrix D4/R1:
     * owner/admin/hr_officer hold it; auditor is read-only).
     *
     * @return array<string, array{0: string}>
     */
    public static function provideDeniedResendRoles(): array
    {
        return [
            'payroll officer' => ['payroll_officer'],
            'employee' => ['employee'],
            'manager' => ['manager'],
            'auditor' => ['auditor'],
        ];
    }

    protected function theInvitation(Company $company, string $email): Invitation
    {
        return Invitation::query()
            ->where('company_id', $company->getKey())
            ->where('email', $email)
            ->sole();
    }

    /**
     * The resend was refused with $apiErrorCode (the caller pins the status) and changed nothing: the stored token
     * hash is untouched (no rotation) and no InvitationMail was queued beyond
     * the single arrange-time invite mail.
     */
    protected function assertInvitationNotResent(TestResponse $response, ApiErrorCode $apiErrorCode, string $oldTokenHash): void
    {
        $response->assertJsonPath('error_code', $apiErrorCode->value);
        $this->assertDatabaseHas('invitations', ['token_hash' => $oldTokenHash]);
        Mail::assertQueued(InvitationMail::class, 1);
    }

    /**
     * The resend was refused as not-pending with the collapsed admin-facing
     * message the UC pins (s110 R3), and changed nothing.
     */
    protected function assertResendRefusedAsNotPending(TestResponse $response, string $oldTokenHash): void
    {
        $response->assertUnprocessable();
        $this->assertInvitationNotResent($response, ApiErrorCode::InviteNotPending, $oldTokenHash);
        $response->assertJsonPath('message', 'This invitation is no longer pending.');
    }

    /**
     * The plaintext from the RESEND mail — the queued InvitationMail whose
     * sha256 matches the ROTATED stored hash. Ends guard-clean (amendment P)
     * so the accept under test runs as a genuine guest.
     */
    protected function theRotatedPlaintext(string $email): string
    {
        $storedHash = Invitation::query()->where('email', $email)->sole()->token_hash;

        $plaintext = null;
        Mail::assertQueued(InvitationMail::class, function (InvitationMail $invitationMail) use ($storedHash, &$plaintext): bool {
            if (hash('sha256', $invitationMail->plaintextToken) === $storedHash) {
                $plaintext = $invitationMail->plaintextToken;
            }

            return true;
        });
        $this->assertNotNull($plaintext, 'No queued InvitationMail carries the rotated token.');

        Auth::forgetGuards();

        return (string) $plaintext;
    }

    /**
     * The resend failed after its event write and was rolled back whole: a
     * 500, the old token hash still stored, only the arrange-time email, and
     * no UserInvitationResent left on the stream.
     */
    protected function assertResendRolledBack(TestResponse $response, string $oldTokenHash): void
    {
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertInvitationNotResent($response, ApiErrorCode::InternalError, $oldTokenHash);
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', UserInvitationResent::class)->count());
    }

    /**
     * Roles WITH users.invite (matrix D4/R1) — each may resend.
     *
     * @return array<string, array{0: string}>
     */
    public static function provideAllowedResendRoles(): array
    {
        return [
            'owner' => ['owner'],
            'admin' => ['admin'],
            'hr officer' => ['hr_officer'],
        ];
    }

    /**
     * The resend returned the invitation resource: 200 carrying the SAME
     * invitation UUID as the row id — the rotation happens in place, never
     * via a new invitation — and the expiry it echoes is the rotated one.
     */
    protected function assertInvitationResourceReturned(TestResponse $response, string $invitationId): void
    {
        $invitation = Invitation::query()->whereKey($invitationId)->sole();

        $response->assertOk();
        $response->assertJsonPath('data.id', $invitationId);
        $response->assertJsonPath('data.expires_at', $invitation->expires_at->toJSON());
    }

    /**
     * The stored token was ROTATED in place: still a single invitations row,
     * carrying a fresh sha256 differing from $beforeInvitation's, with the 7-day expiry
     * reset from now (±10s).
     */
    protected function assertTokenRotated(Invitation $beforeInvitation): void
    {
        $afterInvitation = Invitation::query()->whereKey($beforeInvitation->getKey())->sole();

        $this->assertNotSame($beforeInvitation->token_hash, $afterInvitation->token_hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $afterInvitation->token_hash);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $afterInvitation->expires_at->getTimestamp(), 10);
        $this->assertDatabaseCount('invitations', 1);
    }

    /**
     * Exactly one NEW InvitationMail rode the resend (two queued total with the
     * arrange invite), addressed to $email, its plaintext distinct from the
     * first mail's and sha256-matching the ROTATED stored hash (D3) — the new
     * link works; the old one cannot.
     */
    protected function assertResendMailQueued(string $email): void
    {
        Mail::assertQueued(InvitationMail::class, 2);

        $plaintexts = [];
        Mail::assertQueued(InvitationMail::class, function (InvitationMail $invitationMail) use ($email, &$plaintexts): bool {
            $this->assertTrue($invitationMail->hasTo($email));
            $this->assertMatchesRegularExpression('/token=[A-Za-z0-9]{40}/', $invitationMail->acceptUrl());
            $plaintexts[] = $invitationMail->plaintextToken;

            return true;
        });

        $rotatedHash = Invitation::query()->where('email', $email)->sole()->token_hash;
        $this->assertContains($rotatedHash, array_map(fn (string $token): string => hash('sha256', $token), $plaintexts));
        $this->assertCount(2, array_unique($plaintexts));
    }

    /**
     * The rotation was event-sourced (amendment R — a direct read-model write
     * must fail this): one UserInvitationResent stored event whose payload
     * matches the rotated row and $resentBy verbatim.
     */
    protected function assertInvitationResentEventRecorded(string $resentBy): void
    {
        $invitation = Invitation::query()->sole();

        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('event_class', UserInvitationResent::class)
            ->where('event_properties->membershipId', $invitation->getKey())
            ->where('event_properties->tokenHash', $invitation->token_hash)
            ->where('event_properties->resentBy', $resentBy)
            ->count());
    }
}
