<?php

namespace Tests\Feature\Foundation\Notifications;

use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Notifications\DatabaseNotification;
use Tests\Concerns\AssertsFilterEmptyValueRejection;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Notifications\SystemNotification;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;

class ViewNotificationsTest extends NotificationsTestCase
{
    use AssertsFilterEmptyValueRejection;

    protected const string APRIL = '2026-04-01,2026-04-30';

    // Sad
    #[Test]
    public function when_a_guest_opens_the_inbox_then_they_are_asked_to_sign_in(): void
    {
        // Given the ready-made company
        // When a caller with no token opens the inbox
        $response = $this->openInbox(null);

        // Then they are refused as unauthenticated and nothing is listed
        $this->assertUnauthenticated($response);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[Test]
    #[DataProvider('provideInvalidInboxQueries')]
    public function when_the_query_is_invalid_then_it_is_rejected(array $query, string $invalidField, string $expectedMessage): void
    {
        // Given the ready-made member
        // When the member opens the inbox with the invalid query
        $response = $this->openInbox($this->member, $query);

        // Then the query is refused with the field's message
        $this->assertValidationRejected($response, $invalidField, $expectedMessage);
    }

    #[Test]
    #[DataProvider('provideEmptyInboxFilterValues')]
    public function when_a_filter_value_is_empty_then_it_is_rejected(string $field, string $value): void
    {
        // Given an inbox query whose one key is empty or blank
        // When the list command is built from it
        // Then the command refuses it
        $this->assertEmptyFilterValueRejected(ListNotificationsCommand::class, $field, $value);
    }

    // Edge
    #[Test]
    public function when_nothing_was_sent_then_the_inbox_is_empty_with_nothing_unread(): void
    {
        // Given the ready-made member, who has received no notice
        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then nothing is listed and nothing is unread
        $this->assertNothingListed($response);
        $response->assertJsonPath('unread_count', 0);
    }

    #[Test]
    public function when_every_notice_was_read_then_they_are_still_listed_with_nothing_unread(): void
    {
        // Given two notices sent to the member a minute apart, both read
        $notificationIds = $this->noticesSentAMinuteApart(2);
        $this->member->unreadNotifications()->update(['read_at' => now()]);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then both are still listed, newest first, with nothing unread
        $this->assertInboxShows($response, array_reverse($notificationIds), 0);
    }

    #[Test]
    public function when_another_person_has_notices_then_only_mine_are_listed(): void
    {
        // Given a Contoso notice sent to the admin and one sent to the member
        $this->aNotificationFor($this->admin, NotificationType::TeamWelcome, $this->company);
        $memberNoticeId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then only the member's own notice is listed and counted
        $this->assertInboxShows($response, [$memberNoticeId], 1);
    }

    #[Test]
    public function when_i_was_removed_from_a_company_then_its_notices_are_not_listed_or_counted(): void
    {
        // Given the member, also in Fabrikam, holds a notice from each company,
        // and is then removed from Fabrikam
        $otherCompany = Company::factory()->named('Fabrikam')->create();
        $this->attachMember($otherCompany, $this->member, $this->seededRole('employee'));
        $contosoNoticeId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $otherCompany);
        $this->softDeleteMembership($otherCompany, $this->member);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then Fabrikam's notice is neither listed nor counted
        $this->assertInboxShows($response, [$contosoNoticeId], 1);
    }

    #[Test]
    public function when_i_was_removed_from_every_company_then_my_personal_notices_still_show(): void
    {
        // Given the member holds a Contoso notice and a personal one, and is then removed from Contoso
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $personalNoticeId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->softDeleteMembership($this->company, $this->member);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then only the personal notice is listed and counted
        $this->assertInboxShows($response, [$personalNoticeId], 1);
    }

    #[Test]
    public function when_a_notice_belongs_to_no_company_then_it_shows_its_stored_company_name(): void
    {
        // Given a personal notice and a staff alert naming Fabrikam, neither tied to a company
        $personalNoticeId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travel(1)->minute();
        $staffAlertId = $this->deliver($this->member, new SystemNotification(
            NotificationType::DsarDeadlineMissed,
            'Fabrikam',
            null,
            ['request' => 'r-1', 'deadline' => '1 Dec 2026'],
        ));

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then both belong to no company and show the name stored with them
        $this->assertInboxShows($response, [$staffAlertId, $personalNoticeId], 2);
        $this->assertSame(
            [[null, 'Fabrikam'], [null, $this->company->name]],
            array_map(null, $response->json('data.*.company_id'), $response->json('data.*.company_name')),
        );
    }

    #[Test]
    public function when_a_notice_has_no_details_then_its_details_are_an_empty_object(): void
    {
        // Given a personal notice sent to the member with no details
        $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then its details go out as an empty object, the shape every notice's details take
        $response->assertSee('"details":{}', false);
    }

    #[Test]
    public function when_two_notices_share_a_time_then_the_higher_id_comes_first(): void
    {
        // Given two notices sent to the member in the same second
        $notificationIds = [
            $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company),
            $this->aNotificationFor($this->member, NotificationType::GeneralAccountNotice, $this->company),
        ];
        rsort($notificationIds, SORT_STRING);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then the one with the higher id is listed first
        $this->assertInboxShows($response, $notificationIds, 2);
    }

    #[Test]
    public function when_the_second_page_is_asked_then_it_lists_the_rest_and_counts_every_unread_notice(): void
    {
        // Given five notices sent to the member a minute apart, the oldest read
        $notificationIds = $this->noticesSentAMinuteApart(5);
        DatabaseNotification::query()->findOrFail($notificationIds[0])->markAsRead();

        // When the member opens the second page of two
        $response = $this->openInbox($this->member, ['per_page' => 2, 'page' => 2]);

        // Then the page holds the third and fourth newest, every unread one counted,
        // and says where it is
        $this->assertInboxShows($response, [$notificationIds[2], $notificationIds[1]], 4);
        $response->assertJsonPath('meta.pagination', ['page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3]);
    }

    #[Test]
    public function when_a_page_is_sent_outside_the_query_string_then_it_is_ignored(): void
    {
        // Given two notices sent to the member a minute apart
        $notificationIds = $this->noticesSentAMinuteApart(2);
        Sanctum::actingAs($this->member);

        // When the member asks for pages of one, with page 2 in the request body
        $response = $this->json('GET', '/api/v1/me/notifications?per_page=1', ['page' => 2]);

        // Then the first page is shown
        $this->assertInboxShows($response, [$notificationIds[1]], 2);
    }

    #[Test]
    public function when_no_page_size_is_given_then_fifteen_are_listed(): void
    {
        // Given sixteen notices sent to the member
        $notificationIds = $this->noticesSentAMinuteApart(16);

        // When the member opens the inbox with no page size
        $response = $this->openInbox($this->member);

        // Then the fifteen newest are listed on the first of two pages
        $this->assertInboxShows($response, array_slice(array_reverse($notificationIds), 0, 15), 16);
        $response->assertJsonPath('meta.pagination', ['page' => 1, 'per_page' => 15, 'total' => 16, 'last_page' => 2]);
    }

    #[Test]
    public function when_a_page_of_one_hundred_is_asked_then_one_hundred_are_listed(): void
    {
        // Given a hundred and one notices sent to the member
        $notificationIds = $this->noticesSentAMinuteApart(101);

        // When the member opens a page of a hundred
        $response = $this->openInbox($this->member, ['per_page' => 100]);

        // Then the hundred newest are listed on the first of two pages
        $this->assertInboxShows($response, array_slice(array_reverse($notificationIds), 0, 100), 101);
        $response->assertJsonPath('meta.pagination.last_page', 2);
    }

    #[Test]
    public function when_unread_is_false_then_the_inbox_is_not_restricted(): void
    {
        // Given three notices sent to the member, the oldest read
        $notificationIds = $this->noticesSentAMinuteApart(3);
        DatabaseNotification::query()->findOrFail($notificationIds[0])->markAsRead();

        // When the member opens the inbox with unread set to false
        $response = $this->openInbox($this->member, ['unread' => 'false']);

        // Then all three are listed, the two unread counted
        $this->assertInboxShows($response, array_reverse($notificationIds), 2);
    }

    #[Test]
    public function when_the_inbox_is_opened_then_nothing_is_marked_read(): void
    {
        // Given three unread notices sent to the member
        $notificationIds = $this->noticesSentAMinuteApart(3);

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then all three are listed as unread and still are afterwards
        $this->assertInboxShows($response, array_reverse($notificationIds), 3);
        $this->assertSame(3, DatabaseNotification::query()->whereNull('read_at')->count());
    }

    #[Test]
    public function when_a_page_past_the_last_is_asked_then_nothing_is_listed_but_unread_are_still_counted(): void
    {
        // Given three notices sent to the member, the oldest read
        $notificationIds = $this->noticesSentAMinuteApart(3);
        DatabaseNotification::query()->findOrFail($notificationIds[0])->markAsRead();

        // When the member opens the third page
        $response = $this->openInbox($this->member, ['page' => 3]);

        // Then nothing is listed, yet both unread notices are counted
        $this->assertInboxShows($response, [], 2);
        $response->assertJsonPath('meta.pagination', ['page' => 3, 'per_page' => 15, 'total' => 3, 'last_page' => 1]);
    }

    #[Test]
    public function when_notices_fall_on_the_first_and_last_moments_of_the_range_then_they_are_listed(): void
    {
        // Given Contoso welcomes sent to the member a second before April, at its first
        // moment, at its last second and at the first moment of May
        $this->aNoticeSentAt('2026-03-31 23:59:59', NotificationType::TeamWelcome);
        $firstMomentId = $this->aNoticeSentAt('2026-04-01 00:00:00', NotificationType::TeamWelcome);
        $lastMomentId = $this->aNoticeSentAt('2026-04-30 23:59:59', NotificationType::TeamWelcome);
        $this->aNoticeSentAt('2026-05-01 00:00:00', NotificationType::TeamWelcome);

        // When the member opens the inbox for April
        $response = $this->openInbox($this->member, ['within' => self::APRIL]);

        // Then the first and last moments of April are listed, and all four unread are counted
        $this->assertInboxShows($response, [$lastMomentId, $firstMomentId], 4);
    }

    #[Test]
    public function when_the_range_runs_backwards_then_nothing_is_listed(): void
    {
        // Given a Contoso welcome sent to the member in April
        $this->aNoticeSentAt('2026-04-10 10:00:00', NotificationType::TeamWelcome);

        // When the member asks for April with its two dates swapped
        $response = $this->openInbox($this->member, ['within' => '2026-04-30,2026-04-01']);

        // Then nothing is listed, and the April notice is still counted unread
        $this->assertInboxShows($response, [], 1);
    }

    #[Test]
    public function when_a_filter_is_applied_then_the_unread_count_still_covers_the_whole_inbox(): void
    {
        // Given a read and an unread personal password notice and two unread Contoso
        // welcomes sent to the member a minute apart
        $readPasswordChangedId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        DatabaseNotification::query()->findOrFail($readPasswordChangedId)->markAsRead();
        $this->travel(1)->minute();
        $unreadPasswordChangedId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When the member opens the inbox asking for unread password notices only
        $response = $this->openInbox($this->member, ['unread' => 'true', 'notification_type' => 'password_changed']);

        // Then the one unread password notice is listed, yet the badge counts all three unread
        $this->assertInboxShows($response, [$unreadPasswordChangedId], 3);
    }

    #[Test]
    public function when_a_filtered_inbox_is_paged_then_the_total_counts_only_matching_notices(): void
    {
        // Given three Contoso welcomes and two personal password notices sent to the
        // member a minute apart, the kinds interleaved
        $oldestTeamWelcomeId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);

        // When the member opens the second page of two welcomes
        $response = $this->openInbox($this->member, ['notification_type' => 'team_welcome', 'per_page' => 2, 'page' => 2]);

        // Then the oldest welcome is listed alone, the page counts the three welcomes,
        // and the badge counts all five unread
        $this->assertInboxShows($response, [$oldestTeamWelcomeId], 5);
        $response->assertJsonPath('meta.pagination', ['page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
    }

    // Happy
    #[Test]
    public function when_i_open_the_inbox_then_my_notices_from_every_company_are_listed_newest_first_with_the_unread_count(): void
    {
        // Given the member's Contoso welcome at 09:00, then their joining Fabrikam,
        // a personal notice at 11:00 and a Fabrikam notice stamped 10:00 sent after it,
        // and the personal notice read at 11:30
        $contosoNoticeId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->travelTo('2026-12-01 09:30:00');
        $otherCompany = Company::factory()->named('Fabrikam')->create();
        $this->attachMember($otherCompany, $this->member, $this->seededRole('employee'));
        $this->travelTo('2026-12-01 11:00:00');
        $personalNoticeId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travelTo('2026-12-01 10:00:00');
        $fabrikamNoticeId = $this->deliver($this->member, new SystemNotification(
            NotificationType::OwnershipReceived,
            'Fabrikam',
            $otherCompany->getKey(),
            ['note' => 'Billing moves to you.'],
        ));
        $this->travelTo('2026-12-01 11:30:00');
        DatabaseNotification::query()->findOrFail($personalNoticeId)->markAsRead();

        // When the member opens the inbox
        $response = $this->openInbox($this->member);

        // Then all three are listed newest first with the two unread counted,
        // each showing what it is, whose it is, what it says and when
        $this->assertInboxShows($response, [$personalNoticeId, $fabrikamNoticeId, $contosoNoticeId], 2);
        $this->assertSame([
            'id' => $personalNoticeId,
            'notification_type' => 'password_changed',
            'company_id' => null,
            'company_name' => $this->company->name,
            'details' => [],
            'read_at' => '2026-12-01T11:30:00.000000Z',
            'created_at' => '2026-12-01T11:00:00.000000Z',
        ], $response->json('data.0'));
        $this->assertSame([
            'id' => $fabrikamNoticeId,
            'notification_type' => 'ownership_received',
            'company_id' => $otherCompany->getKey(),
            'company_name' => 'Fabrikam',
            'details' => ['note' => 'Billing moves to you.'],
            'read_at' => null,
            'created_at' => '2026-12-01T10:00:00.000000Z',
        ], $response->json('data.1'));
    }

    #[Test]
    public function when_only_unread_notices_are_asked_then_only_those_are_listed(): void
    {
        // Given three notices sent to the member, the oldest read
        $notificationIds = $this->noticesSentAMinuteApart(3);
        DatabaseNotification::query()->findOrFail($notificationIds[0])->markAsRead();

        // When the member opens the inbox asking for unread notices only
        $response = $this->openInbox($this->member, ['unread' => 'true']);

        // Then the two unread are listed, newest first, and counted
        $this->assertInboxShows($response, [$notificationIds[2], $notificationIds[1]], 2);
    }

    #[Test]
    public function when_one_kind_is_asked_then_only_notices_of_that_kind_are_listed(): void
    {
        // Given a Contoso welcome, a personal password notice and a Contoso export
        // notice sent to the member a minute apart
        $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $this->company);
        $this->travel(1)->minute();
        $passwordChangedId = $this->aNotificationFor($this->member, NotificationType::PasswordChanged, null);
        $this->travel(1)->minute();
        $this->aNotificationFor($this->member, NotificationType::DsarExportReady, $this->company);

        // When the member opens the inbox asking for password notices only
        $response = $this->openInbox($this->member, ['notification_type' => 'password_changed']);

        // Then only the password notice is listed, and all three unread are counted
        $this->assertInboxShows($response, [$passwordChangedId], 3);
    }

    #[Test]
    public function when_a_date_range_is_asked_then_only_notices_within_it_are_listed(): void
    {
        // Given Contoso welcomes sent to the member in March, twice in April and in May
        $this->aNoticeSentAt('2026-03-15 10:00:00', NotificationType::TeamWelcome);
        $april10Id = $this->aNoticeSentAt('2026-04-10 10:00:00', NotificationType::TeamWelcome);
        $april20Id = $this->aNoticeSentAt('2026-04-20 10:00:00', NotificationType::TeamWelcome);
        $this->aNoticeSentAt('2026-05-10 10:00:00', NotificationType::TeamWelcome);

        // When the member opens the inbox for April
        $response = $this->openInbox($this->member, ['within' => self::APRIL]);

        // Then the two April notices are listed newest first, and all four unread are counted
        $this->assertInboxShows($response, [$april20Id, $april10Id], 4);
    }

    #[Test]
    public function when_kind_and_dates_are_combined_then_only_notices_matching_both_are_listed(): void
    {
        // Given an April welcome, an April export notice and a March export notice,
        // all from Contoso to the member
        $this->aNoticeSentAt('2026-04-05 10:00:00', NotificationType::TeamWelcome);
        $aprilExportReadyId = $this->aNoticeSentAt('2026-04-06 10:00:00', NotificationType::DsarExportReady);
        $this->aNoticeSentAt('2026-03-06 10:00:00', NotificationType::DsarExportReady);

        // When the member opens the inbox for April export notices
        $response = $this->openInbox($this->member, ['notification_type' => 'dsar_export_ready', 'within' => self::APRIL]);

        // Then only the April export notice is listed, and all three unread are counted
        $this->assertInboxShows($response, [$aprilExportReadyId], 3);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidInboxQueries(): array
    {
        return [
            'unknown key' => [['sort' => 'newest'], 'sort', 'This filter is not supported.'],
            'per page zero' => [['per_page' => 0], 'per_page', 'The per page field must be at least 1.'],
            'per page over a hundred' => [['per_page' => 101], 'per_page', 'The per page field must not be greater than 100.'],
            'per page not a number' => [['per_page' => 'abc'], 'per_page', 'The per page field must be an integer.'],
            'page zero' => [['page' => 0], 'page', 'The page field must be at least 1.'],
            'page not a number' => [['page' => 'abc'], 'page', 'The page field must be an integer.'],
            'unread neither true nor false' => [['unread' => 'yes'], 'unread', 'The selected unread is invalid.'],
            'unread as a number' => [['unread' => '1'], 'unread', 'The selected unread is invalid.'],
            'notification type unknown' => [['notification_type' => 'birthday'], 'notification_type', 'The selected notification type is invalid.'],
            'notification type as a list' => [['notification_type' => ['team_welcome']], 'notification_type', 'The notification type field must be a string.'],
            'within one date' => [['within' => '2026-04-01'], 'within', 'The within filter must be two ISO-8601 (YYYY-MM-DD) dates separated by a comma.'],
            'within impossible date' => [['within' => '2026-02-01,2026-02-31'], 'within', 'The within filter must be two ISO-8601 (YYYY-MM-DD) dates separated by a comma.'],
            'within as a list' => [['within' => ['2026-04-01,2026-04-30']], 'within', 'The within field must be a string.'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideEmptyInboxFilterValues(): array
    {
        return [
            'empty unread' => ['unread', ''],
            'blank unread' => ['unread', ' '],
            'empty page' => ['page', ''],
            'blank page' => ['page', ' '],
            'empty per_page' => ['per_page', ''],
            'blank per_page' => ['per_page', ' '],
            'empty notification_type' => ['notification_type', ''],
            'blank notification_type' => ['notification_type', ' '],
            'empty within' => ['within', ''],
            'blank within' => ['within', ' '],
        ];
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
     * A Contoso notice of a kind production sends with the company, sent to the member at $sentAt; its id.
     */
    protected function aNoticeSentAt(string $sentAt, NotificationType $notificationType): string
    {
        $this->travelTo($sentAt);

        return $this->aNotificationFor($this->member, $notificationType, $this->company);
    }
}
