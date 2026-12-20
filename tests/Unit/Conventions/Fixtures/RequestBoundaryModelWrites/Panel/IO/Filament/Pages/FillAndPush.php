<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Schemas\Schema;

class FillAndPush
{
    public function run(Schema $schema): void
    {
        $schema->fill([]);
        collect()->push(1);
    }
}
