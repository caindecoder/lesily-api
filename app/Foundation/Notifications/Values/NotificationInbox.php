<?php

namespace App\Foundation\Notifications\Values;

use Illuminate\Pagination\LengthAwarePaginator;
use App\Foundation\Notifications\Entities\Notification;

/**
 * One page of a person's inbox and how many of their visible notices are unread.
 */
readonly class NotificationInbox
{
    /**
     * @param  LengthAwarePaginator<int, Notification>  $notifications
     */
    public function __construct(
        public LengthAwarePaginator $notifications,
        public int $unreadCount,
    ) {}
}
