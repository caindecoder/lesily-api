<?php

namespace App\Foundation\AuditTrail\UseCases\Interactors;

use App\Models\User;
use Carbon\CarbonPeriod;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Foundation\AuditTrail\UseCases\Rules\MemberOrLesilySupport;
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
                ->when($listAuditTrailAsAdminCommand->company, fn (Builder $builder, Company $company) => $builder->where('audit_trail.company_id', $company->getKey()))
                ->when($listAuditTrailAsAdminCommand->platformOnly, fn (Builder $builder) => $builder->whereNull('audit_trail.company_id'))
                ->when($listAuditTrailAsAdminCommand->actor, fn (Builder $builder, string $actor) => $this->byActor($builder, $actor))
                ->when($listAuditTrailAsAdminCommand->action, fn (Builder $builder, AuditAction $auditAction) => $builder->where('audit_trail.action', $auditAction))
                ->when($listAuditTrailAsAdminCommand->subjectType, fn (Builder $builder, AuditSubjectType $auditSubjectType) => $builder->where('audit_trail.subject_type', $auditSubjectType))
                ->when($listAuditTrailAsAdminCommand->subjectId, fn (Builder $builder, string $subjectId) => $builder->where('audit_trail.subject_id', $subjectId))
                ->orderByDesc('audit_trail.recorded_at')
                ->orderByDesc('audit_trail.id')
                ->paginate(perPage: $listAuditTrailAsAdminCommand->perPage ?? 15, page: $listAuditTrailAsAdminCommand->page ?? 1);

            AuditEntry::query()->create([
                'company_id' => $listAuditTrailAsAdminCommand->company?->getKey(),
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
                'metadata' => $this->queryContextOf($listAuditTrailAsAdminCommand, $auditEntries),
                'severity' => 'info',
                'recorded_at' => now(),
            ]);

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
                'company' => $listAuditTrailAsAdminCommand->company?->getKey(),
                'platform_only' => $listAuditTrailAsAdminCommand->platformOnly,
                'within' => $this->withinOf($listAuditTrailAsAdminCommand->within),
                'actor' => $listAuditTrailAsAdminCommand->actor,
                'action' => $listAuditTrailAsAdminCommand->action?->value,
                'subject_type' => $listAuditTrailAsAdminCommand->subjectType?->value,
                'subject_id' => $listAuditTrailAsAdminCommand->subjectId,
            ], fn (mixed $value): bool => $value !== null),
            'result_count' => count($auditEntries->items()),
            'page' => $auditEntries->currentPage(),
        ];
    }

    /**
     * Every staff row for lesily_support; otherwise one person's rows, staff rows included.
     *
     * @param  Builder<AuditEntry>  $auditEntries
     * @return Builder<AuditEntry>
     */
    protected function byActor(Builder $auditEntries, string $actor): Builder
    {
        if ($actor === MemberOrLesilySupport::LESILY_SUPPORT) {
            return $auditEntries->where('audit_trail.actor_role_code', AuditEntry::STAFF_ROLE_CODE);
        }

        return $auditEntries->where('audit_trail.actor_user_id', $actor);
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
}
