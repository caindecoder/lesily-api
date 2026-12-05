<?php

namespace App\Foundation\Notifications\Entities;

use Carbon\Carbon;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Database\Factories\NotificationPreferenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Values\EmailPreference;

/**
 * A user's opt-out for one (notification_type, channel) pair. Absence of a row
 * means opted-in (default); enabled=false means the channel is suppressed for
 * that type — unless the notification is critical, which bypasses preferences.
 *
 * @property string $id
 * @property string $user_id
 * @property string $notification_type
 * @property string $channel
 * @property bool $enabled
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class NotificationPreference extends Model
{
    /** @use HasFactory<NotificationPreferenceFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = [
        'user_id',
        'notification_type',
        'channel',
        'enabled',
    ];

    protected $casts = [
        'enabled' => 'boolean',
    ];

    /**
     * Every notification type in its declared order with the person's email switch —
     * on where they have no row for it.
     *
     * @return list<EmailPreference>
     */
    public static function emailPreferencesOf(User $recipient): array
    {
        /** @var array<string, bool> $emailSwitches */
        $emailSwitches = static::query()->where('user_id', $recipient->getKey())->pluck('enabled', 'notification_type')->all();

        return array_map(
            fn (NotificationType $notificationType): EmailPreference => new EmailPreference(
                $notificationType,
                $emailSwitches[$notificationType->value] ?? true,
            ),
            NotificationType::cases(),
        );
    }

    protected static function newFactory(): NotificationPreferenceFactory
    {
        return NotificationPreferenceFactory::new();
    }
}
