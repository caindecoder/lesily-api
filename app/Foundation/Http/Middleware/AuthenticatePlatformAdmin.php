<?php

namespace App\Foundation\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Models\Contracts\FilamentUser;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The staff panel's gate: a signed-in person who may not enter is answered
 * "not found" instead of Filament's 403 (the s143 no-information rule);
 * everyone else meets Filament's own check.
 */
class AuthenticatePlatformAdmin extends Authenticate
{
    /**
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();

        if ($user instanceof FilamentUser && ! $user->canAccessPanel(Filament::getDefaultPanel())) {
            throw new NotFoundHttpException;
        }

        parent::authenticate($request, $guards);
    }
}
