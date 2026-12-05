<?php

namespace Tests\Feature\Foundation\Notifications;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Entities\NotificationPreference;

class ViewNotificationPreferencesTest extends NotificationsTestCase
{
    // Sad
    #[Test]
    public function when_a_guest_asks_for_their_email_preferences_then_they_are_asked_to_sign_in(): void
    {
        // Given no one is signed in

        // When the email preferences are asked for
        $response = $this->viewEmailPreferences(null);

        // Then they are asked to sign in
        $this->assertUnauthenticated($response);
    }

    // Edge
    #[Test]
    public function when_i_have_switched_emails_then_my_own_switches_are_shown(): void
    {
        // Given the member switched a withdrawn data request's email back on and team welcomes off,
        // and the admin switched general account notices off — stored in that order
        NotificationPreference::factory()->mailEnabled($this->member, NotificationType::DsarRequestWithdrawn)->create();
        NotificationPreference::factory()->mailDisabled($this->member, NotificationType::TeamWelcome)->create();
        NotificationPreference::factory()->mailDisabled($this->admin, NotificationType::GeneralAccountNotice)->create();

        // When the member asks for their email preferences
        $response = $this->viewEmailPreferences($this->member);

        // Then every type is listed in its order with only team welcomes off
        $this->assertEmailPreferencesShow($response, ['team_welcome']);
    }

    // Happy
    #[Test]
    public function when_i_open_my_email_preferences_then_every_type_is_listed_on_with_the_critical_ones_locked(): void
    {
        // Given the member has never switched an email

        // When they ask for their email preferences
        $response = $this->viewEmailPreferences($this->member);

        // Then every type is listed with its email on, the critical ones locked
        $this->assertEmailPreferencesShow($response, []);
    }

    protected function viewEmailPreferences(?User $actor): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->getJson('/api/v1/me/notification-preferences');
    }
}
