<?php

namespace App\Foundation\Notifications\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use App\Foundation\Notifications\IO\Http\Resources\NotificationCollection;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;
use App\Foundation\Notifications\UseCases\Interactors\ListNotificationsInteractor;

class NotificationsController extends Controller
{
    public function index(Request $request, ListNotificationsInteractor $listNotificationsInteractor): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $notificationInbox = $listNotificationsInteractor->execute(ListNotificationsCommand::fromQuery($request), $actor);

        return (new NotificationCollection($notificationInbox->databaseNotifications))
            ->additional(['unread_count' => $notificationInbox->unreadCount])
            ->response($request);
    }
}
