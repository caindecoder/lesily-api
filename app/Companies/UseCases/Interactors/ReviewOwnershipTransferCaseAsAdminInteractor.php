<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;

/**
 * The admin case detail read (UC-1-127): one cross-tenant case plus ONE
 * audit row, written in the same transaction as the read — an audit failure
 * vetoes the read (no read without evidence, slice-11R spec §4). The find
 * precedes the audit write: no evidence row for a read that didn't happen
 * (ReviewInvoiceAsAdminInteractor ordering).
 */
class ReviewOwnershipTransferCaseAsAdminInteractor
{
    public function execute(string $caseId, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        return DB::transaction(function () use ($caseId, $platformAdmin, $requestOrigin): OwnershipTransferCase {
            $ownershipTransferCase = OwnershipTransferCase::query()->findOrFail($caseId);

            $this->recordCaseRead($ownershipTransferCase, $platformAdmin, $requestOrigin);

            return $ownershipTransferCase;
        });
    }

    protected function recordCaseRead(OwnershipTransferCase $ownershipTransferCase, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'company_id' => $ownershipTransferCase->company_id,
            'stored_event_id' => null,
            'event_class' => 'OwnershipTransferCaseViewed',
            'subject_type' => AuditSubjectType::OwnershipTransferCase,
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => AuditAction::CaseViewed,
            'description' => 'Platform admin viewed an ownership-transfer case.',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->boundedUserAgent(),
            'request_id' => $requestOrigin->boundedRequestId(),
            'metadata' => null,
            'recorded_at' => now(),
        ]);
    }
}
