<?php

namespace App\Foundation\Notifications\IO\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use App\Foundation\Notifications\UseCases\Commands\ListNotificationsCommand;

class NotificationsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        ListNotificationsCommand::fromQuery($request);

        return new JsonResponse(['data' => []]);
    }
}
