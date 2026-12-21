<?php

namespace Tests\Feature\Compliance\Dsar;

use App\Models\User;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;
use App\Foundation\AuditTrail\Values\RequestOrigin;

trait AssertsDsarStaffReads
{
    /**
     * The one $action read was recorded with its browser and request id cut to the column's 255 characters.
     */
    protected function assertStaffReadKeptCutToSize(string $action): void
    {
        $auditEntry = AuditEntry::query()->where('action', $action)->sole();
        $this->assertSame([str_repeat('a', 255), str_repeat('b', 255)], [$auditEntry->user_agent, $auditEntry->request_id]);
    }

    /**
     * Exactly one read of the queue is recorded — platform-level, by
     * $platformAdmin, from $requestOrigin, with $metadata as its query context.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function assertDsarQueueReadAudited(User $platformAdmin, RequestOrigin $requestOrigin, array $metadata): void
    {
        $auditEntry = AuditEntry::query()->where('action', 'dsar_queue_viewed')->sole();

        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'company_id' => null,
            'stored_event_id' => null,
            'event_class' => 'DsarRequestQueueViewed',
            'subject_type' => 'dsar_request_queue',
            'subject_id' => null,
            'subject_label' => null,
            'description' => 'Platform admin viewed a page of the DSAR request queue.',
            'severity' => 'info',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
        ]);
        /** @var array{filters: array<string, mixed>} $stored */
        $stored = $auditEntry->metadata;
        $this->assertEquals($metadata, $stored);
        $this->assertContainsOnlyString($stored['filters']);
    }

    /**
     * Exactly one read of $dsarRequest by $platformAdmin is recorded — against
     * the request and its company, from $requestOrigin.
     */
    protected function assertDsarRequestReadAudited(User $platformAdmin, DsarRequestRecord $dsarRequest, RequestOrigin $requestOrigin): void
    {
        $this->assertSame(1, AuditEntry::query()->where('action', 'dsar_admin_viewed')->count());
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => $dsarRequest->company_id,
            'stored_event_id' => null,
            'event_class' => 'DsarRequestViewedByAdmin',
            'subject_type' => 'dsar_request',
            'subject_id' => $dsarRequest->getKey(),
            'subject_label' => null,
            'action' => 'dsar_admin_viewed',
            'description' => 'DSAR request viewed by a platform admin.',
            'severity' => 'info',
            'actor_user_id' => $platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
            'metadata' => null,
        ]);
    }
}
