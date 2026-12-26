<?php

namespace App\Foundation\RolesPermissions\Services;

/**
 * The platform admins named by config/platform.php — the raw env explode,
 * normalized here (the LD trim idiom, lower-cased): a padded or upper-case
 * entry still names its user.
 */
class PlatformAdminAllowlist
{
    /**
     * @return array<int, string>
     */
    public function userIds(): array
    {
        /** @var array<int, string> $platformAdminIds raw env explode (config/platform.php) */
        $platformAdminIds = config('platform.admin_user_ids', []);

        return collect($platformAdminIds)
            ->map(fn (string $id): string => strtolower(trim($id)))
            ->all();
    }

    public function includes(string $userId): bool
    {
        return in_array($userId, $this->userIds(), true);
    }
}
