<?php

namespace Tests\Feature\Foundation\Notifications;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsAuditTrail;
use Tests\Concerns\SendsNotifications;
use Tests\Concerns\InducesProjectorFailures;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Foundation\Notifications\Entities\Notification;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

abstract class NotificationsTestCase extends FoundationTestCase
{
    use AssertsAuditTrail;
    use FreeTierCompany;
    use InducesProjectorFailures;
    use SendsNotifications;

    protected const string FIRST_READ_AT = '2026-12-01 09:30:00';

    protected const array EMAIL_PREFERENCES_ALL_ON = [
        ['notification_type' => 'account_security_alert', 'email' => true, 'locked' => true],
        ['notification_type' => 'general_account_notice', 'email' => true, 'locked' => false],
        ['notification_type' => 'password_changed', 'email' => true, 'locked' => true],
        ['notification_type' => 'google_account_linked', 'email' => true, 'locked' => true],
        ['notification_type' => 'google_account_unlinked', 'email' => true, 'locked' => true],
        ['notification_type' => 'team_welcome', 'email' => true, 'locked' => false],
        ['notification_type' => 'ownership_received', 'email' => true, 'locked' => true],
        ['notification_type' => 'dsar_export_ready', 'email' => true, 'locked' => true],
        ['notification_type' => 'dsar_export_failed', 'email' => true, 'locked' => true],
        ['notification_type' => 'dsar_request_withdrawn', 'email' => true, 'locked' => false],
        ['notification_type' => 'dsar_deadline_missed', 'email' => true, 'locked' => true],
        ['notification_type' => 'breach_company_notice', 'email' => true, 'locked' => true],
        ['notification_type' => 'breach_filing_requested', 'email' => true, 'locked' => true],
        ['notification_type' => 'breach_filed_with_regulator', 'email' => true, 'locked' => true],
        ['notification_type' => 'breach_deadline_missed', 'email' => true, 'locked' => true],
    ];

    protected const array WELCOMES_OFF = ['notificationType' => 'team_welcome', 'email' => false];

    protected int $storedEventsBeforeTheChange = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        $this->travelTo('2026-12-01 09:00:00');
        $this->makeFreeTierCompany();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function openInbox(?User $actor, array $query = []): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->getJson('/api/v1/me/notifications?'.http_build_query($query));
    }

    /**
     * @param  list<string>  $notificationIds
     */
    protected function assertInboxShows(TestResponse $response, array $notificationIds, int $unreadCount): void
    {
        $response->assertOk();
        $this->assertSame($notificationIds, $response->json('data.*.id'));
        $response->assertJsonPath('unread_count', $unreadCount);
    }

    protected function markNotificationRead(?User $actor, string $notificationId): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->postJson("/api/v1/me/notifications/{$notificationId}/read");
    }

    protected function markAllNotificationsRead(?User $actor): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->postJson('/api/v1/me/notifications/read');
    }

    /**
     * Each notice's stored read time, keyed by its id in the order given; null while unread.
     *
     * @param  list<string>  $notificationIds
     * @return array<string, ?string>
     */
    protected function readTimesOf(array $notificationIds): array
    {
        $readTimes = [];

        foreach ($notificationIds as $notificationId) {
            $readTimes[$notificationId] = Notification::query()->findOrFail($notificationId)->read_at?->toDateTimeString();
        }

        return $readTimes;
    }

    protected function assertMarkedRead(TestResponse $response, string $notificationId, int $unreadCount): void
    {
        $response->assertOk();
        $response->assertJsonPath('data.id', $notificationId);
        $response->assertJsonPath('unread_count', $unreadCount);
        $response->assertJsonPath('data.read_at', Notification::query()->findOrFail($notificationId)->read_at?->toISOString());
    }

    /**
     * $count Contoso notices sent to the member a minute apart; their ids, oldest first.
     *
     * @return list<string>
     */
    protected function noticesSentAMinuteApart(int $count): array
    {
        $notificationIds = [];

        for ($sent = 0; $sent < $count; $sent++) {
            $notificationIds[] = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
            $this->travel(1)->minute();
        }

        return $notificationIds;
    }

    /**
     * A Contoso notice sent to the member now and read at $readAt; its id.
     */
    protected function aNoticeReadAt(string $readAt): string
    {
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->travelTo($readAt);
        Notification::query()->whereKey($notificationId)->update(['read_at' => now()]);

        return $notificationId;
    }

    /**
     * Fabrikam, a second company the ready-made member also belongs to.
     */
    protected function theMemberAlsoInFabrikam(): Company
    {
        $otherCompany = Company::factory()->named('Fabrikam')->create();
        $this->attachMember($otherCompany, $this->member, $this->seededRole('employee'));

        return $otherCompany;
    }

    protected function changeEmailPreferences(?User $actor, mixed $preferences): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        $this->storedEventsBeforeTheChange = LesilyStoredEvent::query()->count();

        return $this->putJson('/api/v1/me/notification-preferences', ['preferences' => $preferences]);
    }

    /**
     * @param  list<string>  $switchedOffTypes
     */
    protected function assertEmailPreferencesShow(TestResponse $response, array $switchedOffTypes): void
    {
        $response->assertOk();
        $this->assertSame(array_map(
            fn (array $emailPreference): array => [
                ...$emailPreference,
                'email' => ! in_array($emailPreference['notification_type'], $switchedOffTypes, true),
            ],
            self::EMAIL_PREFERENCES_ALL_ON,
        ), $response->json('data'));
    }
}
