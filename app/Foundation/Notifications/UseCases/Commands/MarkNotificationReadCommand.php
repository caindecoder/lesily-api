<?php

namespace App\Foundation\Notifications\UseCases\Commands;

use Spatie\LaravelData\Data;
use App\Foundation\UseCases\Attributes\OpaqueString;

class MarkNotificationReadCommand extends Data
{
    #[OpaqueString('a notification id - its first read is the interactor\'s caller-scoped lookup, so another person\'s or a hidden company\'s id is a 404')]
    public string $notificationId;

    /**
     * Every key is server-sourced (the route id) and carries no rule (amendment AQ);
     * the method stays because the AQ guard requires one on every controller-referenced command.
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [];
    }
}
