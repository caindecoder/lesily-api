<?php

namespace Tests\Feature\Foundation\Notifications;

use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Notifications\Enums\NotificationType;

class MarkAllNotificationsReadTest extends NotificationsTestCase
{
    // Sad
    #[Test]
    public function when_a_guest_marks_all_read_then_they_are_asked_to_sign_in(): void
    {
        // Given the member holds an unread Contoso notice
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When no one signed in marks all read
        $response = $this->markAllNotificationsRead(null);

        // Then they are asked to sign in, and the notice stays unread
        $this->assertUnauthenticated($response);
        $this->assertSame([$notificationId => null], $this->readTimesOf([$notificationId]));
    }

    // Edge
    #[Test]
    public function when_nothing_is_unread_then_every_first_read_time_is_kept(): void
    {
        // Given two of the member's Contoso notices were read at the first-read time, an hour ago
        $firstNotificationId = $this->aNoticeReadAt(self::FIRST_READ_AT);
        $secondNotificationId = $this->aNoticeReadAt(self::FIRST_READ_AT);
        $this->travel(1)->hour();

        // When the member marks all read
        $response = $this->markAllNotificationsRead($this->member);

        // Then both keep the time they were first read
        $response->assertNoContent();
        $this->assertSame(
            [$firstNotificationId => self::FIRST_READ_AT, $secondNotificationId => self::FIRST_READ_AT],
            $this->readTimesOf([$firstNotificationId, $secondNotificationId]),
        );
    }

    #[Test]
    public function when_another_person_has_unread_notices_then_theirs_stay_unread(): void
    {
        // Given the member and the admin each hold an unread Contoso notice
        $memberNotificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $adminNotificationId = $this->aNotificationFor($this->admin, NotificationType::TeamWelcome, $this->company);
        $this->travel(1)->minute();

        // When the member marks all read
        $response = $this->markAllNotificationsRead($this->member);

        // Then the member's is read now, and the admin's stays unread
        $response->assertNoContent();
        $this->assertSame(
            [$memberNotificationId => now()->toDateTimeString(), $adminNotificationId => null],
            $this->readTimesOf([$memberNotificationId, $adminNotificationId]),
        );
    }

    #[Test]
    public function when_i_left_a_company_then_its_notices_stay_unread(): void
    {
        // Given the member, also in Fabrikam, holds an unread Contoso and Fabrikam notice,
        // and is then removed from Fabrikam
        $otherCompany = $this->theMemberAlsoInFabrikam();
        $contosoNotificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $fabrikamNotificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $otherCompany);
        $this->softDeleteMembership($otherCompany, $this->member);
        $this->travel(1)->minute();

        // When the member marks all read
        $response = $this->markAllNotificationsRead($this->member);

        // Then Contoso's is read now, and Fabrikam's stays unread
        $response->assertNoContent();
        $this->assertSame(
            [$contosoNotificationId => now()->toDateTimeString(), $fabrikamNotificationId => null],
            $this->readTimesOf([$contosoNotificationId, $fabrikamNotificationId]),
        );
    }

    // Happy
    #[Test]
    public function when_i_mark_all_read_then_every_notice_in_my_inbox_is_read(): void
    {
        // Given the member, also in Fabrikam, holds an unread Contoso, Fabrikam and personal notice
        $otherCompany = $this->theMemberAlsoInFabrikam();
        $contosoNotificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $fabrikamNotificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $otherCompany);
        $personalNotificationId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travel(1)->minute();

        // When the member marks all read
        $response = $this->markAllNotificationsRead($this->member);

        // Then all three are read now
        $response->assertNoContent();
        $readAt = now()->toDateTimeString();
        $this->assertSame(
            [$contosoNotificationId => $readAt, $fabrikamNotificationId => $readAt, $personalNotificationId => $readAt],
            $this->readTimesOf([$contosoNotificationId, $fabrikamNotificationId, $personalNotificationId]),
        );
    }
}
