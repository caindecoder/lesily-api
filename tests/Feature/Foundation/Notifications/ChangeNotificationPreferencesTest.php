<?php

namespace Tests\Feature\Foundation\Notifications;

use App\Models\User;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Entities\NotificationPreference;
use App\Foundation\Auth\Events\UserNotificationPreferencesChanged;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class ChangeNotificationPreferencesTest extends NotificationsTestCase
{
    protected const string CRITICAL_TYPE = 'password_changed';

    // Sad
    #[Test]
    public function when_a_guest_changes_email_preferences_then_they_are_asked_to_sign_in(): void
    {
        // Given no one is signed in

        // When team welcome emails are switched off
        $response = $this->changeEmailPreferences(null, [self::WELCOMES_OFF]);

        // Then they are asked to sign in, and nothing changes
        $this->assertUnauthenticated($response);
        $this->assertNothingChanged($response, []);
    }

    #[Test, DataProvider('provideCriticalOffSpellings')]
    public function when_i_switch_a_critical_email_off_then_it_is_refused_and_nothing_changes(mixed $email): void
    {
        // Given the member is signed in

        // When they switch password-change emails off
        $response = $this->changeEmailPreferences($this->member, [['notificationType' => self::CRITICAL_TYPE, 'email' => $email]]);

        // Then the switch is refused as critical, and nothing changes
        $this->assertValidationRejected($response, 'preferences.0', 'Critical notifications cannot be disabled.');
        $this->assertNothingChanged($response, []);
    }

    #[Test, DataProvider('provideMalformedPreferences')]
    public function when_the_preferences_are_malformed_then_they_are_refused_and_nothing_changes(mixed $preferences, string $invalidField, string $expectedMessage): void
    {
        // Given the member is signed in

        // When they send preferences that break one rule
        $response = $this->changeEmailPreferences($this->member, $preferences);

        // Then the preferences are refused with that rule's message, and nothing changes
        $this->assertValidationRejected($response, $invalidField, $expectedMessage);
        $this->assertNothingChanged($response, []);
    }

    #[Test]
    public function when_the_switch_cannot_be_stored_then_nothing_changes(): void
    {
        // Given the email switches' projection fails mid-change
        $this->induceProjectorFailureFor(UserNotificationPreferencesChanged::class);

        // When the member switches team welcome emails off
        $response = $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);

        // Then the change fails whole, and nothing changes
        $this->assertChangeRolledBack($response);
    }

    #[Test]
    public function when_the_change_cannot_be_audited_in_my_second_company_then_nothing_changes(): void
    {
        // Given the member also belongs to Fabrikam, and the audit trail takes one row but not the next
        $this->theMemberAlsoInFabrikam();
        $this->failTheAuditTrailAfter(1);

        // When the member switches team welcome emails off
        $response = $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);

        // Then the change fails whole, and nothing changes
        $this->assertChangeRolledBack($response);
    }

    // Edge
    #[Test]
    public function when_i_send_the_switches_i_already_have_then_nothing_is_recorded(): void
    {
        // Given the member already has team welcome emails off
        NotificationPreference::factory()->mailDisabled($this->member, NotificationType::TeamWelcome)->create();

        // When they switch team welcome emails off again
        $response = $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);

        // Then team welcomes still show off, and nothing more is recorded
        $this->assertEmailPreferencesShow($response, ['team_welcome']);
        $this->assertNothingChanged($response, ['team_welcome' => false]);
    }

    #[Test]
    public function when_i_send_a_critical_email_on_then_it_is_accepted_and_nothing_is_recorded(): void
    {
        // Given the member is signed in

        // When they send password-change emails on, as they always are
        $response = $this->changeEmailPreferences($this->member, [['notificationType' => self::CRITICAL_TYPE, 'email' => true]]);

        // Then every type still shows on, and nothing changes
        $this->assertEmailPreferencesShow($response, []);
        $this->assertNothingChanged($response, []);
    }

    #[Test]
    public function when_i_switch_an_email_back_on_then_its_row_is_kept_on_and_no_one_elses_changes(): void
    {
        // Given the admin has team welcome emails off, and the member switched them off an hour ago
        NotificationPreference::factory()->mailDisabled($this->admin, NotificationType::TeamWelcome)->create();
        $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);
        $this->travel(1)->hour();

        // When the member switches team welcome emails back on
        $response = $this->changeEmailPreferences($this->member, [['notificationType' => 'team_welcome', 'email' => true]]);

        // Then every type shows on, the member's row is kept and now on, and the admin's stays off
        $this->assertEmailPreferencesShow($response, []);
        $this->assertSame(['team_welcome' => true], $this->storedEmailSwitchesOf($this->member));
        $this->assertSame(['2026-12-01 09:00:00', '2026-12-01 10:00:00'], $this->writeTimesOfTheOneRowOf($this->member));
        $this->assertSame(['team_welcome' => false], $this->storedEmailSwitchesOf($this->admin));
    }

    #[Test]
    public function when_i_switch_one_email_then_the_switches_i_left_out_are_kept(): void
    {
        // Given the member already has general account notices off
        NotificationPreference::factory()->mailDisabled($this->member, NotificationType::GeneralAccountNotice)->create();

        // When they switch team welcome emails off, sending nothing about general account notices
        $response = $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);

        // Then both show off and stay stored off
        $this->assertEmailPreferencesShow($response, ['general_account_notice', 'team_welcome']);
        $this->assertSame(['general_account_notice' => false, 'team_welcome' => false], $this->storedEmailSwitchesOf($this->member));
    }

    // Happy
    #[Test]
    public function when_i_switch_emails_off_then_my_choices_are_stored_and_recorded(): void
    {
        // Given the member is signed in

        // When they switch withdrawn data requests' and team welcome emails off, and send general account notices on, as they already are
        $response = $this->changeEmailPreferences($this->member, [
            ['notificationType' => 'dsar_request_withdrawn', 'email' => false],
            self::WELCOMES_OFF,
            ['notificationType' => 'general_account_notice', 'email' => true],
        ]);

        // Then both show off, and only those two changes are recorded and stored
        $this->assertEmailPreferencesShow($response, ['dsar_request_withdrawn', 'team_welcome']);
        $this->assertPreferenceChangeRecorded($this->member, ['dsar_request_withdrawn' => false, 'team_welcome' => false]);
    }

    #[Test]
    public function when_i_switch_an_email_off_then_it_is_audited_in_each_of_my_companies(): void
    {
        // Given the member also belongs to Fabrikam, and sends from a known device
        $otherCompany = $this->theMemberAlsoInFabrikam();
        $this->fromADevice();

        // When they switch team welcome emails off
        $response = $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);

        // Then the change is audited once in each of their companies, with what changed
        $this->assertPreferenceChangeAuditedInEachCompany($response, $otherCompany, ['team_welcome' => ['from' => true, 'to' => false]]);
    }

    /**
     * @param  array<string, bool>  $storedSwitches
     */
    protected function assertNothingChanged(TestResponse $response, array $storedSwitches): void
    {
        $requestId = $response->headers->get('Correlation-Id');
        $this->assertIsString($requestId);
        $this->assertSame($this->storedEventsBeforeTheChange, LesilyStoredEvent::query()->count());
        $this->assertSame(0, AuditEntry::query()->where('request_id', $requestId)->count());
        $this->assertSame($storedSwitches, $this->storedEmailSwitchesOf($this->member));
    }

    /**
     * @return array<string, bool>
     */
    protected function storedEmailSwitchesOf(User $recipient): array
    {
        /** @var array<string, bool> $emailSwitches */
        $emailSwitches = NotificationPreference::query()
            ->where('user_id', $recipient->getKey())
            ->orderBy('notification_type')
            ->pluck('enabled', 'notification_type')
            ->all();

        return $emailSwitches;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function provideCriticalOffSpellings(): array
    {
        return [
            'false' => [false],
            'zero' => [0],
            'zero as text' => ['0'],
        ];
    }

    /**
     * @return array<string, array{mixed, string, string}>
     */
    public static function provideMalformedPreferences(): array
    {
        return [
            'no list' => [null, 'preferences', 'The preferences field is required.'],
            'an empty list' => [[], 'preferences', 'The preferences field is required.'],
            'a string, not a list' => ['team_welcome', 'preferences', 'The preferences field must be an array.'],
            'an object, not a list' => [['team_welcome' => false], 'preferences', 'The preferences field must be a list.'],
            'an item that is not an object' => [['team_welcome'], 'preferences.0', 'The preferences.0 field must be an array.'],
            'a type missing' => [[['email' => false]], 'preferences.0.notificationType', 'The preferences.0.notificationType field is required.'],
            'a type that is not text' => [[['notificationType' => ['team_welcome'], 'email' => false]], 'preferences.0.notificationType', 'The selected preferences.0.notificationType is invalid.'],
            'an unknown type' => [[['notificationType' => 'weekly_digest', 'email' => false]], 'preferences.0.notificationType', 'The selected preferences.0.notificationType is invalid.'],
            'email missing on a critical type' => [[['notificationType' => self::CRITICAL_TYPE]], 'preferences.0.email', 'The preferences.0.email field is required.'],
            'email missing' => [[['notificationType' => 'team_welcome']], 'preferences.0.email', 'The preferences.0.email field is required.'],
            'email not true or false' => [[['notificationType' => 'team_welcome', 'email' => 'off']], 'preferences.0.email', 'The preferences.0.email field must be true or false.'],
            'one type twice' => [[self::WELCOMES_OFF, ['notificationType' => 'team_welcome', 'email' => true]], 'preferences.0.notificationType', 'The preferences.0.notificationType field has a duplicate value.'],
        ];
    }

    protected function assertChangeRolledBack(TestResponse $response): void
    {
        $this->assertRefusedWith($response, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::InternalError);
        $this->assertNothingChanged($response, []);
    }

    /**
     * @return array{?string, ?string}
     */
    protected function writeTimesOfTheOneRowOf(User $recipient): array
    {
        $notificationPreference = NotificationPreference::query()->where('user_id', $recipient->getKey())->sole();

        return [$notificationPreference->created_at?->toDateTimeString(), $notificationPreference->updated_at?->toDateTimeString()];
    }

    /**
     * @param  array<string, bool>  $emailSwitches
     */
    protected function assertPreferenceChangeRecorded(User $recipient, array $emailSwitches): void
    {
        $this->assertSame($this->storedEventsBeforeTheChange + 1, LesilyStoredEvent::query()->count());
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('event_class', UserNotificationPreferencesChanged::class)
            ->where('aggregate_uuid', $recipient->getKey())
            ->sole();

        /** @var array{changedAt: string, emailSwitches: array<string, bool>, userId: string} $eventProperties */
        $eventProperties = $eloquentStoredEvent->event_properties;
        ksort($eventProperties);
        ksort($eventProperties['emailSwitches']);

        $this->assertSame(
            ['changedAt' => now()->toIso8601String(), 'emailSwitches' => $emailSwitches, 'userId' => $recipient->getKey()],
            $eventProperties,
        );
        $this->assertSame($emailSwitches, $this->storedEmailSwitchesOf($recipient));
    }

    /**
     * @param  array<string, array{from: bool, to: bool}>  $changes
     */
    protected function assertPreferenceChangeAuditedInEachCompany(TestResponse $response, Company $otherCompany, array $changes): void
    {
        $requestId = $response->headers->get('Correlation-Id');
        $this->assertIsString($requestId);
        $eloquentStoredEvent = LesilyStoredEvent::query()->where('event_class', UserNotificationPreferencesChanged::class)->sole();
        $auditEntries = AuditEntry::query()->where('action', AuditAction::NotificationPreferencesChanged)->get()->keyBy('company_id');
        $this->assertSame(2, AuditEntry::query()->where('request_id', $requestId)->count());

        foreach ([$this->company, $otherCompany] as $company) {
            $auditEntry = $auditEntries->get($company->getKey());
            $this->assertInstanceOf(AuditEntry::class, $auditEntry);
            $this->assertSame([
                'stored_event_id' => $eloquentStoredEvent->getKey(),
                'subject' => ['user', $this->member->getKey(), null],
                'description' => 'Notification preferences updated',
                'actor' => [$this->member->getKey(), 'employee', $this->member->name],
                'origin' => [self::DEVICE_IP, self::DEVICE, $requestId],
                'changes' => $changes,
                'severity' => 'info',
            ], [
                'stored_event_id' => $auditEntry->stored_event_id,
                'subject' => [$auditEntry->subject_type->value, $auditEntry->subject_id, $auditEntry->subject_label],
                'description' => $auditEntry->description,
                'actor' => [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label],
                'origin' => [$auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id],
                'changes' => $this->changesOf($auditEntry),
                'severity' => $auditEntry->severity,
            ]);
        }
    }
}
