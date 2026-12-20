<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Illuminate\Contracts\Auth\Authenticatable;

class InterfaceReceiver
{
    public function run(Authenticatable $user): void
    {
        $user->save();
    }
}
