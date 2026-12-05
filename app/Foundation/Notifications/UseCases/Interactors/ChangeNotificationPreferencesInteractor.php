<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\AuditTrail\Values\FieldChanges;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\Notifications\Values\EmailPreference;
use App\Foundation\Auth\Aggregates\User as UserAggregate;
use App\Foundation\Notifications\Entities\NotificationPreference;
use App\Foundation\Notifications\UseCases\Commands\ChangeNotificationPreferencesCommand;

class ChangeNotificationPreferencesInteractor
{
    /**
     * @return list<EmailPreference>
     */
    public function execute(User $actor, ChangeNotificationPreferencesCommand $changeNotificationPreferencesCommand, RequestOrigin $requestOrigin): array
    {
        $fieldChanges = $this->changesOf($actor, $changeNotificationPreferencesCommand);

        if ($fieldChanges->isEmpty()) {
            return NotificationPreference::emailPreferencesOf($actor);
        }

        DB::transaction(function () use ($actor, $changeNotificationPreferencesCommand, $fieldChanges): void {
            UserAggregate::retrieve($actor->getKey())
                ->changeNotificationPreferences($changeNotificationPreferencesCommand, $fieldChanges->fields())
                ->persist();
        });

        return NotificationPreference::emailPreferencesOf($actor);
    }

    protected function changesOf(User $actor, ChangeNotificationPreferencesCommand $changeNotificationPreferencesCommand): FieldChanges
    {
        return FieldChanges::between(
            $this->emailSwitchesOf(NotificationPreference::emailPreferencesOf($actor)),
            $this->emailSwitchesOf($changeNotificationPreferencesCommand->preferences),
        );
    }

    /**
     * @param  list<EmailPreference>  $emailPreferences
     * @return array<string, bool>
     */
    protected function emailSwitchesOf(array $emailPreferences): array
    {
        $emailSwitches = [];

        foreach ($emailPreferences as $emailPreference) {
            $emailSwitches[$emailPreference->notificationType->value] = $emailPreference->email;
        }

        return $emailSwitches;
    }
}
