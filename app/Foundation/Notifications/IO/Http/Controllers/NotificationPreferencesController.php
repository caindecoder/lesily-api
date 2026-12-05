<?php

namespace App\Foundation\Notifications\IO\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Foundation\Notifications\Entities\NotificationPreference;
use App\Foundation\Notifications\IO\Http\Resources\EmailPreferenceResource;

class NotificationPreferencesController extends Controller
{
    public function show(Request $request): AnonymousResourceCollection
    {
        /** @var User $actor */
        $actor = $request->user();

        return EmailPreferenceResource::collection(NotificationPreference::emailPreferencesOf($actor));
    }
}
