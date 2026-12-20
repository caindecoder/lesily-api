<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Http\Controllers;

use App\Models\User;

class SavesAModel
{
    public function run(User $user): void
    {
        $user->save();
        User::create([]);
    }
}
