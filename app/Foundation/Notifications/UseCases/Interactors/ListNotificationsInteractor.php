<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use App\Foundation\Notifications\Entities\Notification;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Values\NotificationInbox;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;

class ListNotificationsInteractor
{
    public function execute(ListNotificationsCommand $listNotificationsCommand, User $actor): NotificationInbox
    {
        return new NotificationInbox(
            Notification::query()->visibleTo($actor)
                ->when($listNotificationsCommand->unread === true, fn (Builder $builder): Builder => $builder->whereNull('read_at'))
                ->when($listNotificationsCommand->notificationType, fn (Builder $builder, NotificationType $notificationType): Builder => $builder->where('data->notification_type', $notificationType))
                ->when($listNotificationsCommand->within, fn (Builder $builder, CarbonPeriod $carbonPeriod): Builder => $builder
                    ->where('created_at', '>=', $carbonPeriod->getStartDate())
                    ->where('created_at', '<', $carbonPeriod->getIncludedEndDate()->toImmutable()->addDay()))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(perPage: $listNotificationsCommand->perPage ?? 15, page: $listNotificationsCommand->page ?? 1),
            Notification::query()->visibleTo($actor)->whereNull('read_at')->count(),
        );
    }
}
