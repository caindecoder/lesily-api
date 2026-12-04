<?php

namespace App\Foundation\Notifications\UseCases\Commands;

use Illuminate\Validation\Rule;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\BuiltinTypeCast;
use Spatie\LaravelData\Attributes\MapInputName;
use App\Foundation\UseCases\Commands\QueryCommand;
use App\Foundation\Notifications\Enums\NotificationType;
use Spatie\LaravelData\Support\Validation\ValidationContext;

class ListNotificationsCommand extends QueryCommand
{
    /**
     * @var list<string>
     */
    protected const array QUERY_KEY_WHITELIST = ['unread', 'notification_type', 'page', 'per_page'];

    #[WithCast(BuiltinTypeCast::class, 'bool')]
    public ?bool $unread = null;

    #[MapInputName('notification_type')]
    public ?NotificationType $notificationType = null;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...parent::rules($context),
            'unread' => ['filled', 'sometimes', Rule::in(['true', 'false'])],
            'notification_type' => ['filled', 'sometimes', 'string', Rule::enum(NotificationType::class)],
        ];
    }
}
