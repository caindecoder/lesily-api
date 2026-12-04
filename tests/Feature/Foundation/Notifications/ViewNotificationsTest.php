<?php

namespace Tests\Feature\Foundation\Notifications;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsFilterEmptyValueRejection;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;

class ViewNotificationsTest extends NotificationsTestCase
{
    use AssertsFilterEmptyValueRejection;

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
        ];
    }
}
