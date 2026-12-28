<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Foundation\AuditTrail\Values\FieldChanges;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\Notifications\Values\EmailPreference;
use App\Foundation\Auth\Aggregates\User as UserAggregate;
use App\Foundation\AuditTrail\UseCases\Audit\UserLevelAudit;
use App\Foundation\Notifications\UseCases\Queries\EmailPreferences;
use App\Foundation\Notifications\UseCases\Commands\ChangeNotificationPreferencesCommand;

class ChangeNotificationPreferencesInteractor
{
    public function __construct(protected readonly UserLevelAudit $userLevelAudit, protected readonly EmailPreferences $emailPreferences) {}

    /**
     * @return list<EmailPreference>
     */
    public function execute(User $actor, ChangeNotificationPreferencesCommand $changeNotificationPreferencesCommand, RequestOrigin $requestOrigin): array
    {
        $fieldChanges = $this->changesOf($actor, $changeNotificationPreferencesCommand);

        if ($fieldChanges->isEmpty()) {
            return $this->emailPreferences->of($actor);
        }

        DB::transaction(function () use ($actor, $changeNotificationPreferencesCommand, $fieldChanges, $requestOrigin): void {
            UserAggregate::retrieve($actor->getKey())
                ->changeNotificationPreferences($changeNotificationPreferencesCommand, $fieldChanges->fields())
                ->persist();

            $this->userLevelAudit->notificationPreferencesChanged($actor, $fieldChanges, $requestOrigin);
        });

        return $this->emailPreferences->of($actor);
    }

    protected function changesOf(User $actor, ChangeNotificationPreferencesCommand $changeNotificationPreferencesCommand): FieldChanges
    {
        return FieldChanges::between(
            $this->emailSwitchesOf($this->emailPreferences->of($actor)),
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
