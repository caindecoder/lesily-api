<?php

namespace App\Foundation\AuditTrail\UseCases\Interactors;

use App\Models\User;
use Carbon\CarbonPeriod;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Foundation\AuditTrail\UseCases\Commands\ListAuditTrailAsAdminCommand;

class ListAuditTrailAsAdminInteractor
{
    /**
     * @return LengthAwarePaginator<int, AuditEntry>
     */
    public function execute(ListAuditTrailAsAdminCommand $listAuditTrailAsAdminCommand, User $platformAdmin, RequestOrigin $requestOrigin): LengthAwarePaginator
    {
        return DB::transaction(function () use ($listAuditTrailAsAdminCommand, $platformAdmin, $requestOrigin): LengthAwarePaginator {
            $auditEntries = AuditEntry::query()
                ->leftJoin('companies', 'companies.id', '=', 'audit_trail.company_id')
                ->leftJoin('roles', 'roles.code', '=', 'audit_trail.actor_role_code')
                ->select(['audit_trail.*', 'companies.name as company_name', 'roles.name as actor_role_name'])
                ->when($listAuditTrailAsAdminCommand->within, fn (Builder $builder, CarbonPeriod $carbonPeriod) => $builder
                    ->where('audit_trail.recorded_at', '>=', $carbonPeriod->getStartDate())
                    ->where('audit_trail.recorded_at', '<', $carbonPeriod->getIncludedEndDate()->toImmutable()->addDay()))
                ->when($listAuditTrailAsAdminCommand->actor, fn (Builder $builder, string $actor) => $builder->where('audit_trail.actor_user_id', $actor))
                ->orderByDesc('audit_trail.recorded_at')
                ->paginate();

            $this->recordView($this->queryContextOf($listAuditTrailAsAdminCommand, $auditEntries), $platformAdmin, $requestOrigin);

            return $auditEntries;
        });
    }

    /**
     * @param  LengthAwarePaginator<int, AuditEntry>  $auditEntries
     * @return array<string, mixed>
     */
    protected function queryContextOf(ListAuditTrailAsAdminCommand $listAuditTrailAsAdminCommand, LengthAwarePaginator $auditEntries): array
    {
        return [
            'filters' => array_filter([
                'within' => $this->withinOf($listAuditTrailAsAdminCommand->within),
                'actor' => $listAuditTrailAsAdminCommand->actor,
            ], fn (?string $value): bool => $value !== null),
            'result_count' => count($auditEntries->items()),
            'page' => $auditEntries->currentPage(),
        ];
    }

    protected function withinOf(?CarbonPeriod $carbonPeriod): ?string
    {
        if ($carbonPeriod === null) {
            return null;
        }

        /** @var CarbonInterface $endDate */
        $endDate = $carbonPeriod->getEndDate();

        return $carbonPeriod->getStartDate()->format('Y-m-d').','.$endDate->format('Y-m-d');
    }

    /**
     * @param  array<string, mixed>  $queryContext
     */
    protected function recordView(array $queryContext, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'event_class' => 'AuditTrailViewed',
            'subject_type' => AuditSubjectType::AuditTrail,
            'action' => AuditAction::AuditTrailViewed,
            'description' => 'Platform admin viewed the audit trail.',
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
