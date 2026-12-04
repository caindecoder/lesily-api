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
        return $this->deliver($recipient, new SystemNotification(
            $notificationType,
            $company === null ? $recipient->notificationCompanyName() : $company->name,
            $company?->getKey(),
        ));
    }

    /**
     * $systemNotification sent to $recipient, as a reactor sends it; returns its id.
     */
    protected function deliver(User $recipient, SystemNotification $systemNotification): string
    {
        $notificationId = (string) Str::uuid();
        $systemNotification->id = $notificationId;

        $recipient->notify($systemNotification);

        return $notificationId;
    }
}
