<?php

namespace App\Foundation\Notifications\Values;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;

/**
 * One page of a person's inbox and how many of their visible notices are unread.
 */
readonly class NotificationInbox
{
    /**
     * @param  LengthAwarePaginator<int, DatabaseNotification>  $databaseNotifications
     */
    public function __construct(
        public LengthAwarePaginator $databaseNotifications,
        public int $unreadCount,
    ) {}
}
