<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Http\Controllers;

use Filament\Actions\EditAction;

class MakesARecordAction
{
    public function run(): void
    {
        EditAction::make('x');
    }
}
