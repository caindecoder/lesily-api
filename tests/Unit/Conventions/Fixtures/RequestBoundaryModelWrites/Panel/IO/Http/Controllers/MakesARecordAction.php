<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Http\Controllers;

use Filament\Actions\EditAction;
use Filament\Actions\DeleteAction;

class MakesARecordAction
{
    public function run(): void
    {
        EditAction::make('x');
        new DeleteAction('x');
    }
}
