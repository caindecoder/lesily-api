<?php

namespace Tests\Feature\Compliance\Breach\StaffConsole;

use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Filament\Forms\Components\Repeater;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachAmended;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class AmendABreachIncidentInTheStaffConsoleTest extends BreachStaffConsoleTestCase
{
    protected const string BREACH_CORRECTED = 'The breach incident is corrected.';

    protected const string CORRECTION_REASON = 'The discovery time was read from the wrong log.';

    protected const string CORRECTED_DESCRIPTION = 'A payroll export reached a supplier\'s shared mailbox.';

    protected const string RECORDED_DESCRIPTION = 'A payroll export was emailed to the wrong recipient.';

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
    public function when_staff_move_the_discovery_past_the_recording_then_the_field_shows_why_and_nothing_changes(): void
    {
        // Given an incident recorded on 5 May at 09:00, open on its page today
        $this->travelTo(CarbonImmutable::parse('2026-05-05T09:00:00Z'));
        $breachId = $this->aRecordedIncident();
        $this->travelBack();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff move the discovery to 6 May, after it was recorded, giving a reason
        $testable->callAction('amendBreach', data: ['reason' => self::CORRECTION_REASON, 'dateDiscovered' => '2026-05-06 08:00:00']);

        // Then the field shows why, and nothing changes
        $testable->assertHasActionErrors(['dateDiscovered' => 'The date discovered cannot be later than when the incident was recorded.']);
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
        $testable->callAction('amendBreach', data: ['reason' => self::CORRECTION_REASON, 'description' => self::CORRECTED_DESCRIPTION]);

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
        $this->assertFactIsReadOnly($testable, str_replace('{row}', $this->companyRowKeyOf($testable, $this->contosoCompany), $field));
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
    public function when_the_companies_are_notified_then_each_fixed_row_shows_its_company_by_name_and_br_number(): void
    {
        // Given an incident on Contoso and the other company whose companies were notified, open on its page
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff open the correction form
        $testable->mountAction('amendBreach');

        // Then each fixed row shows its company by name and BR number
        $this->assertRowShowsItsCompany($testable, $this->contosoCompany);
        $this->assertRowShowsItsCompany($testable, $this->otherCompany);
    }

    #[Test]
    public function when_a_company_count_is_corrected_after_the_notices_then_the_correction_is_stored(): void
    {
        // Given an incident on Contoso and the other company whose companies were notified, its correction form open
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $testable = $this->reviewTheBreachIncident($breachId)->mountAction('amendBreach');
        $contosoRowKey = $this->companyRowKeyOf($testable, $this->contosoCompany);

        // When staff raise Contoso's count from 40 to 55, giving a reason
        $testable->fillForm(['reason' => self::CORRECTION_REASON, "companies.{$contosoRowKey}.estimatedCount" => 55])
            ->callMountedAction();

        // Then the count's correction is stored, the success is shown, and the page reloads
        $this->assertCorrectionStored($breachId, [
            ['field' => 'estimated_count', 'companyId' => $this->contosoCompany->getKey(), 'old' => 40, 'new' => 55],
        ]);
        $this->assertBreachActionSucceeded($testable, $breachId, self::BREACH_CORRECTED);
    }

    #[Test]
    public function when_staff_correct_an_incident_with_spaces_around_the_reason_and_text_then_they_are_stored_without_them(): void
    {
        // Given a recorded incident open on its page
        $breachId = $this->aRecordedIncident();
        $testable = $this->reviewTheBreachIncident($breachId);

        // When staff correct its description, typing spaces around the new text and the reason
        $testable->callAction('amendBreach', data: [
            'reason' => $this->withSpacesAround(self::CORRECTION_REASON),
            'description' => $this->withSpacesAround(self::CORRECTED_DESCRIPTION),
        ]);

        // Then the one change and its reason are stored as typed between the spaces, and the success is shown
        $this->assertCorrectionStored($breachId, [
            ['field' => 'description', 'companyId' => null, 'old' => self::RECORDED_DESCRIPTION, 'new' => self::CORRECTED_DESCRIPTION],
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

        // When staff correct every text, when it was found and how severe it is, giving a reason
        $testable->callAction('amendBreach', data: [
            'reason' => self::CORRECTION_REASON,
            'description' => self::CORRECTED_DESCRIPTION,
            'likelyConsequences' => 'The supplier\'s staff could read the salaries of 40 people.',
            'measures' => 'The supplier deleted the file and the mailbox is now off the export list.',
            'dateDiscovered' => '2026-05-04 13:42:07',
            'severity' => 'medium',
        ]);

        // Then the correction is stored with those five changes, the success is shown, and the page reloads
        $this->assertCorrectionStored($breachId, [
            ['field' => 'description', 'companyId' => null, 'old' => self::RECORDED_DESCRIPTION, 'new' => self::CORRECTED_DESCRIPTION],
            ['field' => 'likely_consequences', 'companyId' => null, 'old' => 'Salary and bank details may be read by one outside person.', 'new' => 'The supplier\'s staff could read the salaries of 40 people.'],
            ['field' => 'measures', 'companyId' => null, 'old' => 'The recipient was asked to delete the file; exports now need a second check.', 'new' => 'The supplier deleted the file and the mailbox is now off the export list.'],
            ['field' => 'date_discovered', 'companyId' => null, 'old' => '2026-05-04T14:00:00Z', 'new' => '2026-05-04T13:42:07Z'],
            ['field' => 'severity', 'companyId' => null, 'old' => 'high', 'new' => 'medium'],
        ]);
        $this->assertBreachActionSucceeded($testable, $breachId, self::BREACH_CORRECTED);
    }

    #[Test]
    public function when_staff_amend_then_its_audit_row_records_where_the_request_came_from(): void
    {
        // Given a recorded incident, open on its page from a known device, its correction form open
        $this->fromADevice();
        $breachId = $this->aRecordedIncident();
        $snapshot = $this->mountedOnTheConsole($this->openTheBreachIncidentAs($this->platformAdmin, $breachId), ReviewBreachIncident::class, 'amendBreach');

        // When staff submit a corrected description with a reason
        $response = $this->submitTheMountedForm($snapshot, ['reason' => self::CORRECTION_REASON, 'description' => self::CORRECTED_DESCRIPTION]);

        // Then the correction's audit row names the staff member, the device and this request
        $this->assertEveryRowCameFrom($response, $this->platformAdmin, AuditEntry::STAFF_ROLE_CODE);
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

    protected function companyRowKeyOf(Testable $testable, Company $company): string
    {
        $companyRows = $testable->get('mountedActions.0.data.companies');
        $this->assertIsArray($companyRows);
        $companyRowKey = array_search($company->getKey(), array_combine(array_keys($companyRows), array_column($companyRows, 'companyId')), true);
        $this->assertIsString($companyRowKey);

        return $companyRowKey;
    }

    protected function assertEveryFactIsEditable(Testable $testable): void
    {
        $testable->assertFormFieldIsEnabled('dateDiscovered');
        $testable->assertFormFieldIsEnabled('severity');
        $testable->assertFormFieldIsEnabled('companies.'.$this->companyRowKeyOf($testable, $this->contosoCompany).'.companyId');
        $testable->assertFormFieldExists('companies', fn (Repeater $repeater): bool => $repeater->isAddable() && $repeater->isDeletable());
    }

    protected function assertRowShowsItsCompany(Testable $testable, Company $company): void
    {
        $testable->assertFormFieldExists(
            'companies.'.$this->companyRowKeyOf($testable, $company).'.companyId',
            fn (Select $select): bool => $select->getOptionLabel() === "{$company->name} ({$company->br_number})",
        );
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
