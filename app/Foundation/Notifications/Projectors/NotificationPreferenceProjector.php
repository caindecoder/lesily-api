<?php

namespace App\Foundation\Notifications\Projectors;

use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use App\Foundation\Notifications\Entities\NotificationPreference;
use App\Foundation\Auth\Events\UserNotificationPreferencesChanged;
use App\Foundation\Notifications\Notifications\SystemNotification;

/**
 * The one writer of notification_preferences (§2.15 C): a row per type a person
 * switched, on channel mail.
 */
class NotificationPreferenceProjector extends Projector
{
    public function onUserNotificationPreferencesChanged(UserNotificationPreferencesChanged $userNotificationPreferencesChanged): void
    {
        foreach ($userNotificationPreferencesChanged->emailSwitches as $notificationType => $email) {
            NotificationPreference::query()->updateOrCreate([
                'user_id' => $userNotificationPreferencesChanged->userId,
                'notification_type' => $notificationType,
                'channel' => SystemNotification::MAIL_CHANNEL,
            ], ['enabled' => $email]);
        }
    }
}
