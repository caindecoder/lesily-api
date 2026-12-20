<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\XIO\Filament;

use App\Models\User;

class SavesAModel
{
    public function run(User $user): void
    {
        $user->save();
    }
}
