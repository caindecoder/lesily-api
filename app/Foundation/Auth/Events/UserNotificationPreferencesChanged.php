<?php

namespace App\Foundation\Auth\Events;

use Carbon\CarbonInterface;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * A person switched one or more notification types' email on or off (UC-1-086) —
 * only the switches that changed, keyed by the type's value. One set per person,
 * applied in every company.
 */
class UserNotificationPreferencesChanged extends ShouldBeStored
{
    /**
     * @param  array<string, bool>  $emailSwitches
     */
    public function __construct(
        public string $userId,
        public array $emailSwitches,
        public CarbonInterface $changedAt,
    ) {}
}
