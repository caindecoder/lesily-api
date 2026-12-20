<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class HigherOrderWrite
{
    /**
     * @param  Collection<int, User>  $users
     */
    public function run(Collection $users): void
    {
        $users->each->delete();
    }

    /**
     * @param  Collection<int, User|null>  $users
     */
    public function runOverNullableValues(Collection $users): void
    {
        $users->each->delete();
    }
}
