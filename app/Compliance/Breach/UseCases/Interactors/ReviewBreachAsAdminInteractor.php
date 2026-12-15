<?php

namespace App\Compliance\Breach\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachAsAdminCommand;

class ReviewBreachAsAdminInteractor
{
    /**
     * The command's cast loads the incident, so an unknown id writes no row; the
     * incident is returned only once its audit row is stored — no read without
     * its evidence.
     */
    public function execute(ReviewBreachAsAdminCommand $reviewBreachAsAdminCommand, User $platformAdmin, RequestOrigin $requestOrigin): BreachIncidentRecord
    {
        return DB::transaction(function () use ($reviewBreachAsAdminCommand, $platformAdmin, $requestOrigin): BreachIncidentRecord {
            $breachIncident = $reviewBreachAsAdminCommand->breachIncident->load(['companies.company', 'companies.filingRequestedBy:id,name', 'amendments.amendedBy:id,name', 'amendments.company:id,name']);

            $this->recordAdminRead($breachIncident, $platformAdmin, $requestOrigin);

            return $breachIncident;
        });
    }

    protected function recordAdminRead(BreachIncidentRecord $breachIncident, User $platformAdmin, RequestOrigin $requestOrigin): void
    {
        AuditEntry::query()->create([
            'event_class' => 'BreachIncidentViewedByAdmin',
            'subject_type' => AuditSubjectType::BreachIncident,
            'subject_id' => $breachIncident->getKey(),
            'subject_label' => null,
            'action' => AuditAction::BreachAdminViewed,
            'description' => 'Platform admin viewed a data breach.',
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
