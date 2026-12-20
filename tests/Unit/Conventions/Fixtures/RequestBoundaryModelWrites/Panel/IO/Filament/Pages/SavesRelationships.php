<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Schemas\Schema;

class SavesRelationships
{
    public function run(Schema $schema): void
    {
        $schema->saveRelationships();
    }
}
