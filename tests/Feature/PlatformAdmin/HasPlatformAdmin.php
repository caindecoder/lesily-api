<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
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
}
