<?php

namespace App\Foundation\Notifications\UseCases\Commands;

use Spatie\LaravelData\Data;
use Illuminate\Validation\Rule;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Entities\EmailPreference;
use App\Foundation\Notifications\UseCases\Rules\SwitchableEmail;

class ChangeNotificationPreferencesCommand extends Data
{
    /**
     * @var list<EmailPreference>
     */
    #[DataCollectionOf(EmailPreference::class)]
    public array $preferences;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'preferences' => ['required', 'array', 'list'],
            'preferences.*' => ['array', new SwitchableEmail],
            'preferences.*.notificationType' => ['required', Rule::enum(NotificationType::class), 'distinct'],
            'preferences.*.email' => ['required', 'boolean'],
        ];
    }
}
