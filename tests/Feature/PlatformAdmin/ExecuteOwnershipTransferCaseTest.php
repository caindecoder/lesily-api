<?php

namespace Tests\Feature\PlatformAdmin;

use Closure;
use PDOException;
use App\Models\User;
use RuntimeException;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use App\Companies\Entities\CompanyUser;
use App\Companies\Enums\TransferSource;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\Events\CompanyOwnershipTransferred;
use App\Companies\Exceptions\StaleOwnershipException;
use App\Companies\Exceptions\TargetNotMemberException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Feature\Foundation\InteractsWithQueuedReactors;
use App\Companies\Exceptions\SelfTransferBlockedException;
use App\Foundation\Notifications\Mail\SystemNotificationMail;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\UseCases\Commands\TransferCompanyOwnershipCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\Exceptions\OwnershipTransferCaseNotVerifiedException;
use App\Companies\UseCases\Commands\ExecuteOwnershipTransferCaseCommand;
use App\Companies\UseCases\Interactors\TransferCompanyOwnershipInteractor;
use App\Companies\UseCases\Interactors\ExecuteOwnershipTransferCaseInteractor;

class ExecuteOwnershipTransferCaseTest extends OwnershipTransferCasesTestCase
{
    use InteractsWithQueuedReactors;

    // Sad
    #[Test]
    public function when_the_case_is_unknown_then_it_is_refused_and_no_execution_is_recorded(): void
    {
        // Given a verified case that is not the one asked for
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        try {
            // When staff execute an id no case has
            $this->executeCase('0198f0a1-0000-7000-8000-000000000000');
            $this->fail('An unknown case was executed.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then no case is found and nothing moved
            $this->assertRefusedAsUnknownCase($modelNotFoundException);
            $this->assertNothingExecuted($ownershipTransferCase, $this->owner);
        }
    }

    #[Test]
    public function when_the_case_id_is_not_a_uuid_then_execution_is_refused_as_invalid(): void
    {
        // Given a case reference that is not a UUID
        $caseId = 'not-a-uuid';

        try {
            // When staff execute it
            $this->executeCase($caseId);
            $this->fail('The case was executed.');
        } catch (ValidationException $validationException) {
            // Then the reference is refused and nothing is audited
            $this->assertFieldRefused($validationException, 'caseId', 'The case id field must be a valid UUID.');
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
        }
    }

    #[Test]
    #[DataProvider('nonVerifiedCaseProvider')]
    public function when_the_case_is_not_verified_then_the_execution_is_refused_with_the_current_state_named(string $fixture, string $stateName): void
    {
        // Given a case that is not verified, naming Contoso's member, whom only its state keeps from taking over
        $ownershipTransferCase = match ($fixture) {
            'open' => $this->anOpenCaseFor($this->company, $this->member),
            'closedExecuted' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Executed, $this->member),
            'closedRejected' => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected, $this->member),
            default => $this->fail('Unknown case fixture token: '.$fixture),
        };

        try {
            // When staff execute it
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (OwnershipTransferCaseNotVerifiedException $ownershipTransferCaseNotVerifiedException) {
            // Then the refusal names the case's state and nothing moved
            $this->assertSame('Only a verified ownership-transfer case can be executed; this case is '.$stateName.'.', $ownershipTransferCaseNotVerifiedException->getMessage());
            $this->assertNothingExecuted($ownershipTransferCase, $this->owner);
        }
    }

    #[Test]
    public function when_the_case_is_unverified_and_the_member_is_gone_then_the_state_refusal_wins(): void
    {
        // Given an open case whose proposed owner has left, so both checks would refuse
        $ownershipTransferCase = $this->anOpenCaseFor($this->company, $this->member);
        $this->softDeleteMembership($this->company, $this->member);

        try {
            // When staff execute it
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (OwnershipTransferCaseNotVerifiedException|TargetNotMemberException $refusal) {
            // Then the case's state is the reason given
            $this->assertInstanceOf(OwnershipTransferCaseNotVerifiedException::class, $refusal);
            $this->assertNothingExecuted($ownershipTransferCase, $this->owner);
        }
    }

    #[Test]
    public function when_the_recorded_new_owner_is_no_longer_an_active_member_then_the_execution_is_refused(): void
    {
        // Given a verified case naming Contoso's member, who has since left
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->softDeleteMembership($this->company, $this->member);

        try {
            // When staff execute it
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (TargetNotMemberException $targetNotMemberException) {
            // Then the person is refused and the case stays verified
            $this->assertSame(self::NOT_A_MEMBER, $targetNotMemberException->getMessage());
            $this->assertNothingExecuted($ownershipTransferCase, $this->owner);
        }
    }

    #[Test]
    public function when_ownership_moved_after_the_case_was_opened_then_the_execution_is_refused(): void
    {
        // Given a verified case opened under Contoso's owner, who has since handed over to the admin
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->handContosoToTheAdmin();

        try {
            // When staff execute it
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (StaleOwnershipException $staleOwnershipException) {
            // Then it is refused as out of date and the case stays verified
            $this->assertSame('Company ownership changed while this request was in flight.', $staleOwnershipException->getMessage());
            $this->assertNothingExecuted($ownershipTransferCase, $this->admin);
        }
    }

    #[Test]
    public function when_ownership_moved_and_the_member_is_gone_then_the_stale_refusal_wins(): void
    {
        // Given a verified case whose recorded owner handed over and whose new owner left, so both checks would refuse
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->handContosoToTheAdmin();
        $this->softDeleteMembership($this->company, $this->member);

        try {
            // When staff execute it
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (StaleOwnershipException|TargetNotMemberException $refusal) {
            // Then the moved ownership is the reason given
            $this->assertInstanceOf(StaleOwnershipException::class, $refusal);
            $this->assertNothingExecuted($ownershipTransferCase, $this->admin);
        }
    }

    #[Test]
    public function when_the_verified_case_names_the_current_owner_then_the_execution_is_refused_as_a_self_transfer(): void
    {
        // Given a verified case naming the person who already owns Contoso
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->owner);

        try {
            // When staff execute it
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (SelfTransferBlockedException $selfTransferBlockedException) {
            // Then it is refused as a transfer to oneself and the case stays verified
            $this->assertSame('Ownership cannot be transferred to the current Owner.', $selfTransferBlockedException->getMessage());
            $this->assertNothingExecuted($ownershipTransferCase, $this->owner);
        }
    }

    #[Test]
    public function when_a_carried_out_case_is_executed_again_then_it_is_refused_and_the_transfer_happened_once(): void
    {
        // Given a case staff already executed
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->executeCase($ownershipTransferCase->getKey());

        try {
            // When staff execute it again
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed twice.');
        } catch (OwnershipTransferCaseNotVerifiedException $ownershipTransferCaseNotVerifiedException) {
            // Then the second is refused as closed and the transfer happened once
            $this->assertSame('Only a verified ownership-transfer case can be executed; this case is closed.', $ownershipTransferCaseNotVerifiedException->getMessage());
            $this->assertExecutedExactlyOnce($ownershipTransferCase);
        }
    }

    /**
     * @param  array{sqlstate: string, code: int, message: string}  $failure
     */
    #[Test]
    #[DataProvider('provideLockFights')]
    public function when_the_execution_hits_lock_contention_then_it_is_refused_as_a_conflict(array $failure): void
    {
        // Given a verified case, and the case's own last write dying as the driver reports a lost lock
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->onTheCaseExecutedRow(fn () => throw $this->syntheticQueryException($failure));

        try {
            // When staff execute the case
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (OwnershipTransferContentionException|PDOException $refusal) {
            // Then it is refused as a lost lock fight that keeps its cause
            $this->assertLostToALockFight($refusal, $failure);
        }
    }

    #[Test]
    public function when_another_database_failure_hits_the_execution_then_it_is_passed_on_unchanged(): void
    {
        // Given a verified case, and the case's own last write dying on a duplicate key
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $queryException = $this->aDuplicateKeyFailure();
        $this->onTheCaseExecutedRow(fn () => throw $queryException);

        try {
            // When staff execute the case
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (OwnershipTransferContentionException|QueryException $refusal) {
            // Then the very same failure comes out
            $this->assertSame($queryException, $refusal);
        }
    }

    #[Test]
    public function when_the_audit_write_fails_then_the_whole_execution_rolls_back(): void
    {
        // Given a verified case, and its last audit write failing after the row is inserted
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->onTheCaseExecutedRow(fn () => throw new RuntimeException('induced audit failure'));

        try {
            // When staff execute the case
            $this->executeCase($ownershipTransferCase->getKey());
            $this->fail('The case was executed.');
        } catch (RuntimeException $runtimeException) {
            // Then the transfer, the event, the close and every audit row are rolled back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
            $this->assertNothingExecuted($ownershipTransferCase, $this->owner);
        }
    }

    // Edge
    #[Test]
    public function when_the_incoming_owner_has_no_emergency_contact_then_the_execution_still_completes(): void
    {
        // Given a verified case whose incoming owner has no emergency contact
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When staff execute it
        $executedOwnershipTransferCase = $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->executeCase($ownershipTransferCase->getKey()));

        // Then the case is closed and the member owns Contoso
        $this->assertSame('closed', $executedOwnershipTransferCase->status->value);
        $this->assertSame($this->member->getKey(), $this->company->refresh()->owner_id);
    }

    #[Test]
    public function when_a_routine_transfer_preceded_the_case_then_the_closed_case_cites_its_own_transfer_event(): void
    {
        // Given Contoso's owner already handed over to the admin, and a case verified afterwards for the member
        app(TransferCompanyOwnershipInteractor::class)->execute(
            TransferCompanyOwnershipCommand::validateAndCreate([
                'company' => $this->company,
                'newOwnerUserId' => $this->admin->getKey(),
                'transferredBy' => $this->owner,
                'source' => TransferSource::SelfService,
            ]),
            $this->owner->getKey(),
            new RequestOrigin(null, null, null),
        );
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company->refresh(), $this->member);

        // When staff execute the case
        $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->executeCase($ownershipTransferCase->getKey()));

        // Then the closed case cites its own transfer, not the earlier one
        $this->assertClosedCaseCitesItsOwnTransferEvent($ownershipTransferCase);
    }

    #[Test]
    public function when_another_companys_verified_case_stands_beside_then_only_the_named_case_and_company_move(): void
    {
        // Given another company with its own owner, member and verified case, and then Contoso's
        $otherCompany = $this->aCompanyOwnedByAMember(Company::factory());
        $otherOwnershipTransferCase = $this->aVerifiedCaseFor($otherCompany, $this->aCompanyMember($otherCompany));
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When staff execute Contoso's case
        $executedOwnershipTransferCase = $this->expectingNoRefusal(fn (): OwnershipTransferCase => $this->executeCase($ownershipTransferCase->getKey()));

        // Then Contoso's case is the one carried out, and the other case and company are as they were
        $this->assertTrue($executedOwnershipTransferCase->is($ownershipTransferCase));
        $this->assertSame($this->member->getKey(), $this->company->refresh()->owner_id);
        $this->assertCaseAndOwnerUnchanged($otherOwnershipTransferCase, $otherCompany);
    }

    #[Test]
    public function when_a_case_is_executed_then_the_decision_is_made_under_the_case_row_lock(): void
    {
        // Given a verified case
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When staff execute it with every statement recorded
        $capture = $this->recordedQueriesDuring(fn (): OwnershipTransferCase => $this->executeCase($ownershipTransferCase->getKey()));

        // Then the case row is read under its lock before it is changed
        $this->assertCaseDecidedUnderItsRowLock($capture);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_execution_keeps_them_cut_to_size(): void
    {
        // Given a verified case
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);

        // When staff execute it from a browser whose name and request id are 300 characters each
        $this->executeCase($ownershipTransferCase->getKey(), $this->oversizedStaffOrigin());

        // Then the execution is recorded with both cut to the column's size
        $this->assertStaffRowKeptCutToSize(AuditAction::CaseExecuted);
    }

    // Happy
    #[Test]
    public function when_staff_execute_a_verified_case_then_both_role_changes_are_audited_as_lesily_support(): void
    {
        // Given a verified case naming an HR officer of Contoso
        $newOwner = $this->aCompanyMember($this->company, 'hr_officer');
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $newOwner);
        Queue::fake();

        // When staff execute it
        $this->executeCase($ownershipTransferCase->getKey());

        // Then both role changes are recorded, owner to admin and HR officer to owner, as Lesily support
        $this->assertRoleChangeAudited($this->staffOrigin(), $this->pivotOf($ownershipTransferCase, $this->owner), 'owner');
        $this->assertRoleChangeAudited($this->staffOrigin(), $this->pivotOf($ownershipTransferCase, $newOwner), 'hr_officer');
        $this->assertSame(2, AuditEntry::query()->where('action', AuditAction::RoleChanged)->count());
        $this->assertEveryRowActedBy(AuditAction::RoleChanged, $this->platformAdmin, 'platform_super_admin');
    }

    #[Test]
    public function when_staff_execute_a_verified_case_then_the_ownership_moves_whole(): void
    {
        // Given a verified case naming Contoso's member, who has an emergency contact, and the clock an hour on and stopped
        Mail::fake();
        $this->company->users()->updateExistingPivot($this->member->getKey(), [
            'emergency_contact_name' => 'Sam Perera',
            'emergency_contact_email' => 'sam@example.com',
        ]);
        $ownershipTransferCase = $this->aVerifiedCaseFor($this->company, $this->member);
        $this->travel(1)->hours();
        Queue::fake();

        // When staff execute it
        $this->executeCase($ownershipTransferCase->getKey());

        // Then the event, the swap, the closed case and the audit row land whole, and only the new owner is told
        $eventId = $this->assertAdminTransferRecorded($ownershipTransferCase);
        $this->assertOwnershipMovedByCase($ownershipTransferCase);
        $this->assertCaseClosedExecuted($ownershipTransferCase, $eventId);
        $this->assertExecutionAudited($ownershipTransferCase, $eventId);
        $this->runQueuedHandlersFor(CompanyOwnershipTransferred::class);
        $this->assertOnlyNewOwnerNotifiedOfCase();
    }

    protected function executeCase(string $caseId, ?RequestOrigin $requestOrigin = null): OwnershipTransferCase
    {
        return app(ExecuteOwnershipTransferCaseInteractor::class)->execute(
            ExecuteOwnershipTransferCaseCommand::validateAndCreate(['caseId' => $caseId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    /**
     * The case is as it was arranged, no transfer event or audit row was written,
     * $owner still owns the company, and nobody else holds the owner role there.
     */
    protected function assertNothingExecuted(OwnershipTransferCase $ownershipTransferCase, User $owner): void
    {
        $this->assertCaseUnchanged($ownershipTransferCase);

        $this->assertSame(0, LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipTransferred::class)
            ->count());

        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);

        $this->assertSame($owner->getKey(), Company::query()->whereKey($ownershipTransferCase->company_id)->sole()->owner_id);

        $this->assertSame(0, CompanyUser::query()
            ->where('company_id', $ownershipTransferCase->company_id)
            ->where('role_id', $this->seededRole('owner')->getKey())
            ->where('user_id', '!=', $owner->getKey())
            ->withTrashed()
            ->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonVerifiedCaseProvider(): array
    {
        return [
            'still open' => ['open', 'open'],
            'closed executed' => ['closedExecuted', 'closed'],
            'closed rejected' => ['closedRejected', 'closed'],
        ];
    }

    /**
     * Contoso's owner column and both roles as a finished hand-over leaves them.
     */
    protected function handContosoToTheAdmin(): void
    {
        $this->company->update(['owner_id' => $this->admin->getKey()]);
        $this->company->users()->updateExistingPivot($this->owner->getKey(), ['role_id' => $this->seededRole('admin')->getKey()]);
        $this->company->users()->updateExistingPivot($this->admin->getKey(), ['role_id' => $this->seededRole('owner')->getKey()]);
    }

    protected function assertExecutedExactlyOnce(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertSame(1, LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipTransferred::class)
            ->count());
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 3);
        $this->assertSame(1, AuditEntry::query()->where('action', AuditAction::CaseExecuted)->count());
        $this->assertDatabaseHas('ownership_transfer_cases', ['id' => $ownershipTransferCase->getKey(), 'status' => 'closed', 'closed_outcome' => 'executed']);
    }

    /**
     * Runs $failure once the case's own audit row is inserted — the last write,
     * after the transfer's two role rows.
     */
    protected function onTheCaseExecutedRow(Closure $failure): void
    {
        AuditEntry::created(function (AuditEntry $auditEntry) use ($failure): void {
            if ($auditEntry->action === AuditAction::CaseExecuted) {
                $failure();
            }
        });
    }

    protected function assertClosedCaseCitesItsOwnTransferEvent(OwnershipTransferCase $ownershipTransferCase): void
    {
        $ownEloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipTransferred::class)
            ->where('event_properties->caseId', $ownershipTransferCase->getKey())
            ->sole();
        $routineEloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipTransferred::class)
            ->whereNull('event_properties->caseId')
            ->sole();

        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertSame((int) $ownEloquentStoredEvent->getKey(), $freshOwnershipTransferCase->transfer_event_id);
        $this->assertNotSame((int) $routineEloquentStoredEvent->getKey(), $freshOwnershipTransferCase->transfer_event_id);
        $this->assertSame('admin', $ownEloquentStoredEvent->event_properties['source']);
    }

    protected function assertCaseAndOwnerUnchanged(OwnershipTransferCase $ownershipTransferCase, Company $company): void
    {
        $this->assertCaseUnchanged($ownershipTransferCase);
        $this->assertSame($company->owner_id, Company::query()->whereKey($company->getKey())->sole()->owner_id);
    }

    protected function pivotOf(OwnershipTransferCase $ownershipTransferCase, User $user): CompanyUser
    {
        return CompanyUser::query()
            ->where('company_id', $ownershipTransferCase->company_id)
            ->where('user_id', $user->getKey())
            ->withTrashed()
            ->sole();
    }

    /**
     * One transfer event names this case, from Contoso's owner to its member,
     * by the staff person, as an admin transfer; its id is returned.
     */
    protected function assertAdminTransferRecorded(OwnershipTransferCase $ownershipTransferCase): int
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('meta_data->company_id', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipTransferred::class)
            ->where('event_properties->caseId', $ownershipTransferCase->getKey())
            ->sole();

        $this->assertSame($this->owner->getKey(), $eloquentStoredEvent->event_properties['previousOwnerUserId']);
        $this->assertSame($this->member->getKey(), $eloquentStoredEvent->event_properties['newOwnerUserId']);
        $this->assertSame($this->platformAdmin->getKey(), $eloquentStoredEvent->event_properties['transferredBy']);
        $this->assertSame('admin', $eloquentStoredEvent->event_properties['source']);

        return (int) $eloquentStoredEvent->getKey();
    }

    /**
     * The member owns Contoso in its column and in their role; the old owner stays as an active admin.
     */
    protected function assertOwnershipMovedByCase(OwnershipTransferCase $ownershipTransferCase): void
    {
        $this->assertSame($this->member->getKey(), $this->company->refresh()->owner_id);
        $this->assertSame($this->seededRole('owner')->getKey(), $this->pivotOf($ownershipTransferCase, $this->member)->role_id);

        $companyUser = $this->pivotOf($ownershipTransferCase, $this->owner);
        $this->assertSame($this->seededRole('admin')->getKey(), $companyUser->role_id);
        $this->assertNull($companyUser->deleted_at);
    }

    /**
     * The case is closed as executed, by whom and when, citing the transfer's
     * event, with who verified it and when left as they were.
     */
    protected function assertCaseClosedExecuted(OwnershipTransferCase $ownershipTransferCase, int $transferEventId): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);

        $this->assertSame(['closed', 'executed'], [$freshOwnershipTransferCase->status->value, $freshOwnershipTransferCase->closed_outcome?->value]);
        $this->assertSame([$this->platformAdmin->getKey(), now()->toDateTimeString()], [$freshOwnershipTransferCase->executed_by, $freshOwnershipTransferCase->executed_at?->toDateTimeString()]);
        $this->assertSame($transferEventId, $freshOwnershipTransferCase->transfer_event_id);
        $this->assertSame([$ownershipTransferCase->verified_by, $ownershipTransferCase->verified_at?->toDateTimeString()], [$freshOwnershipTransferCase->verified_by, $freshOwnershipTransferCase->verified_at?->toDateTimeString()]);
    }

    protected function assertExecutionAudited(OwnershipTransferCase $ownershipTransferCase, int $transferEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 3);
        $this->assertCaseActionAudited($ownershipTransferCase, $this->staffOrigin(), [
            'event_class' => 'CompanyOwnershipTransferred',
            'action' => 'case_executed',
            'description' => 'Platform admin executed a verified ownership-transfer case.',
            'stored_event_id' => $transferEventId,
            'severity' => 'critical',
        ]);
    }

    /**
     * One notification exists, the new owner's, naming Contoso, with its email queued to them.
     */
    protected function assertOnlyNewOwnerNotifiedOfCase(): void
    {
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $this->member->getKey(),
            'company_id' => $this->company->getKey(),
            'data->notification_type' => 'ownership_received',
            'data->company_name' => $this->company->name,
        ]);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(SystemNotificationMail::class, fn (SystemNotificationMail $systemNotificationMail): bool => $systemNotificationMail->hasTo($this->member->email));
    }
}
