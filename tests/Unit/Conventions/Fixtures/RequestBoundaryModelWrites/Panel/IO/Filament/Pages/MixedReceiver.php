<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

class MixedReceiver
{
    public function run(mixed $record): void
    {
        $record->save();
    }
}
