<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages;

use App\Companies\UseCases\Interactors\ViewPlatformDashboardInteractor;

class ThinPage
{
    public function run(): void
    {
        app(ViewPlatformDashboardInteractor::class)->execute();
    }
}
