<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use App\Foundation\AuditTrail\Values\RequestOrigin;

trait ActsAsTheSignedInStaffMember
{
    protected function platformAdmin(): User
    {
        /** @var User */
        return Filament::auth()->user();
    }

    protected function requestOrigin(): RequestOrigin
    {
        return RequestOrigin::fromRequest(request());
    }

    protected function notifyRefusal(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }
}
