<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Http\ControllersX;

use App\Models\User;

class SavesAModel
{
    public function run(User $user): void
    {
        $user->save();
    }
}
