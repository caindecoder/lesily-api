<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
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

    protected function openTheBreachIncidentAs(User $user, string $breachIncidentId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/breach-incidents/'.$breachIncidentId));
    }

    protected function openTheBreachQueueAs(User $user, string $query = ''): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/breach-incidents'.$query));
    }

    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    protected function anIncidentAt(string $stage, User $otherUser): BreachIncidentRecord
    {
        $breachIncident = (match ($stage) {
            'recorded' => $this->anIncident(),
            'companies_notified' => $this->anIncident()->companiesNotified(),
            'resolved' => $this->anIncident()->resolved()->closedBy($otherUser),
            'false_alarm' => $this->anIncident()->falseAlarm()->closedBy($otherUser),
        })->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $this->contosoCompany)->notified()->createOne();

        return $breachIncident;
    }

    protected function assertBreachActionSucceeded(Testable $testable, string $breachIncidentId, string $title): void
    {
        $testable->assertNotified(Notification::make()->title($title)->success());
        $testable->assertHasNoActionErrors();
        $testable->assertRedirect(ReviewBreachIncident::getUrl(['breachIncident' => $breachIncidentId]));
    }

    protected function assertBreachActionRefused(Testable $testable, string $breachIncidentId, string $message): void
    {
        $testable->assertNotified(Notification::make()->title($message)->danger());
        $testable->assertHasNoActionErrors();
        $testable->assertRedirect(ReviewBreachIncident::getUrl(['breachIncident' => $breachIncidentId]));
    }
}
