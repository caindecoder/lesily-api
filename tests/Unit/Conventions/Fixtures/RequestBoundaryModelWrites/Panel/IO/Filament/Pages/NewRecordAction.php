<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Actions\DeleteAction;

class NewRecordAction
{
    public function run(): void
    {
        new DeleteAction('x');
    }
}
