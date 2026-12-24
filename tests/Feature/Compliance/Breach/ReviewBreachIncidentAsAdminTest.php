<?php

namespace Tests\Feature\Compliance\Breach;

use RuntimeException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachAmendment;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Compliance\Breach\Enums\BreachAmendmentField;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachAsAdminCommand;
use App\Compliance\Breach\UseCases\Interactors\ReviewBreachAsAdminInteractor;

class ReviewBreachIncidentAsAdminTest extends BreachIncidentsTestCase
{
    // Sad
    #[Test]
    #[DataProvider('provideUnknownBreachIds')]
    public function when_the_incident_does_not_exist_then_it_is_not_found(string $breachId): void
    {
        // Given another incident on the record, and no incident with this id
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff open the incident
        try {
            $this->showIncident($breachId);
            $this->fail('The unknown incident was found.');
        } catch (ModelNotFoundException $modelNotFoundException) {
            // Then it is not found and no read is recorded
            $this->assertSame(BreachIncidentRecord::class, $modelNotFoundException->getModel());
        }
        $this->assertNoDetailReadRecorded();
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_the_incident_is_not_shown(): void
    {
        // Given an incident, and an audit write that fails after its row is inserted —
        // only the read's transaction can take the row back out
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff open the incident
        try {
            $this->showIncident($breachIncident->getKey());
            $this->fail('The incident read did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then the read fails, and the evidence row was rolled back with it
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNoDetailReadRecorded();
    }

    // Edge
    #[Test]
    #[DataProvider('provideCompanyCounts')]
    public function when_some_companies_have_no_estimated_count_then_the_sum_counts_only_the_known_ones(?int $countA, ?int $countB, ?int $expectedTotal): void
    {
        // Given an incident whose two companies carry these counts — a null count is not yet known
        $breachIncident = $this->anIncident()
            ->withCompany($this->contosoCompany, ['pii'], $countA)
            ->withCompany($this->otherCompany, ['payroll'], $countB)
            ->createOne();

        // When staff open the incident
        $readBreachIncident = $this->showIncident($breachIncident->getKey());

        // Then the total adds the known counts only, and is empty when none is known
        $this->assertSame($expectedTotal, $readBreachIncident->totalEstimatedCount());
    }

    #[Test]
    public function when_a_resolved_incident_is_opened_then_its_resolution_missed_deadline_and_filing_are_shown(): void
    {
        // Given an incident that missed its deadline, was filed with the regulator for company A, then was resolved
        $breachIncident = $this->anIncident()->deadlineMissed()->resolved()->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $this->contosoCompany)->filed($this->owner->getKey(), $this->platformAdmin->getKey())->createOne();

        // When staff open the incident
        $readBreachIncident = $this->showIncident($breachIncident->getKey());

        // Then the missed deadline, the resolution and the filing are each read back in their own field
        $this->assertSame(
            [
                '2026-05-08T00:00:00.000000Z', '2026-05-09T14:00:00.000000Z', $this->platformAdmin->getKey(),
                $breachIncident->root_cause, $breachIncident->remediation_steps, $breachIncident->resolution_summary,
                '2026-05-07T14:00:00.000000Z',
            ],
            [
                $readBreachIncident->deadline_missed_at?->toISOString(), $readBreachIncident->resolved_at?->toISOString(), $readBreachIncident->resolved_by,
                $readBreachIncident->root_cause, $readBreachIncident->remediation_steps, $readBreachIncident->resolution_summary,
                $readBreachIncident->companies->sole()->filed_at?->toISOString(),
            ],
        );
    }

    #[Test]
    public function when_a_false_alarm_is_opened_then_its_reason_and_findings_are_shown(): void
    {
        // Given an incident closed as a false alarm
        $breachIncident = $this->anIncident()->falseAlarm()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff open the incident
        $readBreachIncident = $this->showIncident($breachIncident->getKey());

        // Then when, by whom, why and what was found are each read back in their own field
        $this->assertSame(
            ['2026-05-05T14:00:00.000000Z', $this->platformAdmin->getKey(), $breachIncident->false_alarm_reason, $breachIncident->false_alarm_findings],
            [
                $readBreachIncident->false_alarm_at?->toISOString(), $readBreachIncident->false_alarm_by,
                $readBreachIncident->false_alarm_reason, $readBreachIncident->false_alarm_findings,
            ],
        );
    }

    #[Test]
    public function when_an_incident_was_corrected_then_its_history_is_shown_newest_first_with_who_when_and_why(): void
    {
        // Given an incident corrected twice - its description on 5 May, then on 6 May its severity
        // and company A's data types - with the rows stored out of that order
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $breachAmendmentFactory = BreachAmendment::factory()->forIncident($breachIncident);
        $breachAmendmentFactory->amendedAt('2026-05-06 10:00:00')->changing(BreachAmendmentField::Severity, 'high', 'critical')->withReason('The export held bank details.')->createOne();
        $breachAmendmentFactory->amendedAt('2026-05-05 09:00:00')->createOne();
        $breachAmendmentFactory->amendedAt('2026-05-06 10:00:00')->forCompany($this->contosoCompany)->changing(BreachAmendmentField::DataTypes, ['pii'], ['pii', 'banking'])->withReason('The export held bank details.')->createOne();

        // When staff open the incident
        $readBreachIncident = $this->showIncident($breachIncident->getKey());

        // Then the history lists the 6 May request first, its changes by field, then the 5 May correction
        $this->assertSame([
            ['field' => 'data_types', 'company_id' => $this->contosoCompany->getKey(), 'old_value' => ['pii'], 'new_value' => ['pii', 'banking'], 'reason' => 'The export held bank details.', 'amended_by' => $this->platformAdmin->getKey(), 'amended_at' => '2026-05-06T10:00:00.000000Z'],
            ['field' => 'severity', 'company_id' => null, 'old_value' => 'high', 'new_value' => 'critical', 'reason' => 'The export held bank details.', 'amended_by' => $this->platformAdmin->getKey(), 'amended_at' => '2026-05-06T10:00:00.000000Z'],
            ['field' => 'description', 'company_id' => null, 'old_value' => 'A payroll export was emailed to the wrong recipient.', 'new_value' => 'Payroll and bank export left on a shared drive', 'reason' => 'An earlier log entry showed the export reached a second shared folder.', 'amended_by' => $this->platformAdmin->getKey(), 'amended_at' => '2026-05-05T09:00:00.000000Z'],
        ], $readBreachIncident->amendments->map(fn (BreachAmendment $breachAmendment): array => [
            'field' => $breachAmendment->field->value,
            'company_id' => $breachAmendment->company_id,
            'old_value' => $breachAmendment->old_value,
            'new_value' => $breachAmendment->new_value,
            'reason' => $breachAmendment->reason,
            'amended_by' => $breachAmendment->amended_by,
            'amended_at' => $breachAmendment->amended_at->toISOString(),
        ])->all());
    }

    #[Test]
    public function when_incidents_exist_side_by_side_then_the_one_asked_for_is_returned_and_recorded(): void
    {
        // Given Contoso's incident on the record first, then the other company's
        $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();
        $otherBreachIncident = $this->anIncident()->withCompany($this->otherCompany, ['payroll'], 7)->createOne();

        // When staff open the other company's incident
        $readBreachIncident = $this->showIncident($otherBreachIncident->getKey());

        // Then that incident is the one read back, and the read names it
        $this->assertTrue($readBreachIncident->is($otherBreachIncident));
        $this->assertBreachReadAudited($otherBreachIncident, $this->staffOrigin());
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_incident_read_keeps_them_cut_to_size(): void
    {
        // Given an incident, and a staff origin whose browser and request id are 300 characters each
        $breachIncident = $this->anIncident()->withCompany($this->contosoCompany, ['pii'], 40)->createOne();

        // When staff open the incident from that origin
        $this->showIncident($breachIncident->getKey(), $this->oversizedStaffOrigin());

        // Then the read's row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachAdminViewed);
    }

    // Happy
    #[Test]
    public function when_staff_open_an_incident_then_every_company_and_the_sum_are_shown_and_the_read_is_audited(): void
    {
        // Given an incident whose companies were notified — company A's owner has asked Lesily to file
        $breachIncident = $this->anIncident()->companiesNotified()->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $this->contosoCompany)->withFigures(['pii'], 40)->filingRequested($this->owner->getKey())->createOne();
        BreachIncidentCompany::factory()->forIncident($breachIncident, $this->otherCompany)->withFigures(['payroll', 'banking'], 7)->notified()->createOne();
        $before = $this->snapshotOf($breachIncident->getKey());

        // When staff open the incident
        $readBreachIncident = $this->showIncident($breachIncident->getKey());

        // Then every fact of the incident and of each company is read back with the sum, the read left
        // its evidence, and nothing about the incident changed
        $this->assertIncidentReadBack($readBreachIncident, $breachIncident);
        $this->assertBreachReadAudited($breachIncident, $this->staffOrigin());
        $this->assertSame($before, $this->snapshotOf($breachIncident->getKey()));
    }

    protected function showIncident(string $breachIncidentId, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(ReviewBreachAsAdminInteractor::class)->execute(
            ReviewBreachAsAdminCommand::validateAndCreate(['breachIncident' => $breachIncidentId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function assertNoDetailReadRecorded(): void
    {
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_admin_viewed']);
    }

    /**
     * @return array<string, array{?int, ?int, ?int}>
     */
    public static function provideCompanyCounts(): array
    {
        return [
            'one count unknown' => [40, null, 40],
            'every count unknown' => [null, null, null],
            'a known zero' => [0, null, 0],
        ];
    }

    protected function assertIncidentReadBack(BreachIncidentRecord $readBreachIncident, BreachIncidentRecord $breachIncident): void
    {
        $this->assertSame(
            [
                $breachIncident->getKey(), 'companies_notified', 'high', $breachIncident->description, $breachIncident->likely_consequences, $breachIncident->measures,
                '2026-05-04T14:00:00.000000Z', '2026-05-07T14:00:00.000000Z', '2026-05-04T14:00:00.000000Z', $this->platformAdmin->getKey(), '2026-05-05T14:00:00.000000Z',
            ],
            [
                $readBreachIncident->getKey(), $readBreachIncident->stage->value, $readBreachIncident->severity->value, $readBreachIncident->description,
                $readBreachIncident->likely_consequences, $readBreachIncident->measures, $readBreachIncident->date_discovered->toISOString(),
                $readBreachIncident->deadline->toISOString(), $readBreachIncident->recorded_at->toISOString(), $readBreachIncident->recorded_by,
                $readBreachIncident->companies_notified_at?->toISOString(),
            ],
        );
        $this->assertEquals([
            $this->contosoCompany->getKey() => [$this->contosoCompany->name, ['pii'], 40, '2026-05-05T14:00:00.000000Z', '2026-05-06T14:00:00.000000Z', $this->owner->getKey(), null],
            $this->otherCompany->getKey() => [$this->otherCompany->name, ['payroll', 'banking'], 7, '2026-05-05T14:00:00.000000Z', null, null, null],
        ], $readBreachIncident->companies->mapWithKeys(fn (BreachIncidentCompany $breachIncidentCompany): array => [
            $breachIncidentCompany->company_id => [
                $breachIncidentCompany->company->name, $breachIncidentCompany->data_types, $breachIncidentCompany->estimated_count,
                $breachIncidentCompany->notified_at?->toISOString(), $breachIncidentCompany->filing_requested_at?->toISOString(),
                $breachIncidentCompany->filing_requested_by, $breachIncidentCompany->filed_at?->toISOString(),
            ],
        ])->all());
        $this->assertSame(47, $readBreachIncident->totalEstimatedCount());
    }
}
