<?php

namespace App\Foundation\Notifications\UseCases\Queries;

use App\Models\User;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Values\EmailPreference;
use App\Foundation\Notifications\Entities\NotificationPreference;

class EmailPreferences
{
    /**
     * Every notification type in its declared order with the person's email switch —
     * on where they have no row for it.
     *
     * @return list<EmailPreference>
     */
    public function of(User $recipient): array
    {
        /** @var array<string, bool> $emailSwitches */
        $emailSwitches = NotificationPreference::query()->where('user_id', $recipient->getKey())->pluck('enabled', 'notification_type')->all();

        return array_map(
            fn (NotificationType $notificationType): EmailPreference => new EmailPreference(
                $notificationType,
                $emailSwitches[$notificationType->value] ?? true,
            ),
            NotificationType::cases(),
        );
    }
}
