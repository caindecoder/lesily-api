<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use PHPUnit\Framework\Attributes\Test;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachAmended;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class AmendABreachIncidentInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string BREACH_CORRECTED = 'The breach incident is corrected.';

    protected const string CORRECTION_REASON = 'The discovery time was read from the wrong log.';

    // Sad
    #[Test]
    public function when_staff_amend_without_a_reason_then_the_field_shows_why_and_nothing_changes(): void
    {
        // Given a recorded incident open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff amend it without a reason
        $testable->callAction('amendBreach', data: ['reason' => '']);

        // Then the field shows why, and nothing changes
        $testable->assertHasActionErrors(['reason' => 'The reason field is required.']);
        $this->assertNotAmended($breachId);
    }

    #[Test]
    public function when_staff_clear_the_discovery_date_then_the_field_shows_why_and_nothing_changes(): void
    {
        // Given a recorded incident open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff clear the discovery date, giving a reason
        $testable->callAction('amendBreach', data: ['reason' => self::CORRECTION_REASON, 'dateDiscovered' => null]);

        // Then the field shows why, and nothing changes
        $testable->assertHasActionErrors(['dateDiscovered' => 'The date discovered field is required.']);
        $this->assertNotAmended($breachId);
    }

    #[Test]
    public function when_the_amendment_changes_nothing_then_the_refusal_is_shown_and_the_page_reloads(): void
    {
        // Given a recorded incident open on its page, its form filled with what it holds
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff send the form with a reason and every fact unchanged
        $testable->callAction('amendBreach', data: ['reason' => self::CORRECTION_REASON]);

        // Then the refusal is shown, the page reloads, and nothing changes
        $this->assertBreachActionRefused($testable, $breachId, 'Nothing to amend: every value sent matches the incident.');
        $this->assertNotAmended($breachId);
    }

    #[Test]
    public function when_the_incident_is_closed_as_a_false_alarm_after_its_page_opened_then_the_amendment_is_refused(): void
    {
        // Given a recorded incident open on its page, then closed as a false alarm by another request
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);
        BreachIncident::retrieve($breachId)->markFalseAlarm($this->aFalseAlarmFor($breachId), $this->platformAdmin)->persist();

        // When staff send a correction from the page they had open
        $testable->callAction('amendBreach', data: ['reason' => self::CORRECTION_REASON, 'description' => 'A payroll export reached a supplier\'s shared mailbox.']);

        // Then the refusal is shown, the page reloads, and nothing changes
        $this->assertBreachActionRefused($testable, $breachId, 'A breach incident marked as a false alarm cannot be amended.');
        $this->assertNotAmended($breachId);
    }

    // Edge
    /**
     * @param  'recorded'|'companies_notified'|'resolved'|'false_alarm'  $stage
     */
    #[Test]
    #[DataProvider('provideStagesAndAmendOffer')]
    public function when_the_incident_is_in_a_given_stage_then_amend_is_offered_only_while_it_is_open(string $stage, bool $isOffered): void
    {
        // Given an incident at that stage
        $breachIncident = $this->anIncidentAt($stage, $this->aPlatformAdmin());

        // When staff open its page
        $testable = $this->reviewTheBreachIncident($breachIncident->getKey());

        // Then a correction is offered only while the incident is open
        $isOffered ? $testable->assertActionVisible('amendBreach') : $testable->assertActionHidden('amendBreach');
    }

    #[Test]
    #[DataProvider('provideFactsLockedByTheNotices')]
    public function when_the_companies_are_notified_then_the_locked_facts_are_read_only(string $field): void
    {
        // Given an incident whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff open the correction form
        $testable->mountAction('amendBreach');

        // Then the fact is read-only, and no company row can be added or removed
        $this->assertFactIsReadOnly($testable, str_replace('{row}', $this->companyRowKeyOf($testable), $field));
    }

    #[Test]
    public function when_the_incident_is_only_recorded_then_every_fact_is_editable(): void
    {
        // Given a recorded incident open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff open the correction form
        $testable->mountAction('amendBreach');

        // Then the discovery date, the severity and the company rows can be changed
        $this->assertEveryFactIsEditable($testable);
    }

    #[Test]
    public function when_a_company_count_is_corrected_after_the_notices_then_the_correction_is_stored(): void
    {
        // Given an incident whose companies were notified, its correction form open
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $testable = $this->reviewTheBreachIncident($breachId)->mountAction('amendBreach');

        // When staff raise Contoso's count from 40 to 55, giving a reason
        $testable->fillForm(['reason' => self::CORRECTION_REASON, 'companies.'.$this->companyRowKeyOf($testable).'.estimatedCount' => 55])
            ->callMountedAction();

        // Then the count's correction is stored, the success is shown, and the page reloads
        $this->assertCorrectionStored($breachId, [
            ['field' => 'estimated_count', 'companyId' => $this->contosoCompany->getKey(), 'old' => 40, 'new' => 55],
        ]);
        $this->assertBreachActionSucceeded($testable, $breachId, self::BREACH_CORRECTED);
    }

    // Happy
    #[Test]
    public function when_staff_amend_facts_with_a_reason_then_the_correction_is_stored_and_the_page_shows_it(): void
    {
        // Given a recorded incident open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff correct what happened, when it was found and how severe it is, giving a reason
        $testable->callAction('amendBreach', data: [
            'reason' => self::CORRECTION_REASON,
            'description' => 'A payroll export reached a supplier\'s shared mailbox.',
            'dateDiscovered' => '2026-05-04 13:42:07',
            'severity' => 'medium',
        ]);

        // Then the correction is stored with those three changes, the success is shown, and the page reloads
        $this->assertCorrectionStored($breachId, [
            ['field' => 'description', 'companyId' => null, 'old' => 'A payroll export was emailed to the wrong recipient.', 'new' => 'A payroll export reached a supplier\'s shared mailbox.'],
            ['field' => 'date_discovered', 'companyId' => null, 'old' => '2026-05-04T14:00:00Z', 'new' => '2026-05-04T13:42:07Z'],
            ['field' => 'severity', 'companyId' => null, 'old' => 'high', 'new' => 'medium'],
        ]);
        $this->assertBreachActionSucceeded($testable, $breachId, self::BREACH_CORRECTED);
    }

    protected function assertNotAmended(string $breachId): void
    {
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', BreachAmended::class)->where('aggregate_uuid', $breachId)->count());
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_amended']);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideStagesAndAmendOffer(): array
    {
        return [
            'recorded' => ['recorded', true],
            'companies notified' => ['companies_notified', true],
            'resolved' => ['resolved', false],
            'false alarm' => ['false_alarm', false],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideFactsLockedByTheNotices(): array
    {
        return [
            'the discovery date' => ['dateDiscovered'],
            'the severity' => ['severity'],
            'a row\'s company' => ['companies.{row}.companyId'],
        ];
    }

    protected function assertFactIsReadOnly(Testable $testable, string $field): void
    {
        $testable->assertFormFieldIsDisabled($field);
        $testable->assertFormFieldExists('companies', fn (Repeater $repeater): bool => ! $repeater->isAddable() && ! $repeater->isDeletable());
    }

    protected function companyRowKeyOf(Testable $testable): string
    {
        $companyRows = $testable->get('mountedActions.0.data.companies');
        $this->assertIsArray($companyRows);
        $this->assertCount(1, $companyRows);
        $companyRowKey = array_key_first($companyRows);
        $this->assertIsString($companyRowKey);

        return $companyRowKey;
    }

    protected function assertEveryFactIsEditable(Testable $testable): void
    {
        $testable->assertFormFieldIsEnabled('dateDiscovered');
        $testable->assertFormFieldIsEnabled('severity');
        $testable->assertFormFieldIsEnabled('companies.'.$this->companyRowKeyOf($testable).'.companyId');
        $testable->assertFormFieldExists('companies', fn (Repeater $repeater): bool => $repeater->isAddable() && $repeater->isDeletable());
    }

    /**
     * @param  list<array{field: string, companyId: ?string, old: mixed, new: mixed}>  $changes
     */
    protected function assertCorrectionStored(string $breachId, array $changes): void
    {
        $properties = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachAmended::class)->sole()->event_properties;
        $this->assertEquals($changes, $properties['changes']);
        $this->assertSame([self::CORRECTION_REASON, $this->platformAdmin->getKey()], [$properties['reason'], $properties['amendedByUserId']]);
        $this->assertDatabaseHas('audit_trail', ['action' => 'breach_amended', 'severity' => 'critical', 'subject_id' => $breachId]);
    }
}
