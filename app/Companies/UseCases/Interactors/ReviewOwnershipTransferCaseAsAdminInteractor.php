<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseAsAdminCommand;

/**
 * The admin case detail read (UC-1-127): one cross-tenant case plus ONE
 * audit row, written in the same transaction as the read — an audit failure
 * vetoes the read (no read without evidence, slice-11R spec §4). The command's
 * cast loads the case before the transaction: an unknown id writes no row
 * (the ReviewInvoiceAsAdminInteractor shape).
 */
class ReviewOwnershipTransferCaseAsAdminInteractor
{
    public function execute(ReviewOwnershipTransferCaseAsAdminCommand $reviewOwnershipTransferCaseAsAdminCommand, User $platformAdmin, RequestOrigin $requestOrigin): OwnershipTransferCase
    {
        return DB::transaction(function () use ($reviewOwnershipTransferCaseAsAdminCommand, $platformAdmin, $requestOrigin): OwnershipTransferCase {
            $ownershipTransferCase = $reviewOwnershipTransferCaseAsAdminCommand->case->load('company.memberships.user:id,name');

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
            'severity' => 'info',
            'recorded_at' => now(),
        ]);
    }
}
