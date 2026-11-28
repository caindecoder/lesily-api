<?php

namespace App\Companies\UseCases\Audit;

use App\Models\User;
use App\Companies\Entities\Company;
use App\Companies\Events\CompanyCreated;
use Illuminate\Database\Eloquent\Builder;
use App\Companies\Enums\ResettableSetting;
use App\Companies\Events\CompanyTrialExpired;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Foundation\AuditTrail\UseCases\Audit\AuditTrailWriter;
use App\Foundation\AuditTrail\UseCases\Queries\MemberRoleCode;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

/**
 * The audit rows about a company's lifecycle, written inside the caller's transaction.
 */
class CompanyAudit
{
    public function __construct(
        protected readonly MemberRoleCode $memberRoleCode,
        protected readonly AuditTrailWriter $auditTrailWriter,
    ) {}

    public function created(Company $company, User $owner, RequestOrigin $requestOrigin): void
    {
        $this->auditTrailWriter->write([
            ...$this->rowOf($company, CompanyCreated::class),
            ...$this->auditTrailWriter->actorAndOrigin($owner, $this->memberRoleCode->of($owner, $company->getKey()), $requestOrigin),
            'metadata' => ['name' => $company->name, 'country' => $company->country],
        ], AuditAction::CompanyCreated, 'info');
    }

    public function changed(CompanyChange $companyChange, User $actor, RequestOrigin $requestOrigin): void
    {
        if ($companyChange->fieldChanges->isEmpty()) {
            return;
        }

        $company = $companyChange->company;

        $this->auditTrailWriter->write([
            ...$this->rowOf($company, $companyChange->eventClass, $companyChange->resettableSetting),
            ...$this->auditTrailWriter->actorAndOrigin($actor, $this->memberRoleCode->of($actor, $company->getKey()), $requestOrigin),
            'metadata' => ['changes' => $companyChange->fieldChanges->toArray()],
        ], $companyChange->auditAction, 'info');
    }

    /**
     * A system row: no actor, address, device or request id — those columns stay null.
     */
    public function trialExpired(Company $company): void
    {
        $this->auditTrailWriter->write([
            ...$this->rowOf($company, CompanyTrialExpired::class),
            'metadata' => null,
        ], AuditAction::TrialExpired, 'info');
    }

    /**
     * @param  class-string  $eventClass
     * @return array<string, mixed>
     */
    protected function rowOf(Company $company, string $eventClass, ?ResettableSetting $resettableSetting = null): array
    {
        return [
            'company_id' => $company->getKey(),
            'stored_event_id' => LesilyStoredEvent::query()
                ->where('aggregate_uuid', $company->getKey())
                ->where('event_class', $eventClass)
                ->when($resettableSetting, fn (Builder $builder, ResettableSetting $resettableSetting) => $builder->where('event_properties->setting', $resettableSetting->value))
                ->latest('id')
                ->firstOrFail()
                ->getKey(),
            'event_class' => class_basename($eventClass),
            'subject_type' => AuditSubjectType::Company,
            'subject_id' => $company->getKey(),
            'subject_label' => $company->name,
        ];
    }
}
