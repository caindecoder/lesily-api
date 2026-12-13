<?php

namespace Tests\Feature\Compliance\Dsar;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Dsar\Entities\DsarRequestRecord;

trait AssertsDsarStaffReads
{
    /**
     * Exactly one read of the queue is recorded — platform-level, by
     * $platformAdmin, with the request's context and $metadata as its query context.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function assertDsarQueueReadAudited(User $platformAdmin, TestResponse $response, array $metadata): void
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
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
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Symfony',
            'request_id' => $correlationId,
        ]);
        /** @var array{filters: array<string, mixed>} $stored */
        $stored = $auditEntry->metadata;
        $this->assertEquals($metadata, $stored);
        $this->assertContainsOnlyString($stored['filters']);
    }

    /**
     * Exactly one read of $dsarRequest by $platformAdmin is recorded — against
     * the request and its company, with the request's context.
     */
    protected function assertDsarRequestReadAudited(User $platformAdmin, DsarRequestRecord $dsarRequest, TestResponse $response): void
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
            'ip_address' => '127.0.0.1',
            'metadata' => null,
        ]);

        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $auditEntry = AuditEntry::query()->where('action', 'dsar_admin_viewed')->sole();
        $this->assertSame($correlationId, $auditEntry->request_id);
        $this->assertSame('Symfony', $auditEntry->user_agent);
    }
}
