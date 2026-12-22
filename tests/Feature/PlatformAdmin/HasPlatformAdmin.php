<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Filament\Auth\MultiFactor\App\AppAuthentication;

trait HasPlatformAdmin
{
    protected const string ORIGIN_IP = '198.51.100.7';

    protected const string ORIGIN_USER_AGENT = 'Staff console browser';

    protected const string ORIGIN_REQUEST_ID = 'staff-read-request';

    protected function aPlatformAdmin(): User
    {
        $platformAdmin = User::factory()->create();
        $this->allowlist([$platformAdmin->getKey()]);

        return $platformAdmin;
    }

    protected function allowlist(array $ids): void
    {
        config(['platform.admin_user_ids' => $ids]);
    }

    /**
     * @param  list<string>|null  $recoveryCodes
     */
    protected function aPlatformAdminWithTwoStep(?array $recoveryCodes = null): User
    {
        $platformAdmin = User::factory()->withAppAuthentication($recoveryCodes)->create();
        $this->allowlist([$platformAdmin->getKey()]);

        return $platformAdmin;
    }

    protected function currentCodeFor(User $platformAdmin): string
    {
        return AppAuthentication::make()->getCurrentCode($platformAdmin);
    }

    /**
     * Where a staff action called straight on its use case came from.
     */
    protected function staffOrigin(): RequestOrigin
    {
        return new RequestOrigin(self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID);
    }

    /**
     * A staff origin whose browser and request id are 300 characters each.
     */
    protected function oversizedStaffOrigin(): RequestOrigin
    {
        return new RequestOrigin(self::ORIGIN_IP, str_repeat('a', 300), str_repeat('b', 300));
    }

    /**
     * Where a staff request made by the test came from, as its audit row records it.
     */
    protected function consoleRequestOriginOf(TestResponse $response): RequestOrigin
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);

        return new RequestOrigin('127.0.0.1', 'Symfony', $correlationId);
    }

    /**
     * The one $auditAction row holds its browser and request id cut to the column's 255 characters.
     */
    protected function assertStaffRowKeptCutToSize(AuditAction $auditAction): void
    {
        $auditEntry = AuditEntry::query()->where('action', $auditAction)->sole();
        $this->assertSame([str_repeat('a', 255), str_repeat('b', 255)], [$auditEntry->user_agent, $auditEntry->request_id]);
    }
}
