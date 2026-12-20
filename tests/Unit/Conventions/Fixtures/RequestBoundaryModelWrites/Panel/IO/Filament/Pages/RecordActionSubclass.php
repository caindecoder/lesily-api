<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

class RecordActionSubclass
{
    public function run(): void
    {
        ArchiveAction::make('archive');
    }
}
