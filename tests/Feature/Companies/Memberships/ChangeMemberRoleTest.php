<?php

namespace Tests\Feature\Companies\Memberships;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Memberships\Entities\Invitation;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Companies\Memberships\Events\UserMembershipRoleChanged;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\Memberships\Exceptions\MembershipContentionException;

class ChangeMemberRoleTest extends MembershipsTestCase
{
    use FreeTierCompany;

    protected ?string $roleCode = 'hr_officer';

    protected string $fromRoleCode = 'employee';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    public function when_membership_is_unknown_then_change_is_refused_as_not_found(): void
    {
        // Given the company's admin

        // When
        $response = $this->changeRole($this->admin, $this->company, (string) Str::uuid7());

        // Then
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertNoRoleChangeRecorded();
    }

    #[Test]
    #[DataProvider('provideDeniedChangeRoleRoles')]
    public function when_actor_role_lacks_change_permission_then_change_is_refused(string $roleCode): void
    {
        // Given
        [, $membershipId] = $this->aMembership($this->company, 'employee');
        $actor = $this->memberWithRole($roleCode);

        // When
        $response = $this->changeRole($actor, $this->company, $membershipId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_FORBIDDEN, ApiErrorCode::RoleInsufficient);
        $this->assertMembershipRoleUnchanged($membershipId, $this->seededRole('employee'));
    }

    #[Test]
    public function when_membership_belongs_to_another_company_then_change_is_refused_as_not_found(): void
    {
        // Given
        $otherCompany = Company::factory()->create();
        $this->aCompanyMember($otherCompany, 'admin');
        [, $membershipIdB] = $this->aMembership($otherCompany, 'employee');

        // When
        $response = $this->changeRole($this->admin, $this->company, $membershipIdB);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertMembershipRoleUnchanged($membershipIdB, $this->seededRole('employee'));
    }

    #[Test]
    #[DataProvider('provideNonAssignableRoleCodes')]
    public function when_role_code_is_not_assignable_then_change_is_rejected(?string $roleCode, string $message): void
    {
        // Given
        [, $membershipId] = $this->aMembership($this->company, 'employee');
        $this->roleCode = $roleCode;

        // When
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then
        $this->assertValidationRejected($response, 'roleCode', $message);
        $this->assertMembershipRoleUnchanged($membershipId, $this->seededRole('employee'));
    }

    #[Test]
    public function when_target_membership_is_the_owners_then_change_is_refused_as_owner_transfer_required(): void
    {
        // Given
        $ownerMembershipId = $this->membershipIdOf($this->company, $this->owner);

        // When
        $response = $this->changeRole($this->admin, $this->company, $ownerMembershipId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::OwnerTransferRequired);
        $response->assertJsonPath('message', "The Owner's role can only be changed through an ownership transfer.");
        $this->assertMembershipRoleUnchanged($ownerMembershipId, $this->seededRole('owner'));
        $this->assertNotAudited(AuditAction::RoleChanged);
    }

    #[Test]
    public function when_actor_targets_their_own_membership_then_change_is_refused(): void
    {
        // Given
        $ownMembershipId = $this->membershipIdOf($this->company, $this->admin);

        // When
        $response = $this->changeRole($this->admin, $this->company, $ownMembershipId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::SelfRoleChangeBlocked);
        $response->assertJsonPath('message', 'You cannot change your own role. Ask another Owner/Admin.');
        $this->assertMembershipRoleUnchanged($ownMembershipId, $this->seededRole('admin'));
    }

    #[Test]
    public function when_actor_sends_their_own_current_role_to_their_own_membership_then_change_is_refused(): void
    {
        // Given an admin, and the admin role sent for the admin's own membership
        $ownMembershipId = $this->membershipIdOf($this->company, $this->admin);
        $this->roleCode = 'admin';

        // When
        $response = $this->changeRole($this->admin, $this->company, $ownMembershipId);

        // Then a role the admin already holds is still a change to their own role, so it is refused
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::SelfRoleChangeBlocked);
        $response->assertJsonPath('message', 'You cannot change your own role. Ask another Owner/Admin.');
        $this->assertMembershipRoleUnchanged($ownMembershipId, $this->seededRole('admin'));
    }

    #[Test]
    public function when_owner_targets_their_own_membership_then_self_block_wins(): void
    {
        // Given the company Owner — who satisfies BOTH 422 guards at once
        $ownMembershipId = $this->membershipIdOf($this->company, $this->owner);

        // When
        $response = $this->changeRole($this->owner, $this->company, $ownMembershipId);

        // Then the self-guard takes precedence over the owner-target guard —
        // locks the interactor's guard ORDER as contract (two distinct codes;
        // pr-test-analyzer IMPORTANT-1, s112)
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::SelfRoleChangeBlocked);
        $this->assertMembershipRoleUnchanged($ownMembershipId, $this->seededRole('owner'));
    }

    #[Test]
    public function when_target_membership_is_removed_then_change_is_refused_as_not_found(): void
    {
        // Given
        $removedMembershipId = $this->aRemovedMembership($this->company, User::factory()->create());

        // When
        $response = $this->changeRole($this->admin, $this->company, $removedMembershipId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertMembershipRoleUnchanged($removedMembershipId, $this->seededRole('employee'));
    }

    #[Test]
    public function when_target_is_still_a_pending_invitation_then_change_is_refused_as_not_found(): void
    {
        // Given an invitation whose UUID will become the membership id on accept
        // (D5b shared identity) — but no company_user row exists yet
        $this->aPendingInvitation($this->company, $this->admin, 'invitee@contoso.lk');
        $invitationId = Invitation::query()
            ->where('company_id', $this->company->getKey())
            ->where('email', 'invitee@contoso.lk')
            ->sole()
            ->getKey();

        // When
        $response = $this->changeRole($this->admin, $this->company, $invitationId);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertNoRoleChangeRecorded();
    }

    #[Test]
    public function when_the_projector_fails_mid_role_change_then_nothing_is_persisted(): void
    {
        // Given
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->induceProjectorFailureFor(UserMembershipRoleChanged::class);

        // When
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then — the transaction the lock row proves PRESENT rolls back whole:
        // zero stored events, role untouched (the T2-deferred atomicity half)
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertMembershipRoleUnchanged($membershipId, $this->seededRole('employee'));
    }

    #[Test]
    public function when_the_role_change_cannot_be_audited_then_the_role_is_unchanged(): void
    {
        // Given Bob, an employee, and an audit trail that refuses the change's row
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->failTheAuditTrail();

        // When the admin makes Bob an HR officer
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then the change fails whole: Bob's role, the stream and the trail unchanged
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertMembershipRoleUnchanged($membershipId, $this->seededRole('employee'));
        $this->assertNotAudited(AuditAction::RoleChanged);
    }

    #[Test]
    public function when_the_role_change_loses_contention_then_the_cause_and_family_message_survive(): void
    {
        // Given — a member to re-role and a lock-wait death inside the
        // locked transaction
        Exceptions::fake();
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->induceProjectorFailureFor(UserMembershipRoleChanged::class, $this->syntheticQueryException(
            ['sqlstate' => 'HY000', 'code' => 1205, 'message' => 'SQLSTATE[HY000]: General error: 1205'],
        ));

        // When — the admin changes the member's role
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then — the conflict speaks with the MEMBERSHIP family's voice and
        // the driver cause rides the reported exception into the log chain
        $this->assertRefusedWith($response, Response::HTTP_CONFLICT, ApiErrorCode::StateGuardViolation);
        $response->assertJsonPath('message', 'The change lost to a concurrent membership update. Please retry.');
        Exceptions::assertReported(
            fn (MembershipContentionException $membershipContentionException): bool => $membershipContentionException->getPrevious() instanceof QueryException
        );
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('contentionProvider')]
    public function when_the_role_change_hits_lock_contention_then_it_is_refused_as_a_conflict(
        array $failure,
        int $expectedStatus,
        ApiErrorCode $apiErrorCode,
    ): void {
        // Given — a member to re-role and a write inside the locked
        // transaction that dies the way the driver reports it
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->induceProjectorFailureFor(UserMembershipRoleChanged::class, $this->syntheticQueryException($failure));

        // When — the admin changes the member's role
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then — contention answers as a conflict; anything else passes through
        $this->assertRefusedWith($response, $expectedStatus, $apiErrorCode);
    }

    #[Test]
    public function when_the_member_is_removed_as_the_change_is_echoed_then_the_membership_is_not_found(): void
    {
        // Given — a member to re-role, removed by a concurrent request between
        // the role write and the response's roster-row echo
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->removeMembershipWhenEchoed();

        // When — the admin changes the member's role
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then — the echo reports the membership gone; the role change itself
        // stands on the removed row
        $this->assertRefusedWith($response, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
        $this->assertRoleChangeStoodOnRemovedMembership($membershipId, $this->seededRole('hr_officer'));
    }

    // Edge
    #[Test]
    public function when_the_new_role_is_the_role_already_held_then_nothing_is_recorded(): void
    {
        // Given the company's employee, and the employee role sent for them
        $membershipId = $this->membershipIdOf($this->company, $this->member);
        $this->roleCode = 'employee';

        // When the admin sends the role the employee already holds
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then the membership is returned as it is, and nothing changed, so nothing is recorded or audited
        $this->assertRoleChangeEnvelope($response, $this->seededRole('employee'), $membershipId);
        $this->assertMembershipRoleUnchanged($membershipId, $this->seededRole('employee'));
        $this->assertDatabaseCount('stored_events', self::READY_MADE_EVENTS);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_admin_changes_another_admins_role_then_change_succeeds(): void
    {
        // Given a second admin, promoted through the endpoint (arrange via the
        // real flow — aRevokedInvitation precedent)
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->roleCode = 'admin';
        $this->changeRole($this->admin, $this->company, $membershipId)->assertOk();

        // When the admin demotes the other admin (UC alt-4b — allowed; R-G s112:
        // no sole-admin guard, the immutable Owner is the escalation root)
        $this->roleCode = 'employee';
        $this->fromRoleCode = 'admin';
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then
        $this->assertRoleChangeEnvelope($response, $this->seededRole('employee'), $membershipId);
        $this->assertMembershipRoleChanged($membershipId, $this->admin, $this->seededRole('employee'));
    }

    #[Test]
    public function when_role_changes_then_target_permissions_reflect_immediately_on_next_request(): void
    {
        // Given an employee who cannot view the roster (employee lacks users.view)
        [$member, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->aConsentRecordedBy($member, $this->company);
        $this->assertRefusedWith(
            $this->viewMemberships($member, $this->company),
            Response::HTTP_FORBIDDEN,
            ApiErrorCode::RoleInsufficient
        );

        // When their role changes to HR Officer (which holds users.view)
        $this->changeRole($this->admin, $this->company, $membershipId)->assertOk();
        Auth::forgetGuards();

        // Then the very next request already runs under the new role — no stale
        // permission state (UC postcondition; no permission cache, OQ-1-035)
        $this->viewMemberships($member, $this->company)->assertOk();
    }

    #[Test]
    public function when_target_belongs_to_two_companies_then_only_current_company_role_changes(): void
    {
        // Given Bob is an employee in company A AND an admin in company B
        [$member, $membershipIdA] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $otherCompany = Company::factory()->create();
        $this->aCompanyMember($otherCompany, 'admin');
        $this->attachMember($otherCompany, $member, $this->seededRole('admin'));
        $membershipIdB = $this->membershipIdOf($otherCompany, $member);

        // When Bob's role changes in company A's context
        $response = $this->changeRole($this->admin, $this->company, $membershipIdA);

        // Then company A holds the new role and company B is untouched
        $this->assertRoleChangeEnvelope($response, $this->seededRole('hr_officer'), $membershipIdA);
        $this->assertMembershipRoleChanged($membershipIdA, $this->admin, $this->seededRole('hr_officer'));
        $this->assertMembershipRoleUnchanged($membershipIdB, $this->seededRole('admin'));
    }

    #[Test]
    public function when_the_role_change_reads_the_membership_it_will_write_then_it_locks_it(): void
    {
        // Given
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');

        // When
        $capture = $this->recordedQueriesDuring(
            fn () => $this->changeRole($this->admin, $this->company, $membershipId)->assertOk()
        );

        // Then
        $this->assertOwnerGuardDecidedUnderLock($capture, 'company_user');
    }

    // Happy
    #[Test]
    #[DataProvider('provideAllowedChangeRoleRoles')]
    public function when_authorized_actor_changes_member_role_then_role_is_updated(string $actorRole): void
    {
        // Given
        $actor = $this->memberWithRole($actorRole);
        [, $membershipId] = $this->anAcceptedMembership($this->company, $actor, 'bob@contoso.lk');

        // When
        $response = $this->changeRole($actor, $this->company, $membershipId);

        // Then
        $this->assertRoleChangeEnvelope($response, $this->seededRole('hr_officer'), $membershipId);
        $this->assertMembershipRoleChanged($membershipId, $actor, $this->seededRole('hr_officer'));
    }

    #[Test]
    public function when_an_authorized_actor_changes_a_role_then_the_change_is_audited_from_and_to(): void
    {
        // Given Bob, an employee of Contoso, and an admin on a known device
        [, $membershipId] = $this->anAcceptedMembership($this->company, $this->admin, 'bob@contoso.lk');
        $this->fromADevice();

        // When the admin makes Bob an HR officer
        $response = $this->changeRole($this->admin, $this->company, $membershipId);

        // Then the change is audited from employee to HR officer, by the admin
        $response->assertOk();
        $this->assertRoleChangeAudited($this->deviceOriginOf($response), CompanyUser::query()->findOrFail($membershipId), 'employee');
        $this->assertActedBy(AuditAction::RoleChanged, $this->admin, 'admin');
    }

    /**
     * Change the role of membership $membershipId as $actor acting in $company's
     * context — the new role rides the shared $this->roleCode field (the
     * RevokeInvitationTest $reason pattern; camelCase body key = invite parity).
     * A null roleCode omits the field entirely (the missing-body-field sad).
     */
    protected function changeRole(User $actor, Company $company, string $membershipId): TestResponse
    {
        Sanctum::actingAs($actor);

        return $this->patchJson(
            "/api/v1/memberships/{$membershipId}",
            $this->roleCode === null ? [] : ['roleCode' => $this->roleCode],
            ['X-Company-Context' => $company->getKey()]
        );
    }

    /**
     * No UserMembershipRoleChanged event was ever recorded — the sad path was
     * rejected before any state change (for sads with no target row to inspect).
     */
    protected function assertNoRoleChangeRecorded(): void
    {
        $this->assertSame(0, LesilyStoredEvent::query()
            ->where('event_class', UserMembershipRoleChanged::class)
            ->count());
    }

    /**
     * Roles WITHOUT users.change-role — only Owner/Admin hold it (matrix D4;
     * hr_officer may invite/revoke-invitation but NOT change roles).
     *
     * @return array<string, array{0: string}>
     */
    public static function provideDeniedChangeRoleRoles(): array
    {
        return [
            'hr officer' => ['hr_officer'],
            'payroll officer' => ['payroll_officer'],
            'employee' => ['employee'],
            'auditor' => ['auditor'],
            'manager' => ['manager'],
        ];
    }

    /**
     * The membership still holds $role and no UserMembershipRoleChanged event
     * was ever recorded for it — sad paths change nothing (the LD state-unchanged
     * discipline). withTrashed so removed-membership sads can assert too.
     */
    protected function assertMembershipRoleUnchanged(string $membershipId, Role $role): void
    {
        $companyUser = CompanyUser::withTrashed()->whereKey($membershipId)->sole();

        $this->assertSame($role->getKey(), $companyUser->role_id);
        $this->assertSame(0, LesilyStoredEvent::query()
            ->where('event_class', UserMembershipRoleChanged::class)
            ->where('event_properties->membershipId', $membershipId)
            ->count());
    }

    /**
     * Role codes the whitelist must reject — owner is never change-role-assignable
     * (ownership transfer only, R-A s112), platform_super_admin is not a company
     * role, manager is seeded is_assignable=false, unknown codes don't exist, and
     * a missing field fails required. The chunk-1 Enterprise custom-role gate is a
     * declared deferral (R-F s112) — this whitelist IS today's buildable edge.
     *
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function provideNonAssignableRoleCodes(): array
    {
        return [
            'owner' => ['owner', 'The selected role code is invalid.'],
            'platform super admin' => ['platform_super_admin', 'The selected role code is invalid.'],
            'manager' => ['manager', 'The selected role code is invalid.'],
            'unknown code' => ['ninja', 'The selected role code is invalid.'],
            'missing' => [null, 'The role code field is required.'],
        ];
    }

    /**
     * The role change landed on a membership removed before the response
     * echoed it: the trashed pivot holds $role under its removal stamp, and
     * exactly one UserMembershipRoleChanged stored event names it with $role.
     */
    protected function assertRoleChangeStoodOnRemovedMembership(string $membershipId, Role $role): void
    {
        $companyUser = CompanyUser::withTrashed()->whereKey($membershipId)->sole();

        $this->assertSame($role->getKey(), $companyUser->role_id);
        $this->assertNotNull($companyUser->deleted_at);
        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('event_class', UserMembershipRoleChanged::class)
            ->where('event_properties->membershipId', $membershipId)
            ->where('event_properties->toRoleId', $role->getKey())
            ->count());
    }

    /**
     * The 200 envelope carries the updated roster row: {data: MembershipResource}
     * for exactly $membershipId with the NEW role and the active status
     * (R-E s112 — no leaked pivot columns; the id pin guards findById's scope).
     */
    protected function assertRoleChangeEnvelope(TestResponse $response, Role $role, string $membershipId): void
    {
        $response->assertOk();
        $this->assertSame($membershipId, $response->json('data.id'));
        $this->assertSame([$role->code, $role->name], [$response->json('data.role.code'), $response->json('data.role.name')]);
        $this->assertSame('active', $response->json('data.status'));
    }

    /**
     * The role change landed the event-sourced way: company_user.role_id holds
     * $role AND exactly one UserMembershipRoleChanged stored event carries this
     * membership's from/to/changedBy verbatim with the company_id metadata
     * (amendment R — a direct read-model write must fail this). The from-role
     * rides the shared $this->fromRoleCode (§2.2 shared test data).
     */
    protected function assertMembershipRoleChanged(string $membershipId, User $changedBy, Role $role): void
    {
        $companyUser = CompanyUser::query()->whereKey($membershipId)->sole();

        $this->assertSame($role->getKey(), $companyUser->role_id);
        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('event_class', UserMembershipRoleChanged::class)
            ->where('event_properties->membershipId', $membershipId)
            ->where('event_properties->fromRoleId', $this->seededRole($this->fromRoleCode)->getKey())
            ->where('event_properties->toRoleId', $role->getKey())
            ->where('event_properties->changedBy', $changedBy->getKey())
            ->whereNotNull('event_properties->changedAt')
            ->where('company_id', $companyUser->company_id)
            ->count());
    }

    /**
     * Roles WITH users.change-role (matrix D4) — owner and admin only.
     *
     * @return array<string, array{0: string}>
     */
    public static function provideAllowedChangeRoleRoles(): array
    {
        return [
            'owner' => ['owner'],
            'admin' => ['admin'],
        ];
    }
}
