<?php

namespace App\Foundation\Notifications\Entities;

use Spatie\LaravelData\Data;
use App\Foundation\Notifications\Enums\NotificationType;

class EmailPreference extends Data
{
    public function __construct(
        public NotificationType $notificationType,
        public bool $email,
    ) {}
}
