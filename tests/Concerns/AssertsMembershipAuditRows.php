<?php

namespace Tests\Concerns;

use App\Models\User;
use RuntimeException;
use Illuminate\Testing\TestResponse;
use App\Companies\Entities\CompanyUser;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\RolesPermissions\Entities\Role;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

trait AssertsMembershipAuditRows
{
    /**
     * Where a request sent by fromADevice() came from, as its audit rows record it.
     */
    protected function deviceOriginOf(TestResponse $response): RequestOrigin
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);

        return new RequestOrigin(self::DEVICE_IP, self::DEVICE, $correlationId);
    }

    protected function assertRoleChangeAudited(RequestOrigin $requestOrigin, CompanyUser $companyUser, string $fromRoleCode): void
    {
        $auditEntry = $this->memberRowOf($requestOrigin, $companyUser, AuditAction::RoleChanged);
        $toRoleCode = Role::query()->whereKey($companyUser->refresh()->role_id)->value('code');

        $roleChange = $auditEntry->metadata['changes']['role'] ?? [];

        $this->assertSame([$fromRoleCode, $toRoleCode], [$roleChange['from'] ?? null, $roleChange['to'] ?? null]);
    }

    protected function assertRemovalAudited(RequestOrigin $requestOrigin, CompanyUser $companyUser, string $roleCode): void
    {
        $auditEntry = $this->memberRowOf($requestOrigin, $companyUser, AuditAction::MemberRemoved);

        $this->assertSame($roleCode, $auditEntry->metadata['role_code'] ?? null);
    }

    protected function assertEveryRowActedBy(AuditAction $auditAction, User $actor, string $roleCode): void
    {
        $auditEntries = AuditEntry::query()->where('action', $auditAction)->get();
        $this->assertNotEmpty($auditEntries);

        foreach ($auditEntries as $auditEntry) {
            $this->assertSame([$actor->getKey(), $roleCode, $actor->name], [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label]);
        }
    }

    protected function memberRowOf(RequestOrigin $requestOrigin, CompanyUser $companyUser, AuditAction $auditAction): AuditEntry
    {
        $member = User::query()->findOrFail($companyUser->user_id);
        $eloquentStoredEvent = LesilyStoredEvent::query()->latest('id')->firstOrFail();
        $auditEntry = AuditEntry::query()->where('action', $auditAction)->where('subject_id', $member->getKey())->sole();

        $this->assertSame([
            'company_id' => $companyUser->company_id,
            'stored_event_id' => $eloquentStoredEvent->getKey(),
            'event_class' => class_basename($eloquentStoredEvent->event_class),
            'subject_type' => 'user',
            'subject_label' => $member->name,
            'membership_id' => $companyUser->getKey(),
            'description' => match ($auditAction) {
                AuditAction::RoleChanged => 'Role changed',
                AuditAction::MemberRemoved => 'Member removed',
                default => throw new RuntimeException("No member row words for {$auditAction->value}."),
            },
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
            'severity' => 'warning',
        ], [
            'company_id' => $auditEntry->company_id,
            'stored_event_id' => $auditEntry->stored_event_id,
            'event_class' => $auditEntry->event_class,
            'subject_type' => $auditEntry->subject_type->value,
            'subject_label' => $auditEntry->subject_label,
            'membership_id' => $auditEntry->metadata['membership_id'] ?? null,
            'description' => $auditEntry->description,
            'ip_address' => $auditEntry->ip_address,
            'user_agent' => $auditEntry->user_agent,
            'request_id' => $auditEntry->request_id,
            'severity' => $auditEntry->severity,
        ]);

        return $auditEntry;
    }
}
