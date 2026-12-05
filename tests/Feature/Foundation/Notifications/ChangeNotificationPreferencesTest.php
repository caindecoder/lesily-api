<?php

namespace Tests\Feature\Foundation\Notifications;

use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertNothingChanged([]);
    }

    #[Test, DataProvider('provideCriticalOffSpellings')]
    public function when_i_switch_a_critical_email_off_then_it_is_refused_and_nothing_changes(mixed $email): void
    {
        // Given the member is signed in

        // When they switch password-change emails off
        $response = $this->changeEmailPreferences($this->member, [['notificationType' => self::CRITICAL_TYPE, 'email' => $email]]);

        // Then the switch is refused as critical, and nothing changes
        $this->assertValidationRejected($response, 'preferences.0', 'Critical notifications cannot be disabled.');
        $this->assertNothingChanged([]);
    }

    #[Test, DataProvider('provideMalformedPreferences')]
    public function when_the_preferences_are_malformed_then_they_are_refused_and_nothing_changes(mixed $preferences, string $invalidField, string $expectedMessage): void
    {
        // Given the member is signed in

        // When they send preferences that break one rule
        $response = $this->changeEmailPreferences($this->member, $preferences);

        // Then the preferences are refused with that rule's message, and nothing changes
        $this->assertValidationRejected($response, $invalidField, $expectedMessage);
        $this->assertNothingChanged([]);
    }

    /**
     * @param  array<string, bool>  $storedSwitches
     */
    protected function assertNothingChanged(array $storedSwitches): void
    {
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', UserNotificationPreferencesChanged::class)->count());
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
            'an unknown type' => [[['notificationType' => 'weekly_digest', 'email' => false]], 'preferences.0.notificationType', 'The selected preferences.0.notificationType is invalid.'],
            'email missing' => [[['notificationType' => 'team_welcome']], 'preferences.0.email', 'The preferences.0.email field is required.'],
            'email not true or false' => [[['notificationType' => 'team_welcome', 'email' => 'off']], 'preferences.0.email', 'The preferences.0.email field must be true or false.'],
            'one type twice' => [[self::WELCOMES_OFF, ['notificationType' => 'team_welcome', 'email' => true]], 'preferences.0.notificationType', 'The preferences.0.notificationType field has a duplicate value.'],
        ];
    }
}
