<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Filament\Actions\Action;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Events\BreachMarkedFalseAlarm;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class MarkABreachIncidentAFalseAlarmInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string CLOSED_AS_A_FALSE_ALARM = 'The breach incident is closed as a false alarm.';

    protected const string REASON = 'The alert matched the company\'s own test export.';

    protected const string FINDINGS = 'No file left the company; the export went to its own test mailbox.';

    // Sad
    #[Test]
    public function when_staff_close_it_without_findings_then_the_field_shows_why_and_nothing_changes(): void
    {
        // Given a recorded incident on Contoso, open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff close it as a false alarm without findings
        $testable->callAction('markFalseAlarm', data: ['reason' => self::REASON, 'findings' => '']);

        // Then the field shows why, and the incident stays open
        $testable->assertHasActionErrors(['findings' => 'The findings field is required.']);
        $this->assertNotClosedAsAFalseAlarm($breachId, BreachStage::Recorded);
    }

    #[Test]
    public function when_the_companies_were_notified_after_the_page_opened_then_the_false_alarm_is_refused_and_the_page_reloads(): void
    {
        // Given a recorded incident on Contoso open on its page, then its companies notified by another request
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);
        $this->notifyTheCompaniesOf($breachId, $this->contosoCompany);

        // When staff close it as a false alarm from the page they had open
        $testable->callAction('markFalseAlarm', data: ['reason' => self::REASON, 'findings' => self::FINDINGS]);

        // Then the refusal is shown, the page reloads, and the incident is not closed
        $this->assertBreachActionRefused($testable, $breachId, 'A breach incident is marked a false alarm only before its companies are notified.');
        $this->assertNotClosedAsAFalseAlarm($breachId, BreachStage::CompaniesNotified);
    }

    // Edge
    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    #[Test]
    #[DataProvider('provideStagesAndFalseAlarmOffer')]
    public function when_the_incident_is_in_a_given_stage_then_false_alarm_is_offered_only_while_recorded(string $stage, bool $isOffered): void
    {
        // Given an incident at that stage
        $breachIncident = $this->anIncidentAt($stage, $this->aPlatformAdmin());

        // When staff open its page
        $testable = $this->reviewTheBreachIncident($breachIncident->getKey());

        // Then closing it as a false alarm is offered only while the incident is recorded
        $isOffered ? $testable->assertActionVisible('markFalseAlarm') : $testable->assertActionHidden('markFalseAlarm');
    }

    #[Test]
    public function when_staff_mark_a_false_alarm_with_spaces_around_its_reason_and_findings_then_they_are_stored_without_them(): void
    {
        // Given a recorded incident on Contoso, open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff confirm closing it as a false alarm, typing spaces around its reason and findings
        $testable->callAction('markFalseAlarm', data: ['reason' => $this->withSpacesAround(self::REASON), 'findings' => $this->withSpacesAround(self::FINDINGS)]);

        // Then the incident is closed with both texts as typed between the spaces, and the page reloads
        $this->assertClosedAsAFalseAlarmFromThePage($testable, $breachId);
    }

    // Happy
    #[Test]
    public function when_staff_confirm_the_false_alarm_with_its_reason_and_findings_then_it_is_closed_as_entered_and_the_page_shows_it(): void
    {
        // Given a recorded incident on Contoso, open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff confirm closing it as a false alarm with its reason and findings
        $testable->callAction('markFalseAlarm', data: ['reason' => self::REASON, 'findings' => self::FINDINGS]);

        // Then the incident is closed as entered, the success is shown after a confirmation, and the page reloads
        $this->assertClosedAsAFalseAlarmFromThePage($testable, $breachId);
    }

    #[Test]
    public function when_staff_mark_a_false_alarm_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given a recorded incident on Contoso, open on its page from a known device, its false-alarm form open
        $this->fromADevice();
        $breachId = $this->aRecordedIncident();
        $snapshot = $this->mountedOnTheConsole($this->openTheBreachIncidentAs($this->platformAdmin, $breachId), ReviewBreachIncident::class, 'markFalseAlarm');

        // When staff submit the form with its reason and findings
        $response = $this->submitTheMountedForm($snapshot, ['reason' => self::REASON, 'findings' => self::FINDINGS]);

        // Then the false alarm's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
    }

    protected function assertNotClosedAsAFalseAlarm(string $breachId, BreachStage $breachStage): void
    {
        $this->assertSame(0, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachMarkedFalseAlarm::class)->count());
        $this->assertSame($breachStage, BreachIncidentRecord::query()->findOrFail($breachId)->stage);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideStagesAndFalseAlarmOffer(): array
    {
        return [
            'recorded' => ['recorded', true],
            'companies notified' => ['companies_notified', false],
            'resolved' => ['resolved', false],
            'false alarm' => ['false_alarm', false],
        ];
    }

    protected function assertClosedAsAFalseAlarmFromThePage(Testable $testable, string $breachId): void
    {
        $breachIncident = BreachIncidentRecord::query()->findOrFail($breachId);
        $this->assertSame([BreachStage::FalseAlarm, self::REASON, self::FINDINGS, 1], [$breachIncident->stage, $breachIncident->false_alarm_reason, $breachIncident->false_alarm_findings, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachMarkedFalseAlarm::class)->count()]);
        $this->assertDatabaseHas('audit_trail', ['action' => 'breach_marked_false_alarm', 'severity' => 'critical', 'subject_id' => $breachId]);
        $testable->assertActionExists('markFalseAlarm', fn (Action $action): bool => $action->isConfirmationRequired());
        $this->assertBreachActionSucceeded($testable, $breachId, self::CLOSED_AS_A_FALSE_ALARM);
    }
}
