<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\CompanyUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\DeadlockException;
use App\Foundation\Database\LockContention;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\Exceptions\TargetNotMemberException;
use App\Companies\Aggregates\Company as CompanyAggregate;
use App\Companies\Events\CompanyOwnershipVerificationRecorded;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\Exceptions\OwnershipTransferCaseNotOpenException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\UseCases\Commands\VerifyOwnershipTransferCaseCommand;

/**
 * A platform admin records how the identity behind a support-assisted
 * handover was proven (UC-1-113; slice-11R spec §2/§4). The event, the case
 * stamp and the audit row land together or not at all — the audit row
 * references the stored event, never the notes, and the notes reach only the
 * case row.
 */
class VerifyOwnershipTransferCaseInteractor
{
    public function execute(VerifyOwnershipTransferCaseCommand $verifyOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        try {
            return $this->executeLocked($verifyOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin);
        } catch (DeadlockException $deadlockException) {
            throw new OwnershipTransferContentionException($deadlockException);
        } catch (QueryException $queryException) {
            throw LockContention::caused($queryException)
                ? new OwnershipTransferContentionException($queryException)
                : $queryException;
        }
    }

    protected function executeLocked(VerifyOwnershipTransferCaseCommand $verifyOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        return DB::transaction(function () use ($verifyOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin): OwnershipTransferCase {
            $ownershipTransferCase = OwnershipTransferCase::query()->lockForUpdate()->findOrFail($verifyOwnershipTransferCaseCommand->caseId);

            $this->guardCaseIsOpen($ownershipTransferCase);
            $this->guardTargetIsLiveMember($ownershipTransferCase, $verifyOwnershipTransferCaseCommand->newOwnerUserId);

            CompanyAggregate::retrieve($ownershipTransferCase->company_id)
                ->recordOwnershipVerification($verifyOwnershipTransferCaseCommand, $platformAdmin->getKey())
                ->persist();

            $verificationEventId = $this->verificationEventIdFor($ownershipTransferCase);

            $ownershipTransferCase->update([
                'status' => OwnershipTransferCaseStatus::Verified,
                'verified_at' => now(),
                'verified_by' => $platformAdmin->getKey(),
                'new_owner_user_id' => $verifyOwnershipTransferCaseCommand->newOwnerUserId,
                'verification_notes' => $verifyOwnershipTransferCaseCommand->notes,
                'verification_artefacts' => $verifyOwnershipTransferCaseCommand->artefactMetadata(),
                'verification_event_id' => $verificationEventId,
            ]);

            $this->recordCaseVerified($ownershipTransferCase, $platformAdmin, $requestOrigin);

            return $ownershipTransferCase;
        });
    }

    protected function guardCaseIsOpen(OwnershipTransferCase $ownershipTransferCase): void
    {
        if ($ownershipTransferCase->status !== OwnershipTransferCaseStatus::Open) {
            throw new OwnershipTransferCaseNotOpenException($ownershipTransferCase->status);
        }
    }

    /**
     * The incoming owner must hold a LIVE membership of the case's company
     * (UC-1-113 error flow 3c) — decided against the case row, never the
     * payload, so a membership elsewhere can never satisfy it.
     */
    protected function guardTargetIsLiveMember(OwnershipTransferCase $ownershipTransferCase, string $newOwnerUserId): void
    {
        $companyUser = CompanyUser::query()
            ->where('company_id', $ownershipTransferCase->company_id)
            ->where('user_id', $newOwnerUserId)
            ->first();

        if ($companyUser === null) {
            throw new TargetNotMemberException;
        }
    }

    /**
     * The id of the verification event this call just persisted — read back
     * inside the same transaction by IDENTITY (aggregate + event class + the
     * case named in the payload), never by insert order, and fail-loud via
     * sole(): a missing or ambiguous record rolls the whole verification
     * back rather than stamping an evidence chain with the wrong id.
     */
    protected function verificationEventIdFor(OwnershipTransferCase $ownershipTransferCase): int
    {
        return LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipVerificationRecorded::class)
            ->where('event_properties->caseId', $ownershipTransferCase->getKey())
            ->sole()
            ->getKey();
    }

    protected function recordCaseVerified(OwnershipTransferCase $ownershipTransferCase, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $ownershipTransferCase->company_id,
            'stored_event_id' => $ownershipTransferCase->verification_event_id,
            'event_class' => 'CompanyOwnershipVerificationRecorded',
            'subject_type' => AuditSubjectType::OwnershipTransferCase,
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => AuditAction::CaseVerified,
            'description' => 'Platform admin recorded identity verification on an ownership-transfer case.',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->boundedUserAgent(),
            'request_id' => $requestOrigin->boundedRequestId(),
            'metadata' => null,
            'severity' => 'critical',
            'recorded_at' => now(),
        ]);
    }
}
