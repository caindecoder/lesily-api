<?php

namespace App\Companies\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseStatus;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\UseCases\Commands\ReviewOwnershipTransferCaseQueueCommand;

/**
 * The admin case-queue read (UC-1-127): a deliberately cross-tenant page of
 * cases plus ONE audit row per page, written in the same transaction as the
 * read — an audit failure vetoes the read (no read without evidence,
 * slice-11R spec §4; stricter than the invoice precedent's transaction-free
 * observation). A list has no single subject, so the row is platform-level:
 * subject_id and company_id NULL, query context in metadata — validated
 * filter tokens only (an enum value and a uuid), never free text.
 */
class ReviewOwnershipTransferCaseQueueInteractor
{
    /**
     * @return LengthAwarePaginator<int, OwnershipTransferCase>
     */
    public function execute(ReviewOwnershipTransferCaseQueueCommand $reviewOwnershipTransferCaseQueueCommand, User $platformAdmin, RequestOrigin $requestOrigin): LengthAwarePaginator
    {
        return DB::transaction(function () use ($reviewOwnershipTransferCaseQueueCommand, $platformAdmin, $requestOrigin): LengthAwarePaginator {
            $ownershipTransferCases = OwnershipTransferCase::query()
                ->with('company:id,name')
                ->when($reviewOwnershipTransferCaseQueueCommand->status, fn ($query, OwnershipTransferCaseStatus $ownershipTransferCaseStatus) => $query->withStatus($ownershipTransferCaseStatus))
                ->when($reviewOwnershipTransferCaseQueueCommand->companyId, fn ($query, string $companyId) => $query->forCompanyId($companyId))
                ->newestFirst()
                // page defaults HERE, never by falling through to Laravel's resolver:
                // that reads $request->input('page'), which would honour a body-supplied
                // page and bypass the whitelisted, validated query DTO (api-conventions §10.1).
                ->paginate(perPage: $reviewOwnershipTransferCaseQueueCommand->perPage ?? 15, page: $reviewOwnershipTransferCaseQueueCommand->page ?? 1);

            $this->recordQueueRead($this->queryContextOf($reviewOwnershipTransferCaseQueueCommand, $ownershipTransferCases), $platformAdmin, $requestOrigin);

            return $ownershipTransferCases;
        });
    }

    /**
     * @param  LengthAwarePaginator<int, OwnershipTransferCase>  $ownershipTransferCases
     * @return array<string, mixed>
     */
    protected function queryContextOf(ReviewOwnershipTransferCaseQueueCommand $reviewOwnershipTransferCaseQueueCommand, LengthAwarePaginator $ownershipTransferCases): array
    {
        return [
            'filters' => array_filter(
                ['status' => $reviewOwnershipTransferCaseQueueCommand->status?->value, 'company_id' => $reviewOwnershipTransferCaseQueueCommand->companyId],
                fn (?string $value): bool => $value !== null,
            ),
            'result_count' => count($ownershipTransferCases->items()),
            'page' => $ownershipTransferCases->currentPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $queryContext
     */
    protected function recordQueueRead(array $queryContext, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        // The queue read points at a PAGE, not a record.
        AuditEntry::query()->create([
            'event_class' => 'OwnershipTransferCaseQueueViewed',
            'subject_type' => AuditSubjectType::OwnershipTransferCaseQueue,
            'action' => AuditAction::CaseQueueViewed,
            'description' => 'Platform admin viewed a page of the ownership-transfer case queue.',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => AuditEntry::STAFF_ROLE_CODE,
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->boundedUserAgent(),
            'request_id' => $requestOrigin->boundedRequestId(),
            'metadata' => $queryContext,
            'severity' => 'info',
            'recorded_at' => now(),
        ]);
    }
}
