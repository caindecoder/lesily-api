<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\UseCases\Commands\OpenOwnershipTransferCaseCommand;

/**
 * A platform admin puts a support-assisted ownership handover on the record
 * (UC-1-140; slice-11R spec §4). The case row and its audit row share ONE
 * transaction — an audit failure vetoes the open (the Minimal Guarantee:
 * a case exists only alongside its evidence). This is deliberately stricter
 * than the invoice-review precedent, whose read-side audit write is
 * transaction-free observation.
 */
class OpenOwnershipTransferCaseInteractor
{
    public function execute(OpenOwnershipTransferCaseCommand $openOwnershipTransferCaseCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        return DB::transaction(function () use ($openOwnershipTransferCaseCommand, $platformAdmin, $requestOrigin): OwnershipTransferCase {
            $ownershipTransferCase = OwnershipTransferCase::query()->create([
                'company_id' => $openOwnershipTransferCaseCommand->company->getKey(),
                'expected_owner_user_id' => $openOwnershipTransferCaseCommand->company->owner_id,
                'status' => OwnershipTransferCaseStatus::Open,
                'new_owner_user_id' => $openOwnershipTransferCaseCommand->newOwnerUser?->getKey(),
                'requested_context' => $openOwnershipTransferCaseCommand->requestedContext,
            ]);

            $this->recordCaseOpened($ownershipTransferCase, $platformAdmin, $requestOrigin);

            return $ownershipTransferCase;
        });
    }

    protected function recordCaseOpened(OwnershipTransferCase $ownershipTransferCase, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $ownershipTransferCase->company_id,
            'stored_event_id' => null,
            'event_class' => 'OwnershipTransferCaseOpened',
            'subject_type' => AuditSubjectType::OwnershipTransferCase,
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => AuditAction::CaseOpened,
            'description' => 'Platform admin opened an ownership-transfer case.',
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
