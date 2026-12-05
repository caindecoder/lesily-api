<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\Notifications\Values\EmailPreference;
use App\Foundation\Notifications\Entities\NotificationPreference;
use App\Foundation\Notifications\UseCases\Commands\ChangeNotificationPreferencesCommand;

class ChangeNotificationPreferencesInteractor
{
    /**
     * @return list<EmailPreference>
     */
    public function execute(User $actor, ChangeNotificationPreferencesCommand $changeNotificationPreferencesCommand, RequestOrigin $requestOrigin): array
    {
        return NotificationPreference::emailPreferencesOf($actor);
    }
}
