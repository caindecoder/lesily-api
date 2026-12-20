<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Actions\DeleteAction;

class UpperCaseMake
{
    public function run(): void
    {
        DeleteAction::MAKE('x');
    }
}
