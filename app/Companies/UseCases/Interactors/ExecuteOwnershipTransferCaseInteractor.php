<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use App\Companies\Enums\TransferSource;
use Illuminate\Database\QueryException;
use Illuminate\Database\DeadlockException;
use App\Foundation\Database\LockContention;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\Events\CompanyOwnershipTransferred;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\Exceptions\OwnershipTransferContentionException;
use App\Companies\UseCases\Commands\TransferCompanyOwnershipCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Companies\Exceptions\OwnershipTransferCaseNotVerifiedException;
use App\Companies\UseCases\Commands\ExecuteOwnershipTransferCaseCommand;

/**
 * A platform admin executes a VERIFIED ownership-transfer case (UC-1-093;
 * slice-11R spec §4/§5): case-state guard first, then the routine path's own
 * locked re-validation via the composed transfer interactor, then the case
 * close and its audit row — all inside ONE transaction, so an audit failure
 * vetoes the swap, the event and the close together (the Minimal Guarantee).
 */
class ExecuteOwnershipTransferCaseInteractor
{
    public function __construct(private TransferCompanyOwnershipInteractor $transferCompanyOwnershipInteractor) {}

    public function execute(ExecuteOwnershipTransferCaseCommand $executeOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        try {
            return $this->executeLocked($executeOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin);
        } catch (DeadlockException $deadlockException) {
            throw new OwnershipTransferContentionException($deadlockException);
        } catch (QueryException $queryException) {
            throw LockContention::caused($queryException)
                ? new OwnershipTransferContentionException($queryException)
                : $queryException;
        }
    }

    protected function executeLocked(ExecuteOwnershipTransferCaseCommand $executeOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        return DB::transaction(function () use ($executeOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin): OwnershipTransferCase {
            $ownershipTransferCase = OwnershipTransferCase::query()
                ->lockForUpdate()
                ->findOrFail($executeOwnershipTransferCaseCommand->caseId);

            if ($ownershipTransferCase->status !== OwnershipTransferCaseStatus::Verified) {
                throw new OwnershipTransferCaseNotVerifiedException($ownershipTransferCase->status);
            }

            $company = Company::query()->findOrFail($ownershipTransferCase->company_id);

            $this->transferCompanyOwnershipInteractor->execute(TransferCompanyOwnershipCommand::from([
                'company' => $company,
                'newOwnerUserId' => $ownershipTransferCase->new_owner_user_id,
                'transferredBy' => $platformAdmin,
                'source' => TransferSource::Admin,
                'case' => $ownershipTransferCase,
            ]), $ownershipTransferCase->expected_owner_user_id, $requestOrigin);

            $ownershipTransferCase->update([
                'status' => OwnershipTransferCaseStatus::Closed,
                'closed_outcome' => OwnershipTransferCaseOutcome::Executed,
                'executed_at' => now(),
                'executed_by' => $platformAdmin->getKey(),
                'transfer_event_id' => $this->transferEventIdFor($ownershipTransferCase),
            ]);

            $this->recordCaseExecuted($ownershipTransferCase, $platformAdmin, $requestOrigin);

            return $ownershipTransferCase;
        });
    }

    /**
     * The id of the transfer event this call just persisted — read back
     * inside the same transaction by IDENTITY (aggregate + event class + the
     * case named in the payload), never by insert order: routine transfers
     * carry caseId NULL and a sibling case cites its OWN event, so sole()
     * fail-louds on anything but exactly this case's record.
     */
    protected function transferEventIdFor(OwnershipTransferCase $ownershipTransferCase): int
    {
        return LesilyStoredEvent::query()
            ->where('aggregate_uuid', $ownershipTransferCase->company_id)
            ->where('event_class', CompanyOwnershipTransferred::class)
            ->where('event_properties->caseId', $ownershipTransferCase->getKey())
            ->sole()
            ->getKey();
    }

    protected function recordCaseExecuted(OwnershipTransferCase $ownershipTransferCase, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $ownershipTransferCase->company_id,
            'stored_event_id' => $ownershipTransferCase->transfer_event_id,
            'event_class' => 'CompanyOwnershipTransferred',
            'subject_type' => AuditSubjectType::OwnershipTransferCase,
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => AuditAction::CaseExecuted,
            'description' => 'Platform admin executed a verified ownership-transfer case.',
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
