<?php

namespace Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Http\Controllers;

use App\Companies\UseCases\Interactors\ViewPlatformDashboardInteractor;

class ThinController
{
    public function run(): void
    {
        app(ViewPlatformDashboardInteractor::class)->execute();
    }
}
