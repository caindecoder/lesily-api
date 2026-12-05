<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use App\Foundation\Notifications\Entities\Notification;

class MarkAllNotificationsReadInteractor
{
    public function execute(User $actor): void
    {
        Notification::query()->visibleTo($actor)->unread()->update(['read_at' => now()]);
    }
}
