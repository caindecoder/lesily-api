<?php

namespace App\Foundation\Notifications\Entities;

use Carbon\Carbon;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * @property string $id
 * @property string $type
 * @property string $notifiable_type
 * @property string $notifiable_id
 * @property ?string $company_id
 * @property array<string, mixed> $data
 * @property ?Carbon $read_at
 * @property Carbon $created_at
 * @property ?Carbon $updated_at
 * @property-read Model $notifiable
 */
class Notification extends DatabaseNotification
{
    /**
     * The person's own notices that belong to no company or to a company they are still a member of.
     *
     * @param  Builder<self>  $notifications
     */
    protected function scopeVisibleTo(Builder $notifications, User $recipient): void
    {
        $notifications
            ->whereMorphedTo('notifiable', $recipient)
            ->where(fn (Builder $builder): Builder => $builder
                ->whereNull('company_id')
                ->orWhereIn('company_id', $recipient->companies()->select('companies.id')));
    }
}
