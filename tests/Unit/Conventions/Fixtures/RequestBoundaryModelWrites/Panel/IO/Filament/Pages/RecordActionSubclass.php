<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Actions\DeleteAction;

class ArchiveAction extends DeleteAction {}

class RecordActionSubclass
{
    public function run(): void
    {
        ArchiveAction::make('archive');
    }
}
