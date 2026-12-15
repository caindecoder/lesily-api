<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Illuminate\Support\Facades\URL;
use Tests\Feature\Compliance\Breach\BreachIncidentsTestCase;

abstract class BreachStaffConsoleTestCase extends BreachIncidentsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }
}
