<?php

namespace App\Foundation\Notifications\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use App\Foundation\Notifications\IO\Http\Resources\NotificationResource;
use App\Foundation\Notifications\IO\Http\Resources\NotificationCollection;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;
use App\Foundation\Notifications\UseCases\Commands\MarkNotificationReadCommand;
use App\Foundation\Notifications\UseCases\Interactors\ListNotificationsInteractor;
use App\Foundation\Notifications\UseCases\Interactors\MarkNotificationReadInteractor;
use App\Foundation\Notifications\UseCases\Interactors\MarkAllNotificationsReadInteractor;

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

    public function read(Request $request, string $notificationId, MarkNotificationReadInteractor $markNotificationReadInteractor): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $markedNotification = $markNotificationReadInteractor->execute(
            MarkNotificationReadCommand::validateAndCreate(['notificationId' => $notificationId]),
            $actor,
        );

        return (new NotificationResource($markedNotification->notification))
            ->additional(['unread_count' => $markedNotification->unreadCount])
            ->response($request);
    }

    public function readAll(Request $request, MarkAllNotificationsReadInteractor $markAllNotificationsReadInteractor): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        $markAllNotificationsReadInteractor->execute($actor);

        return response()->noContent();
    }
}
