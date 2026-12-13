<?php

namespace App\Compliance\Dsar\Enums;

enum DsarRequestStatus: string
{
    case InProgress = 'in_progress';
    case Fulfilled = 'fulfilled';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::InProgress => 'In progress',
            self::Fulfilled => 'Fulfilled',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Withdrawn',
        };
    }
}
