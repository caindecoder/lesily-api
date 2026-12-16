<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Livewire\Livewire;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Tests\Feature\Compliance\Breach\BreachIncidentsTestCase;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;

abstract class BreachStaffConsoleTestCase extends BreachIncidentsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    protected function reviewTheBreachIncident(string $breachIncidentId): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ReviewBreachIncident::class, ['breachIncident' => $breachIncidentId]);
    }
}
