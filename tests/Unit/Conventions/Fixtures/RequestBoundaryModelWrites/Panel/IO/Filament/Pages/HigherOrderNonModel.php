<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Illuminate\Support\Collection;
use Filament\Tables\Filters\Filter;

class HigherOrderNonModel
{
    /**
     * @param  Collection<int, Filter>  $filters
     */
    public function run(Collection $filters): void
    {
        $filters->each->toggle();
    }
}
