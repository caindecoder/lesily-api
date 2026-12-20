<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Actions\DeleteAction;

class AnonymousRecordAction
{
    public function run(): void
    {
        new class('x') extends DeleteAction {};
    }
}
