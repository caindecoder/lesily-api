<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Tests\Feature\Compliance\Breach\BreachIncidentsTestCase;
use App\Compliance\Breach\IO\Filament\Pages\ListBreachIncidents;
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

    protected function browseTheBreachQueue(?string $companyId = null): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::withQueryParams($companyId === null ? [] : ['company' => $companyId])
            ->test(ListBreachIncidents::class);
    }

    protected function openTheBreachQueueAs(User $user, string $query = ''): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/breach-incidents'.$query));
    }
}
