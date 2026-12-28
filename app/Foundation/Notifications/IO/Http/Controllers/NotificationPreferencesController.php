<?php

namespace App\Foundation\Notifications\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Foundation\Notifications\UseCases\Queries\EmailPreferences;
use App\Foundation\Notifications\IO\Http\Resources\EmailPreferenceResource;
use App\Foundation\Notifications\UseCases\Commands\ChangeNotificationPreferencesCommand;
use App\Foundation\Notifications\UseCases\Interactors\ChangeNotificationPreferencesInteractor;

class NotificationPreferencesController extends Controller
{
    public function show(Request $request, EmailPreferences $emailPreferences): AnonymousResourceCollection
    {
        /** @var User $actor */
        $actor = $request->user();

        return EmailPreferenceResource::collection($emailPreferences->of($actor));
    }

    public function update(Request $request, ChangeNotificationPreferencesInteractor $changeNotificationPreferencesInteractor): AnonymousResourceCollection
    {
        $changeNotificationPreferencesCommand = ChangeNotificationPreferencesCommand::validateAndCreate($request);

        /** @var User $actor */
        $actor = $request->user();

        return EmailPreferenceResource::collection(
            $changeNotificationPreferencesInteractor->execute($actor, $changeNotificationPreferencesCommand, RequestOrigin::fromRequest($request)),
        );
    }
}
