<?php

namespace App\Foundation\Notifications\UseCases\Interactors;

use App\Models\User;
use App\Foundation\Notifications\Values\NotificationInbox;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;

class ListNotificationsInteractor
{
    public function execute(ListNotificationsCommand $listNotificationsCommand, User $actor): NotificationInbox
    {
        return new NotificationInbox(
            $actor->notifications()
                ->reorder()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(perPage: $listNotificationsCommand->perPage ?? 15, page: $listNotificationsCommand->page ?? 1),
            $actor->notifications()->whereNull('read_at')->count(),
        );
    }
}
