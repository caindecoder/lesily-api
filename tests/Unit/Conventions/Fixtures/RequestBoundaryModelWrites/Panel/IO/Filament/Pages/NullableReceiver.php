<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;

class NullableReceiver
{
    public function run(): void
    {
        User::query()->find(1)?->delete();
        $user = User::query()->find(1);
        $user->save();
    }
}
