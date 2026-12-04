<?php

namespace Tests\Feature\Foundation\Notifications;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SendsNotifications;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Foundation\Notifications\Notifications\SystemNotification;

abstract class NotificationsTestCase extends FoundationTestCase
{
    use FreeTierCompany;
    use SendsNotifications;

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
     * $systemNotification sent to the ready-made member, as a reactor sends it; returns its id.
     */
    protected function sendToMember(SystemNotification $systemNotification): string
    {
        $notificationId = (string) Str::uuid();
        $systemNotification->id = $notificationId;

        $this->member->notify($systemNotification);

        return $notificationId;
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
}
