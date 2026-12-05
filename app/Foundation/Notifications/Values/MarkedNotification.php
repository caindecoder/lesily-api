<?php

namespace App\Foundation\Notifications\Values;

use App\Foundation\Notifications\Entities\Notification;

/**
 * A notice just marked read and how many of the person's visible notices are still unread.
 */
readonly class MarkedNotification
{
    public function __construct(
        public Notification $notification,
        public int $unreadCount,
    ) {}
}
