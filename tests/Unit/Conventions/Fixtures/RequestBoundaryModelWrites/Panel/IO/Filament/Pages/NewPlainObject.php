<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Illuminate\Support\Collection;

class NewPlainObject
{
    public function run(): void
    {
        new Collection([]);
    }
}
