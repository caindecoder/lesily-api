<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Models\User;

class DynamicNames
{
    public function run(User $user, string $method, string $class): void
    {
        $user->{$method}();
        $class::create();
    }
}
