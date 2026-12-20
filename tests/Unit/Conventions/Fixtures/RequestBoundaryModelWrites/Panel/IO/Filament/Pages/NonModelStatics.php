<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use Carbon\CarbonPeriod;
use Spatie\LaravelData\Casts\Uncastable;

class NonModelStatics
{
    public function run(): void
    {
        CarbonPeriod::create();
        Uncastable::create();
    }
}
