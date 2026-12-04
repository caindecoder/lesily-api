<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Str;
use App\Companies\Entities\Company;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Notifications\SystemNotification;

trait SendsNotifications
{
    /**
     * A $notificationType notice sent to $recipient about $company — or about their whole
     * account when $company is null — as the production writers send it; returns its id.
     */
    protected function aNotificationFor(User $recipient, NotificationType $notificationType, ?Company $company): string
    {
        $systemNotification = new SystemNotification(
            $notificationType,
            $company === null ? $recipient->notificationCompanyName() : $company->name,
            $company?->getKey(),
        );
        $notificationId = (string) Str::uuid();
        $systemNotification->id = $notificationId;

        $recipient->notify($systemNotification);

        return $notificationId;
    }
}
