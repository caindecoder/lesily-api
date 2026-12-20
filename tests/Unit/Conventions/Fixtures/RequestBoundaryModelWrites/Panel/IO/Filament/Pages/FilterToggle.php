<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Filament\Tables\Filters\Filter;

class FilterToggle
{
    public function run(): void
    {
        Filter::make('overdue')->toggle();
    }
}
