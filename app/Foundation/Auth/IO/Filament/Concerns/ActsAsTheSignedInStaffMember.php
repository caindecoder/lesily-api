<?php

namespace App\Foundation\Auth\IO\Filament\Concerns;

use App\Models\User;
use Filament\Facades\Filament;
use App\Foundation\AuditTrail\Values\RequestOrigin;

trait ActsAsTheSignedInStaffMember
{
    protected function platformAdmin(): User
    {
        /** @var User $platformAdmin */
        $platformAdmin = Filament::auth()->user();

        return $platformAdmin;
    }

    protected function requestOrigin(): RequestOrigin
    {
        return RequestOrigin::fromRequest(request());
    }
}
