<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Components;

use App\Models\User;

class SavesAModel
{
    public function run(User $user): void
    {
        $user->save();
    }
}
