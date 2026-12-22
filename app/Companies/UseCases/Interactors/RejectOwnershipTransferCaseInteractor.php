<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Database\DeadlockException;
use App\Foundation\Database\LockContention;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\UseCases\Commands\RejectOwnershipTransferCaseCommand;
use App\Companies\Exceptions\OwnershipTransferCaseAlreadyClosedException;

/**
 * A platform admin rejects an ownership-transfer case (UC-1-128; slice-11R
 * spec §5): a plain write that closes the case with its reason on the record
 * and never touches company or membership state.
 */
class RejectOwnershipTransferCaseInteractor
{
    public function execute(RejectOwnershipTransferCaseCommand $rejectOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        try {
            return $this->executeLocked($rejectOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin);
        } catch (DeadlockException $deadlockException) {
            throw new OwnershipTransferContentionException($deadlockException);
        } catch (QueryException $queryException) {
            throw LockContention::caused($queryException)
                ? new OwnershipTransferContentionException($queryException)
                : $queryException;
        }
    }

    protected function executeLocked(RejectOwnershipTransferCaseCommand $rejectOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        return DB::transaction(function () use ($rejectOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin): OwnershipTransferCase {
            $ownershipTransferCase = OwnershipTransferCase::query()
                ->lockForUpdate()
                ->findOrFail($rejectOwnershipTransferCaseCommand->caseId);

            $rejectableStates = [OwnershipTransferCaseStatus::Open, OwnershipTransferCaseStatus::Verified];
            if (! in_array($ownershipTransferCase->status, $rejectableStates, true)) {
                throw new OwnershipTransferCaseAlreadyClosedException($ownershipTransferCase->status);
            }

            $ownershipTransferCase->update([
                'status' => OwnershipTransferCaseStatus::Closed,
                'closed_outcome' => OwnershipTransferCaseOutcome::Rejected,
                'rejection_reason' => $rejectOwnershipTransferCaseCommand->reason,
                'rejection_reason_code' => $rejectOwnershipTransferCaseCommand->reasonCode,
            ]);

            $this->recordCaseRejected($ownershipTransferCase, $platformAdmin, $requestOrigin);

            return $ownershipTransferCase;
        });
    }

    protected function recordCaseRejected(OwnershipTransferCase $ownershipTransferCase, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $ownershipTransferCase->company_id,
            'stored_event_id' => null,
            'event_class' => 'OwnershipTransferCaseRejected',
            'subject_type' => AuditSubjectType::OwnershipTransferCase,
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => AuditAction::CaseRejected,
            'description' => 'Platform admin rejected an ownership-transfer case.',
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
