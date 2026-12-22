<?php

namespace Tests\Feature\Companies\Memberships;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Laravel\Sanctum\NewAccessToken;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Memberships\Entities\Invitation;
use App\Companies\Memberships\Events\UserRemovedFromCompany;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class RemoveMemberTest extends MembershipsTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    #[DataProvider('provideDeniedRemoveRoles')]
    public function when_actor_lacks_remove_permission_then_removal_is_denied(string $roleCode): void
    {
        // Given a member to remove and an actor whose role lacks users.remove
        [, $membershipId] = $this->aMembership($this->company, 'employee');
        $actor = $this->memberWithRole($roleCode);

        // When the actor attempts to remove the member
        $response = $this->removeMember($actor, $this->company, $membershipId);

        // Then the request is refused and the member is untouched
        $this->assertRefusedWith($response, Response::HTTP_FORBIDDEN, ApiErrorCode::RoleInsufficient);
        $this->assertMemberStillActive($membershipId);
    }

    #[Test]
    public function when_membership_id_is_unknown_then_removal_is_not_found(): void
    {
        // Given the company's admin

        // When
        $response = $this->removeMember($this->admin, $this->company, (string) Str::uuid7());

        // Then
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
    }

    #[Test]
    public function when_membership_belongs_to_another_company_then_removal_is_not_found(): void
    {
        // Given a member of company B and an admin acting in company A
        $otherCompany = Company::factory()->create();
        $this->aCompanyMember($otherCompany, 'admin');
        [, $membershipIdB] = $this->aMembership($otherCompany, 'employee');

        // When the company-A admin targets company B's membership id
        $response = $this->removeMember($this->admin, $this->company, $membershipIdB);

        // Then the company-scoped lookup hides it as not found
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertMemberStillActive($membershipIdB);
    }

    #[Test]
    public function when_membership_is_already_removed_then_removal_is_not_found(): void
    {
        // Given a membership that was already removed (soft-deleted pivot)
        $removedMembershipId = $this->aRemovedMembership($this->company, User::factory()->create());

        // When it is removed again
        $response = $this->removeMember($this->admin, $this->company, $removedMembershipId);

        // Then the SoftDeletes scope hides it — a member can't be removed twice
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
    }

    #[Test]
    public function when_target_is_still_a_pending_invitation_then_removal_is_not_found(): void
    {
        // Given an invitation whose UUID becomes the membership id on accept (D5b),
        // but no company_user pivot exists yet
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitationId = Invitation::query()
            ->where('company_id', $this->company->getKey())
            ->where('email', 'invitee@contoso.lk')
            ->sole()
            ->getKey();

        // When the pending invitation id is targeted
        $response = $this->removeMember($this->admin, $this->company, $invitationId);

        // Then there is no pivot to remove — not found
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
    }

    #[Test]
    public function when_actor_removes_their_own_membership_then_removal_is_blocked(): void
    {
        // Given
        $ownMembershipId = $this->membershipIdOf($this->company, $this->admin);

        // When the actor targets their own membership
        $response = $this->removeMember($this->admin, $this->company, $ownMembershipId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::SelfRemovalBlocked);
        $response->assertJsonPath('message', 'You cannot remove yourself. Ask another Owner/Admin.');
        $this->assertMemberStillActive($ownMembershipId);
    }

    #[Test]
    public function when_target_is_the_company_owner_then_removal_requires_ownership_transfer(): void
    {
        // Given
        $ownerMembershipId = $this->membershipIdOf($this->company, $this->owner);

        // When the admin targets the owner's membership
        $response = $this->removeMember($this->admin, $this->company, $ownerMembershipId);

        // Then the Owner is un-removable — ownership transfer required (R-A parity)
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::OwnerTransferRequired);
        $response->assertJsonPath('message', 'The company owner cannot be removed. Transfer ownership first.');
        $this->assertMemberStillActive($ownerMembershipId);
        $this->assertNotAudited(AuditAction::MemberRemoved);
    }

    #[Test]
    public function when_owner_removes_their_own_membership_then_self_block_takes_precedence(): void
    {
        // Given the company Owner — who satisfies BOTH 422 guards at once
        $ownMembershipId = $this->membershipIdOf($this->company, $this->owner);

        // When
        $response = $this->removeMember($this->owner, $this->company, $ownMembershipId);

        // Then the self-guard wins over the owner-target guard — locks the
        // interactor's guard ORDER as contract (self before owner; s112 parity)
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::SelfRemovalBlocked);
        $this->assertMemberStillActive($ownMembershipId);
    }

    #[Test]
    public function when_the_removal_cannot_be_audited_then_the_member_and_their_sessions_remain(): void
    {
        // Given Bob with a live session and an audit trail that refuses the removal's row
        [$member, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $newAccessToken = $this->aSessionFor($member);
        $this->failTheAuditTrail();

        // When the admin removes Bob
        $response = $this->removeMember($this->admin, $this->company, $membershipId);

        // Then the removal fails whole: Bob stays a member, his session still works, no event, no row
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertMemberStillActive($membershipId);
        $this->assertMemberSessionStands($member, $newAccessToken);
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', UserRemovedFromCompany::class)->count());
        $this->assertNotAudited(AuditAction::MemberRemoved);
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('contentionProvider')]
    public function when_the_removal_hits_lock_contention_then_it_is_refused_as_a_conflict(
        array $failure,
        int $expectedStatus,
        ApiErrorCode $apiErrorCode,
    ): void {
        // Given — a member to remove and a write inside the locked
        // transaction that dies the way the driver reports it
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->induceProjectorFailureFor(UserRemovedFromCompany::class, $this->syntheticQueryException($failure));

        // When — the admin removes the member
        $response = $this->removeMember($this->admin, $this->company, $membershipId);

        // Then — contention answers as a conflict; anything else passes through
        $this->assertRefusedWith($response, $expectedStatus, $apiErrorCode);
    }

    // Edge
    #[Test]
    public function when_a_removed_member_is_re_invited_then_the_same_membership_row_is_restored(): void
    {
        // Given a member removed through the endpoint (event-sourced soft-delete)
        [$member, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->removeMember($this->admin, $this->company, $membershipId)->assertNoContent();

        // When they are re-invited and accept while authenticated
        $token = $this->aPendingInvitation($this->company, $this->admin, 'bob@contoso.lk');
        $response = $this->acceptInvitation($token, [], $member);

        // Then the SAME pivot UUID comes back live (undelete-in-place, D5b) — the
        // real endpoint's removal leaves exactly the reusable soft-deleted state,
        // and no second row is minted
        $response->assertOk();
        $response->assertJsonPath('data.id', $membershipId);
        $this->assertMemberStillActive($membershipId);
        $this->assertSame(1, CompanyUser::withTrashed()
            ->where('company_id', $this->company->getKey())
            ->where('user_id', $member->getKey())
            ->count());
    }

    #[Test]
    public function when_a_member_is_removed_then_their_other_company_membership_remains(): void
    {
        // Given Bob is a member of company A AND company B
        [$member, $membershipIdA] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $otherCompany = Company::factory()->create();
        $this->aCompanyMember($otherCompany, 'admin');
        $this->attachMember($otherCompany, $member, $this->seededRole('employee'));
        $membershipIdB = $this->membershipIdOf($otherCompany, $member);

        // When Bob is removed from company A
        $this->removeMember($this->admin, $this->company, $membershipIdA)->assertNoContent();

        // Then only company A's pivot is soft-deleted — company B is untouched
        $this->assertMemberStillActive($membershipIdB);
    }

    #[Test]
    public function when_the_removal_reads_the_membership_it_will_write_then_it_locks_it(): void
    {
        // Given
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');

        // When
        $capture = $this->recordedQueriesDuring(
            fn () => $this->removeMember($this->admin, $this->company, $membershipId)->assertNoContent()
        );

        // Then
        $this->assertOwnerGuardDecidedUnderLock($capture, 'company_user');
    }

    // Happy
    #[Test]
    public function when_a_member_with_active_sessions_is_removed_then_their_sessions_are_revoked(): void
    {
        // Given a member with two active sessions
        [$member, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $newAccessToken = $this->aSessionFor($member, 'web');
        $this->aSessionFor($member, 'mobile');

        // When the member is removed
        $this->removeMember($this->admin, $this->company, $membershipId)->assertNoContent();

        // Then every one of their sessions is revoked — none authenticates
        $this->assertMemberSessionsRevoked($member, $newAccessToken);
    }

    #[Test]
    #[DataProvider('provideAuthorizedActors')]
    public function when_an_authorized_actor_removes_a_member_then_the_member_is_removed(string $actorRole): void
    {
        // Given a real accepted member (a genuine event stream — amendment R)
        $actor = $this->memberWithRole($actorRole);
        [$member, $membershipId] = $this->anAcceptedMembership($this->company, $actor, 'bob@contoso.lk');

        // When an authorized actor removes them
        $response = $this->removeMember($actor, $this->company, $membershipId);

        // Then the pivot is soft-deleted, the event is recorded, and they drop
        // off the roster
        $this->assertMemberRemoved($response, $actor, $membershipId);
        $this->assertRosterExcludes($this->viewMemberships($actor, $this->company), $member);
    }

    #[Test]
    public function when_an_authorized_actor_removes_a_member_then_the_removal_is_audited_with_their_role(): void
    {
        // Given a payroll officer of Contoso and an admin on a known device
        [, $membershipId] = $this->aMembership($this->company, 'payroll_officer');
        $this->fromADevice();

        // When the admin removes the payroll officer
        $response = $this->removeMember($this->admin, $this->company, $membershipId);

        // Then the removal is audited with the role they held, by the admin
        $response->assertNoContent();
        $this->assertRemovalAudited($this->deviceOriginOf($response), CompanyUser::withTrashed()->findOrFail($membershipId), 'payroll_officer');
        $this->assertActedBy(AuditAction::MemberRemoved, $this->admin, 'admin');
    }

    /**
     * Roles WITHOUT users.remove — only Owner/Admin hold it (matrix D4/D10;
     * hr_officer may invite/revoke-invitation but NOT remove members).
     *
     * @return array<string, array{0: string}>
     */
    public static function provideDeniedRemoveRoles(): array
    {
        return [
            'hr officer' => ['hr_officer'],
            'payroll officer' => ['payroll_officer'],
            'employee' => ['employee'],
            'auditor' => ['auditor'],
            'manager' => ['manager'],
        ];
    }

    protected function assertMemberSessionStands(User $member, NewAccessToken $newAccessToken): void
    {
        $this->assertTrue($member->tokens()->whereKey($newAccessToken->accessToken->getKey())->exists());

        Auth::forgetGuards();
        $this->withHeader('Authorization', "Bearer {$newAccessToken->plainTextToken}")
            ->getJson('/api/_test/authenticated-probe')
            ->assertOk();
    }

    /**
     * The removed member holds no session and a previously-valid token no longer
     * authenticates (D6 inline coarse account-level kill; forgetGuards forces a
     * fresh DB re-check — amendment P).
     */
    protected function assertMemberSessionsRevoked(User $member, NewAccessToken $newAccessToken): void
    {
        $this->assertSame(0, $member->tokens()->count());

        Auth::forgetGuards();
        $this->withHeader('Authorization', "Bearer {$newAccessToken->plainTextToken}")
            ->getJson('/api/_test/authenticated-probe')
            ->assertUnauthorized();
    }

    /**
     * Roles WITH users.remove (matrix D4/D10) — owner and admin only.
     *
     * @return array<string, array{0: string}>
     */
    public static function provideAuthorizedActors(): array
    {
        return [
            'owner' => ['owner'],
            'admin' => ['admin'],
        ];
    }

    /**
     * The member was removed the event-sourced way: 204, the company_user pivot
     * soft-deleted (deleted_at set), and exactly one UserRemovedFromCompany
     * stored event carries this membership + actor verbatim with the company_id
     * metadata (amendment R — a direct read-model write must fail this).
     */
    protected function assertMemberRemoved(TestResponse $response, User $actor, string $membershipId): void
    {
        $response->assertNoContent();

        $companyUser = CompanyUser::withTrashed()->whereKey($membershipId)->sole();
        $this->assertNotNull($companyUser->deleted_at);

        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('event_class', UserRemovedFromCompany::class)
            ->where('event_properties->membershipId', $membershipId)
            ->where('event_properties->removedBy', $actor->getKey())
            ->whereNotNull('event_properties->removedAt')
            ->where('company_id', $companyUser->company_id)
            ->count());
    }

    /**
     * The roster no longer lists $member — the removed member dropped off the
     * active-members read model.
     */
    protected function assertRosterExcludes(TestResponse $response, User $member): void
    {
        $response->assertOk();
        $this->assertNotContains($member->getKey(), $response->collect('data')->pluck('user.id')->all());
    }
}
