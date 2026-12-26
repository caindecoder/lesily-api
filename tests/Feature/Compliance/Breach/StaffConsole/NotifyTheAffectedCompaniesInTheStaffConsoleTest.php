<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Filament\Actions\Action;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Events\BreachCompaniesNotified;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class NotifyTheAffectedCompaniesInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string COMPANIES_NOTIFIED = 'The affected companies are notified.';

    // Sad
    #[Test]
    public function when_the_companies_were_notified_after_the_page_opened_then_the_notice_is_refused_and_the_page_reloads(): void
    {
        // Given a recorded incident on Contoso open on its page, then its companies notified by another request
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);
        $this->notifyTheCompaniesOf($breachId, $this->contosoCompany);

        // When staff notify the companies from the page they had open
        $testable->callAction('notifyCompanies');

        // Then the refusal is shown, the page reloads, and the companies are not notified a second time
        $this->assertBreachActionRefused($testable, $breachId, 'Only a recorded breach incident can have its companies notified; this incident is companies_notified.');
        $this->assertNotNotifiedFromThePage($breachId);
    }

    // Edge
    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    #[Test]
    #[DataProvider('provideStagesAndNotifyOffer')]
    public function when_the_incident_is_in_a_given_stage_then_notify_is_offered_only_while_recorded(string $stage, bool $isOffered): void
    {
        // Given an incident at that stage
        $breachIncident = $this->anIncidentAt($stage, $this->aPlatformAdmin());

        // When staff open its page
        $testable = $this->reviewTheBreachIncident($breachIncident->getKey());

        // Then notifying the companies is offered only while the incident is recorded
        $isOffered ? $testable->assertActionVisible('notifyCompanies') : $testable->assertActionHidden('notifyCompanies');
    }

    // Happy
    #[Test]
    public function when_staff_confirm_the_notice_then_the_companies_are_notified_and_the_page_shows_it(): void
    {
        // Given a recorded incident on Contoso, open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff confirm notifying the affected companies
        $testable->callAction('notifyCompanies');

        // Then the companies are notified, the success is shown after a confirmation, and the page reloads
        $this->assertNotifiedFromThePage($testable, $breachId);
    }

    #[Test]
    public function when_staff_confirm_the_notice_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given a recorded incident on Contoso, open on its page from a known device, its notice waiting for confirmation
        $this->fromADevice();
        $breachId = $this->aRecordedIncident();
        $snapshot = $this->mountedOnTheConsole($this->openTheBreachIncidentAs($this->platformAdmin, $breachId), ReviewBreachIncident::class, 'notifyCompanies');

        // When staff confirm the notice
        $response = $this->submitToTheConsole($snapshot, [], 'callMountedAction');

        // Then the notice's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    protected function assertNotNotifiedFromThePage(string $breachId): void
    {
        $this->assertSame(1, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachCompaniesNotified::class)->count());
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_companies_notified', 'subject_id' => $breachId]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideStagesAndNotifyOffer(): array
    {
        return [
            'recorded' => ['recorded', true],
            'companies notified' => ['companies_notified', false],
            'resolved' => ['resolved', false],
            'false alarm' => ['false_alarm', false],
        ];
    }

    protected function assertNotifiedFromThePage(Testable $testable, string $breachId): void
    {
        $this->assertSame(1, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachCompaniesNotified::class)->count());
        $this->assertDatabaseHas('audit_trail', ['action' => 'breach_companies_notified', 'severity' => 'critical', 'subject_id' => $breachId]);
        $this->assertSame(BreachStage::CompaniesNotified, BreachIncidentRecord::query()->findOrFail($breachId)->stage);
        $testable->assertActionExists('notifyCompanies', fn (Action $action): bool => $action->isConfirmationRequired());
        $this->assertBreachActionSucceeded($testable, $breachId, self::COMPANIES_NOTIFIED);
    }
}
