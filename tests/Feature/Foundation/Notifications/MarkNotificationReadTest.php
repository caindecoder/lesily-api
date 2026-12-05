<?php

namespace Tests\Feature\Foundation\Notifications;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Notifications\Entities\Notification;
use App\Foundation\Notifications\Enums\NotificationType;

class MarkNotificationReadTest extends NotificationsTestCase
{
    // Sad
    #[Test]
    public function when_a_guest_marks_a_notice_read_then_they_are_asked_to_sign_in(): void
    {
        // Given the member holds an unread Contoso notice
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When no one signed in marks it read
        $response = $this->markNotificationRead(null, $notificationId);

        // Then they are asked to sign in, and the notice stays unread
        $this->assertUnauthenticated($response);
        $this->assertSame([$notificationId => null], $this->readTimesOf([$notificationId]));
    }

    #[Test]
    public function when_the_notice_does_not_exist_then_it_is_not_found(): void
    {
        // Given an id no notice has
        $notificationId = (string) Str::uuid();

        // When the member marks it read
        $response = $this->markNotificationRead($this->member, $notificationId);

        // Then it is not found
        $this->assertResourceNotFound($response);
    }

    #[Test]
    public function when_the_notice_is_another_persons_then_it_is_not_found_and_stays_unread(): void
    {
        // Given the admin and the member each hold an unread Contoso notice
        $adminNotificationId = $this->aNotificationFor($this->admin, NotificationType::TeamWelcome, $this->company);
        $memberNotificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When the member marks the admin's read
        $response = $this->markNotificationRead($this->member, $adminNotificationId);

        // Then it is not found, and both notices stay unread
        $this->assertResourceNotFound($response);
        $this->assertSame(
            [$adminNotificationId => null, $memberNotificationId => null],
            $this->readTimesOf([$adminNotificationId, $memberNotificationId]),
        );
    }

    #[Test]
    public function when_the_notice_is_from_a_company_i_left_then_it_is_not_found_and_stays_unread(): void
    {
        // Given the member, also in Fabrikam, holds a Fabrikam notice and is then removed from Fabrikam
        $otherCompany = $this->theMemberAlsoInFabrikam();
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $otherCompany);
        $this->softDeleteMembership($otherCompany, $this->member);

        // When the member marks it read
        $response = $this->markNotificationRead($this->member, $notificationId);

        // Then it is not found, and it stays unread
        $this->assertResourceNotFound($response);
        $this->assertSame([$notificationId => null], $this->readTimesOf([$notificationId]));
    }

    // Edge
    #[Test]
    public function when_the_notice_is_already_read_then_it_keeps_the_time_it_was_first_read(): void
    {
        // Given the member's Contoso notice was read at the first-read time, an hour ago
        $notificationId = $this->aNoticeReadAt(self::FIRST_READ_AT);
        $this->travel(1)->hour();

        // When the member marks it read again
        $response = $this->markNotificationRead($this->member, $notificationId);

        // Then it keeps the time it was first read
        $this->assertMarkedRead($response, $notificationId, 0);
        $this->assertSame([$notificationId => self::FIRST_READ_AT], $this->readTimesOf([$notificationId]));
    }

    #[Test]
    public function when_another_click_reads_it_first_then_its_time_is_kept(): void
    {
        // Given the member's unread Contoso notice, which another click reads at the first-read time
        // just after this request looks it up, an hour later
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->readOnceWhenLookedUp($notificationId, self::FIRST_READ_AT);
        $this->travel(1)->hour();

        // When the member marks it read
        $response = $this->markNotificationRead($this->member, $notificationId);

        // Then the other click's time is kept
        $this->assertMarkedRead($response, $notificationId, 0);
        $this->assertSame([$notificationId => self::FIRST_READ_AT], $this->readTimesOf([$notificationId]));
    }

    #[Test]
    public function when_others_and_companies_i_left_hold_unread_notices_then_they_are_not_counted(): void
    {
        // Given the member holds an unread Contoso notice, beside the admin's unread Contoso notice
        // and the member's unread Fabrikam notice from before they were removed from Fabrikam
        $otherCompany = $this->theMemberAlsoInFabrikam();
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $otherCompany);
        $this->softDeleteMembership($otherCompany, $this->member);
        $this->aNotificationFor($this->admin, NotificationType::TeamWelcome, $this->company);
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When the member marks their Contoso notice read
        $response = $this->markNotificationRead($this->member, $notificationId);

        // Then nothing is left unread in their inbox
        $this->assertMarkedRead($response, $notificationId, 0);
    }

    // Happy
    #[Test]
    public function when_i_mark_a_notice_read_then_it_is_read_and_the_unread_count_drops(): void
    {
        // Given the member holds three unread Contoso notices, sent a minute apart
        [$firstNotificationId, $secondNotificationId, $thirdNotificationId] = $this->noticesSentAMinuteApart(3);

        // When the member marks the second one read
        $response = $this->markNotificationRead($this->member, $secondNotificationId);

        // Then it is read now, the other two stay unread, and two are counted unread
        $this->assertMarkedRead($response, $secondNotificationId, 2);
        $this->assertSame(
            [$firstNotificationId => null, $secondNotificationId => now()->toDateTimeString(), $thirdNotificationId => null],
            $this->readTimesOf([$firstNotificationId, $secondNotificationId, $thirdNotificationId]),
        );
    }

    protected function readOnceWhenLookedUp(string $notificationId, string $readAt): void
    {
        $read = false;
        Notification::retrieved(function () use ($notificationId, $readAt, &$read): void {
            if (! $read) {
                $read = true;
                DB::table('notifications')->where('id', $notificationId)->update(['read_at' => $readAt]);
            }
        });
    }
}
