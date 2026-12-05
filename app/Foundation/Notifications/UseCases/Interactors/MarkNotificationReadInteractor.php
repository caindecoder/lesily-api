<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use App\Foundation\Notifications\Entities\Notification;
use App\Foundation\Notifications\Values\MarkedNotification;
use App\Foundation\Notifications\UseCases\Commands\MarkNotificationReadCommand;

class MarkNotificationReadInteractor
{
    public function execute(MarkNotificationReadCommand $markNotificationReadCommand, User $actor): MarkedNotification
    {
        $notification = Notification::query()->visibleTo($actor)->whereKey($markNotificationReadCommand->notificationId)->firstOrFail();

        Notification::query()->whereKey($notification->getKey())->whereNull('read_at')->update(['read_at' => now()]);

        return new MarkedNotification($notification->refresh(), Notification::query()->visibleTo($actor)->unread()->count());
    }
}
