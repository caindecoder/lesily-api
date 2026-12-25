<?php

namespace Tests\Feature\Compliance\Breach;

use Closure;
use Throwable;
use RuntimeException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use App\Companies\Entities\Company;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Enums\BreachDataType;
use App\Compliance\Breach\Enums\BreachSeverity;
use App\Compliance\Breach\Events\BreachAmended;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachAmendment;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Database\Factories\BreachIncidentRecordFactory;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use App\Compliance\Breach\Exceptions\NothingToAmendException;
use App\Compliance\Breach\UseCases\Commands\AmendBreachCommand;
use App\Compliance\Breach\UseCases\Commands\AddBreachCompanyCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\Exceptions\BreachAmendmentRefusedException;
use App\Compliance\Breach\UseCases\Interactors\AmendBreachInteractor;

class AmendBreachIncidentTest extends BreachIncidentsTestCase
{
    protected const string COMPANY_A = 'company A';

    protected const string COMPANY_A_UPPERCASE = 'company A in upper case';

    protected const string REASON = 'An earlier log entry showed the export reached a second shared folder.';

    protected const string NOTHING_TO_AMEND = 'Nothing to amend: every value sent matches the incident.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-05-05T09:00:00Z'));
    }

    // Sad
    #[Test, DataProvider('provideUnknownBreachIds')]
    public function when_the_incident_does_not_exist_then_it_is_not_found(string $breachId): void
    {
        // Given another recorded incident, and no incident under that id
        $otherBreachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($otherBreachId);

        // When staff correct it
        try {
            $this->amendIncident($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive']));
            $this->fail('The unknown incident was corrected.');
        } catch (ModelNotFoundException) {
        }

        // Then it is not found, and the other incident is untouched
        $this->assertNothingAmended($otherBreachId, $before);
    }

    #[Test, DataProvider('provideInvalidAmendments')]
    public function when_the_amendment_is_invalid_then_it_is_refused_and_nothing_is_amended(array $changes, string $field, string $message): void
    {
        // Given a recorded incident and a correction with one invalid value
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);

        // When staff send the correction
        try {
            $this->amendIncident($breachId, $this->correctionWith($changes));
            $this->fail('The invalid correction was accepted.');
        } catch (ValidationException $validationException) {
            // Then it is refused on that value
            $this->assertFieldRefused($validationException, $field, $message);
        }
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_the_discovery_moment_is_corrected_to_after_the_recording_then_it_is_refused(): void
    {
        // Given an incident recorded 2026-05-05 09:00 UTC, and the clock a day later
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse('2026-05-06T09:00:00Z'));

        // When staff correct the discovery moment to 2026-05-05 12:00 UTC, after the recording
        try {
            $this->amendIncident($breachId, $this->aCorrection(['dateDiscovered' => '2026-05-05T12:00:00Z']));
            $this->fail('A discovery after the recording was accepted.');
        } catch (ValidationException $validationException) {
            // Then it is refused on the discovery moment
            $this->assertFieldRefused($validationException, 'dateDiscovered', 'The date discovered cannot be later than when the incident was recorded.');
        }
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test, DataProvider('provideNoChanges')]
    public function when_nothing_differs_from_the_current_record_then_it_is_refused_and_nothing_is_recorded(array $changes): void
    {
        // Given a recorded incident
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);

        // When staff send a correction whose every value is the current one
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection($changes));

        // Then it is refused as nothing to amend, and no event, history or audit row is written
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_the_same_company_list_is_sent_then_it_is_refused_as_nothing_to_amend(): void
    {
        // Given a recorded incident affecting company A (pii, about 40 people)
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);

        // When staff send company A with the same data types and count
        $throwable = $this->amendRefusedWith($breachId, $this->correctionWith([]));

        // Then it is refused as nothing to amend and nothing is amended
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test, DataProvider('provideClosedStages')]
    public function when_the_incident_is_closed_then_the_amendment_is_refused(Closure $closed, string $message): void
    {
        // Given a closed incident
        $breachId = $closed($this->anIncident())->createOne()->getKey();
        $before = $this->snapshotOf($breachId);

        // When staff correct its description
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive']));

        // Then the correction is refused with the stage named, and nothing is amended
        $this->assertRefusedAs(BreachAmendmentRefusedException::class, $message, $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test, DataProvider('provideLockedFacts')]
    public function when_a_locked_fact_is_changed_after_the_notices_then_it_is_refused(array $change, string $message): void
    {
        // Given an incident discovered 2026-05-04 14:00 UTC with severity high, whose companies A and B were notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->snapshotOf($breachId);

        // When staff change a fact the notices locked
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection($change));

        // Then the correction is refused with the fact named, the deadline stays 2026-05-07 14:00 UTC, and nothing is amended
        $this->assertRefusedAs(BreachAmendmentRefusedException::class, $message, $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_a_company_is_dropped_after_the_notices_then_it_is_refused(): void
    {
        // Given an incident whose companies A and B were notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->snapshotOf($breachId);

        // When staff send the company list with company A only
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['companies' => [$this->aNotifiedPartOf($this->contosoCompany)]]));

        // Then the correction is refused as the list is locked, and company B is still on the incident
        $this->assertRefusedAs(BreachAmendmentRefusedException::class, 'The company list is locked once the companies are notified.', $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_a_company_is_added_through_the_list_after_the_notices_then_it_is_refused(): void
    {
        // Given an incident whose company A was notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $before = $this->snapshotOf($breachId);

        // When staff send the company list with companies A and B
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['companies' => [$this->aNotifiedPartOf($this->contosoCompany), $this->aNotifiedPartOf($this->otherCompany)]]));

        // Then the correction is refused as the list is locked, and only company A is on the incident
        $this->assertRefusedAs(BreachAmendmentRefusedException::class, 'The company list is locked once the companies are notified.', $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_nothing_is_amended(): void
    {
        // Given a recorded incident, and an audit trail that refuses the next row
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff correct its description
        try {
            $this->amendIncident($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive']));
            $this->fail('The correction did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then it fails and the event, the rows and the history are rolled back
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_the_same_discovery_moment_is_sent_with_an_offset_then_nothing_differs(): void
    {
        // Given a recorded incident discovered 2026-05-04 14:00 UTC
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);

        // When staff send the same instant written at +05:30
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['dateDiscovered' => '2026-05-04T19:30:00+05:30']));

        // Then it is refused as nothing to amend
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_a_company_list_is_sent_in_another_order_then_nothing_differs(): void
    {
        // Given a recorded incident affecting company A (pii, banking) and company B (payroll)
        $breachId = $this->aRecordedIncident(['companies' => [
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii', 'banking'], 'estimatedCount' => 40],
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 7],
        ]]);
        $before = $this->snapshotOf($breachId);

        // When staff send company B first and company A's data types the other way round
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['companies' => [
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 7],
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['banking', 'pii'], 'estimatedCount' => 40],
        ]]));

        // Then it is refused as nothing to amend
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertNothingAmended($breachId, $before);
    }

    #[Test]
    public function when_a_second_correction_is_sent_then_it_is_compared_with_the_first(): void
    {
        // Given a recorded incident whose description was already corrected once
        $breachId = $this->aRecordedIncident();
        $this->expectingNoRefusal(fn () => $this->amendIncident($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive'])));
        $before = $this->snapshotOf($breachId);

        // When staff send the corrected description again
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive']));

        // Then it is refused as nothing to amend, and the history keeps the one change
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(1, BreachAmendment::query()->count());
    }

    #[Test]
    public function when_a_dropped_company_is_left_out_again_then_nothing_differs(): void
    {
        // Given a recorded incident whose company B was already dropped, leaving company A
        $breachId = $this->aRecordedIncident(['companies' => [$this->aNotifiedPartOf($this->contosoCompany), $this->aNotifiedPartOf($this->otherCompany)]]);
        $this->expectingNoRefusal(fn () => $this->amendIncident($breachId, $this->aCorrection(['companies' => [$this->aNotifiedPartOf($this->contosoCompany)]])));
        $before = $this->snapshotOf($breachId);

        // When staff send company A only again
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection(['companies' => [$this->aNotifiedPartOf($this->contosoCompany)]]));

        // Then it is refused as nothing to amend, and the history keeps the one removal
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(1, BreachAmendment::query()->count());
    }

    #[Test, DataProvider('provideCorrectionsToResend')]
    public function when_a_corrected_value_is_sent_again_then_nothing_differs(Closure $correction): void
    {
        // Given a recorded incident affecting company A, already corrected once
        $breachId = $this->aRecordedIncident(['companies' => [$this->aNotifiedPartOf($this->contosoCompany)]]);
        $this->expectingNoRefusal(fn () => $this->amendIncident($breachId, $this->aCorrection($correction($this))));
        $before = $this->snapshotOf($breachId);

        // When staff send the same correction again
        $throwable = $this->amendRefusedWith($breachId, $this->aCorrection($correction($this)));

        // Then it is refused as nothing to amend, and the history keeps the first correction only
        $this->assertRefusedAs(NothingToAmendException::class, self::NOTHING_TO_AMEND, $throwable);
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(1, LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachAmended::class)->count());
    }

    // Edge
    #[Test]
    public function when_a_locked_fact_is_sent_unchanged_beside_an_open_one_after_the_notices_then_only_the_open_one_is_amended(): void
    {
        // Given an incident discovered 2026-05-04 14:00 UTC with severity high, whose company A was notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany);

        // When staff send the same discovery moment and severity beside a new description
        $this->amendIncident($breachId, $this->aCorrection([
            'dateDiscovered' => '2026-05-04T14:00:00Z',
            'severity' => 'high',
            'description' => 'Payroll and bank export left on a shared drive',
        ]));

        // Then only the description is amended
        $this->assertAmendedOnce($breachId, [
            ['field' => 'description', 'companyId' => null, 'old' => 'A payroll export was emailed to the wrong recipient.', 'new' => 'Payroll and bank export left on a shared drive'],
        ]);
    }

    #[Test]
    public function when_only_some_values_sent_differ_then_only_those_are_recorded(): void
    {
        // Given a recorded incident with severity high
        $breachId = $this->aRecordedIncident();

        // When staff send the same severity beside new measures
        $this->amendIncident($breachId, $this->aCorrection([
            'severity' => 'high',
            'measures' => 'The shared drive was locked and its access log is being reviewed.',
        ]));

        // Then only the measures are recorded as changed
        $this->assertHistory($breachId, [
            ['measures', null, 'The recipient was asked to delete the file; exports now need a second check.', 'The shared drive was locked and its access log is being reviewed.'],
        ]);
    }

    #[Test]
    public function when_a_company_count_is_cleared_then_it_is_recorded_as_unknown(): void
    {
        // Given a recorded incident affecting company A, about 40 people
        $breachId = $this->aRecordedIncident();

        // When staff clear company A's count
        $this->amendIncident($breachId, $this->aCorrection(['companies' => [
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => null],
        ]]));

        // Then the count is recorded as unknown, on the company row and in the history
        $this->assertNull(BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->sole()->estimated_count);
        $this->assertHistory($breachId, [['estimated_count', $this->contosoCompany->getKey(), 40, null]]);
    }

    #[Test, DataProvider('provideNewDeadlineEdges')]
    public function when_a_flagged_incident_s_new_deadline_is_ahead_then_the_missed_flag_is_cleared(string $correctedDiscovery, bool $cleared): void
    {
        // Given a recorded incident due 2026-05-07 14:00 UTC, flagged as missed by the run at 2026-05-08 00:00 UTC
        $breachId = $this->aRecordedIncident();
        $this->travelTo(CarbonImmutable::parse('2026-05-08T00:00:00Z'));
        BreachIncident::retrieve($breachId)->flagMissedDeadline(CarbonImmutable::now())->persist();

        // When staff correct the discovery moment so the new deadline falls at or just after now
        $breachIncident = $this->amendIncident($breachId, $this->aCorrection(['dateDiscovered' => $correctedDiscovery]));

        // Then the flag is cleared only when the new deadline is still ahead
        $this->assertSame($cleared, BreachIncidentRecord::query()->findOrFail($breachId)->deadline_missed_at === null);
        $this->assertSame($cleared, $breachIncident->deadline_missed_at === null);
    }

    #[Test]
    public function when_a_flag_kept_by_one_correction_meets_a_deadline_moved_ahead_by_the_next_then_it_is_cleared(): void
    {
        // Given a recorded incident flagged as missed at 2026-05-08 00:00 UTC, whose discovery was first corrected
        // to 2026-05-04 20:00 UTC - due 2026-05-07 20:00, still behind, so the flag stayed
        $breachId = $this->aRecordedIncident();
        $this->travelTo(CarbonImmutable::parse('2026-05-08T00:00:00Z'));
        BreachIncident::retrieve($breachId)->flagMissedDeadline(CarbonImmutable::now())->persist();
        $this->expectingNoRefusal(fn () => $this->amendIncident($breachId, $this->aCorrection(['dateDiscovered' => '2026-05-04T20:00:00Z'])));

        // When staff correct the discovery moment again, to the recording moment 2026-05-05 09:00 UTC - due 2026-05-08 09:00, ahead
        $this->amendIncident($breachId, $this->aCorrection(['dateDiscovered' => '2026-05-05T09:00:00Z']));

        // Then the flag the first correction kept is cleared
        $this->assertNull(BreachIncidentRecord::query()->findOrFail($breachId)->deadline_missed_at);
    }

    #[Test]
    public function when_an_incident_is_corrected_twice_then_each_audit_row_cites_its_own_correction(): void
    {
        // Given a recorded incident whose description was corrected once
        $breachId = $this->aRecordedIncident();
        $this->expectingNoRefusal(fn () => $this->amendIncident($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive'])));

        // When staff correct its measures
        $this->amendIncident($breachId, $this->aCorrection(['measures' => 'The shared drive was locked and its access log is being reviewed.']));

        // Then each correction's audit row cites that correction's event, in order
        $this->assertSame(
            LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachAmended::class)->orderBy('id')->pluck('id')->all(),
            AuditEntry::query()->where('action', 'breach_amended')->orderBy('id')->pluck('stored_event_id')->all(),
        );
    }

    #[Test, DataProvider('provideOpenFacts')]
    public function when_an_open_fact_is_corrected_after_the_notices_then_it_is_recorded_and_nothing_is_sent(Closure $correction, Closure $change, Closure $shown): void
    {
        // Given an incident whose companies A and B were notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        Notification::fake();

        // When staff correct a fact the notices leave open
        $breachIncident = $this->amendIncident($breachId, $this->aCorrection($correction($this)));

        // Then the change is recorded and shown at the companies-notified stage, and nobody is told
        $this->assertSame(BreachStage::CompaniesNotified, $breachIncident->stage);
        $this->assertAmendedOnce($breachId, [$change($this)]);
        $this->assertSame($change($this)['new'], $shown($this, $breachIncident));
        Notification::assertNothingSent();
    }

    #[Test]
    public function when_a_company_count_is_corrected_after_the_notices_then_its_own_notices_list_shows_it_and_the_other_company_s_does_not_change(): void
    {
        // Given an incident whose companies A (about 120 people) and B (about 30) were notified, and their owners
        $breachId = $this->aNotifiedIncidentWith([
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 120],
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 30],
        ]);
        $owner = $this->anOwnerOf($this->otherCompany);
        Notification::fake();

        // When staff correct company A's count to 145
        $this->amendIncident($breachId, $this->aCorrection(['companies' => [
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 145],
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 30],
        ]]));

        // Then company A's notices list shows 145, company B's still shows 30, and nobody is told
        $this->assertSame([145], $this->listNotices($this->owner, $this->contosoCompany)->json('data.*.estimated_count'));
        $this->assertSame([30], $this->listNotices($owner, $this->otherCompany)->json('data.*.estimated_count'));
        Notification::assertNothingSent();
    }

    #[Test]
    public function when_a_late_company_s_figures_are_corrected_then_the_list_with_it_is_accepted(): void
    {
        // Given an incident whose company A (about 40 people) was notified, and Initech (about 15) added late
        $initechCompany = Company::factory()->named('Initech Systems')->createOne();
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        BreachIncident::retrieve($breachId)->addLateCompany(AddBreachCompanyCommand::from([
            'breachId' => $breachId, 'company' => $initechCompany, 'dataTypes' => [BreachDataType::Payroll], 'estimatedCount' => 15, 'reason' => self::REASON,
        ]), $this->platformAdmin, ['description' => 'A payroll export was emailed to the wrong recipient.'])->persist();

        // When staff correct Initech's count to 20, sending the whole list with Initech on it
        $this->amendIncident($breachId, $this->aCorrection(['companies' => [
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40],
            ['companyId' => $initechCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 20],
        ]]));

        // Then the correction is taken: one count change for Initech, 15 to 20, and Initech's row reads 20
        $breachAmendment = BreachAmendment::query()->where('breach_incident_id', $breachId)->where('field', 'estimated_count')->sole();
        $this->assertSame([$initechCompany->getKey(), 15, 20], [$breachAmendment->company_id, $breachAmendment->old_value, $breachAmendment->new_value]);
        $this->assertSame(20, BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->where('company_id', $initechCompany->getKey())->sole()->estimated_count);
    }

    #[Test]
    public function when_a_company_is_added_before_the_notices_then_it_joins_the_incident(): void
    {
        // Given a recorded incident affecting company A
        $breachId = $this->aRecordedIncident();

        // When staff send company A and company B (payroll, about 7 people)
        $breachIncident = $this->amendIncident($breachId, $this->aCorrection(['companies' => [
            $this->aNotifiedPartOf($this->contosoCompany),
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 7],
        ]]));

        // Then company B joins the incident, added by the platform admin now, and the addition is in the history
        $breachIncidentCompany = BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->where('company_id', $this->otherCompany->getKey())->sole();
        $this->assertSame([['payroll'], 7, $this->platformAdmin->getKey(), '2026-05-05 09:00:00'], [$breachIncidentCompany->data_types, $breachIncidentCompany->estimated_count, $breachIncidentCompany->added_by, $breachIncidentCompany->added_at->toDateTimeString()]);
        $this->assertHistory($breachId, [['company_added', $this->otherCompany->getKey(), null, ['dataTypes' => ['payroll'], 'estimatedCount' => 7]]]);
    }

    #[Test]
    public function when_a_company_is_dropped_before_the_notices_then_it_leaves_the_incident(): void
    {
        // Given a recorded incident affecting companies A and B (each pii, about 40 people)
        $breachId = $this->aRecordedIncident(['companies' => [$this->aNotifiedPartOf($this->contosoCompany), $this->aNotifiedPartOf($this->otherCompany)]]);

        // When staff send company A only
        $this->amendIncident($breachId, $this->aCorrection(['companies' => [$this->aNotifiedPartOf($this->contosoCompany)]]));

        // Then company B leaves the incident and its removal, with its figures, is in the history
        $this->assertSame([$this->contosoCompany->getKey()], BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->pluck('company_id')->all());
        $this->assertHistory($breachId, [['company_removed', $this->otherCompany->getKey(), ['dataTypes' => ['pii'], 'estimatedCount' => 40], null]]);
    }

    #[Test]
    public function when_one_company_is_dropped_and_another_s_figures_change_then_every_company_change_is_recorded(): void
    {
        // Given a recorded incident affecting company A (pii, about 40) and company B (banking and pii, about 40)
        $breachId = $this->aRecordedIncident(['companies' => [
            $this->aNotifiedPartOf($this->contosoCompany),
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['banking', 'pii'], 'estimatedCount' => 40],
        ]]);

        // When staff send company B only, its data types now banking and payroll, about 12 people
        $this->amendIncident($breachId, $this->aCorrection(['companies' => [
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['banking', 'payroll'], 'estimatedCount' => 12],
        ]]));

        // Then company A's removal and both of company B's changes are recorded in one event
        $this->assertAmendedOnce($breachId, [
            ['field' => 'company_removed', 'companyId' => $this->contosoCompany->getKey(), 'old' => ['dataTypes' => ['pii'], 'estimatedCount' => 40], 'new' => null],
            ['field' => 'data_types', 'companyId' => $this->otherCompany->getKey(), 'old' => ['banking', 'pii'], 'new' => ['banking', 'payroll']],
            ['field' => 'estimated_count', 'companyId' => $this->otherCompany->getKey(), 'old' => 40, 'new' => 12],
        ]);
    }

    #[Test]
    public function when_an_incident_is_corrected_then_the_decision_is_made_under_the_incidents_row_lock(): void
    {
        // Given a recorded incident
        $breachId = $this->aRecordedIncident();

        // When staff correct its discovery moment, every statement recorded with its transaction depth
        $capture = $this->recordedQueriesDuring(fn () => $this->amendIncident($breachId, $this->aCorrection(['dateDiscovered' => '2026-05-03T20:00:00Z'])));

        // Then the incident is read under its row lock, inside the action's transaction
        $this->assertDecidedUnderTheRowLockOf('breach_incidents', $capture);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_correction_keeps_them_cut_to_size(): void
    {
        // Given a recorded incident, and a staff origin whose browser and request id are 300 characters each
        $breachId = $this->aRecordedIncident();

        // When staff correct its description from that origin
        $this->amendIncident($breachId, $this->aCorrection(['description' => 'Payroll and bank export left on a shared drive']), $this->oversizedStaffOrigin());

        // Then the correction's audit row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachAmended);
    }

    // Happy
    #[Test]
    public function when_the_discovery_date_is_corrected_then_the_deadline_moves_with_it(): void
    {
        // Given a recorded incident discovered 2026-05-04 14:00 UTC, due 2026-05-07 14:00 UTC
        $breachId = $this->aRecordedIncident();

        // When staff correct the discovery moment to 2026-05-03 20:00 UTC
        $breachIncident = $this->amendIncident($breachId, $this->aCorrection(['dateDiscovered' => '2026-05-03T20:00:00Z']));

        // Then the deadline is 2026-05-06 20:00 UTC on the record and in the event, and the change is in the history
        $this->assertSame(['2026-05-03T20:00:00+00:00', '2026-05-06T20:00:00+00:00'], [$breachIncident->date_discovered->toIso8601String(), $breachIncident->deadline->toIso8601String()]);
        $this->assertTrue(CarbonImmutable::parse('2026-05-06T20:00:00Z')->equalTo(BreachIncidentRecord::query()->findOrFail($breachId)->deadline));
        $this->assertHistory($breachId, [['date_discovered', null, '2026-05-04T14:00:00Z', '2026-05-03T20:00:00Z']]);
    }

    #[Test]
    public function when_several_facts_change_in_one_request_then_one_event_carries_them_and_the_history_rows_share_its_reason_and_moment(): void
    {
        // Given a recorded incident affecting company A (pii)
        $breachId = $this->aRecordedIncident();

        // When staff send company A's data types before the severity and the description in one correction
        $this->amendIncident($breachId, $this->aCorrection([
            'companies' => [['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 40]],
            'severity' => 'medium',
            'description' => 'Payroll and bank export left on a shared drive',
        ]));

        // Then one event carries the three changes in the field order, and three history rows share its reason and moment
        $this->assertAmendedOnce($breachId, [
            ['field' => 'description', 'companyId' => null, 'old' => 'A payroll export was emailed to the wrong recipient.', 'new' => 'Payroll and bank export left on a shared drive'],
            ['field' => 'severity', 'companyId' => null, 'old' => 'high', 'new' => 'medium'],
            ['field' => 'data_types', 'companyId' => $this->contosoCompany->getKey(), 'old' => ['pii'], 'new' => ['payroll']],
        ]);
        $this->assertHistory($breachId, [
            ['data_types', $this->contosoCompany->getKey(), ['pii'], ['payroll']],
            ['description', null, 'A payroll export was emailed to the wrong recipient.', 'Payroll and bank export left on a shared drive'],
            ['severity', null, 'high', 'medium'],
        ]);
    }

    #[Test]
    public function when_staff_correct_facts_before_the_notices_then_they_are_recorded_projected_audited_and_the_current_facts_are_returned(): void
    {
        // Given a recorded incident affecting company A (pii)
        $breachId = $this->aRecordedIncident();

        // When staff correct the description, the severity, the measures and company A's data types with one reason
        $breachIncident = $this->amendIncident($breachId, $this->aCorrection([
            'description' => 'Payroll and bank export left on a shared drive',
            'severity' => 'critical',
            'measures' => 'The shared drive was locked and its access log is being reviewed.',
            'companies' => [['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii', 'banking'], 'estimatedCount' => 40]],
        ]));

        // Then the current facts are returned at the recorded stage, one event carries the four changes,
        // the history holds a row for each, and the request left one audit row with no company
        $this->assertSame(
            [BreachStage::Recorded, BreachSeverity::Critical, 'Payroll and bank export left on a shared drive', 'The shared drive was locked and its access log is being reviewed.', [['pii', 'banking']]],
            [$breachIncident->stage, $breachIncident->severity, $breachIncident->description, $breachIncident->measures, $breachIncident->companies->pluck('data_types')->all()],
        );
        $this->assertReturnedWithItsCompaniesAndHistory($breachIncident);
        $storedEventId = $this->assertAmendedOnce($breachId, [
            ['field' => 'description', 'companyId' => null, 'old' => 'A payroll export was emailed to the wrong recipient.', 'new' => 'Payroll and bank export left on a shared drive'],
            ['field' => 'measures', 'companyId' => null, 'old' => 'The recipient was asked to delete the file; exports now need a second check.', 'new' => 'The shared drive was locked and its access log is being reviewed.'],
            ['field' => 'severity', 'companyId' => null, 'old' => 'high', 'new' => 'critical'],
            ['field' => 'data_types', 'companyId' => $this->contosoCompany->getKey(), 'old' => ['pii'], 'new' => ['pii', 'banking']],
        ]);
        $this->assertHistory($breachId, [
            ['data_types', $this->contosoCompany->getKey(), ['pii'], ['pii', 'banking']],
            ['description', null, 'A payroll export was emailed to the wrong recipient.', 'Payroll and bank export left on a shared drive'],
            ['measures', null, 'The recipient was asked to delete the file; exports now need a second check.', 'The shared drive was locked and its access log is being reviewed.'],
            ['severity', null, 'high', 'critical'],
        ]);
        $this->assertAmendAudited($breachId, $storedEventId);
        $this->assertSame(['data_types', 'description', 'measures', 'severity'], $breachIncident->amendments->map(fn (BreachAmendment $breachAmendment): string => $breachAmendment->field->value)->sort()->values()->all());
    }

    protected function amendIncident(string $breachId, array $correction, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(AmendBreachInteractor::class)->execute(
            AmendBreachCommand::validateAndCreate([...$correction, 'breachId' => $breachId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function aCorrection(array $changes): array
    {
        return ['reason' => self::REASON, ...$changes];
    }

    protected function assertNothingAmended(string $breachId, array $before): void
    {
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', BreachAmended::class)->count());
        $this->assertDatabaseMissing('audit_trail', ['action' => 'breach_amended']);
        $this->assertDatabaseCount('breach_amendments', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidAmendments(): array
    {
        return [
            'no reason' => [['reason' => null], 'reason', 'The reason field is required.'],
            'a reason over 1,000 characters' => [['reason' => str_repeat('a', 1001)], 'reason', 'The reason field must not be greater than 1000 characters.'],
            'a reason that is not text' => [['reason' => ['a list']], 'reason', 'The reason field must be a string.'],
            'no company list' => [['companies' => null], 'companies', 'At least one affected company must be selected.'],
            'no affected company' => [['companies' => []], 'companies', 'At least one affected company must be selected.'],
            'a company entry that is not a company' => [['companies.0' => 'company A'], 'companies.0', 'The companies.0 field must be an array.'],
            'a company without its id' => [['companies.0.companyId' => null], 'companies.0.companyId', 'The companies.0.companyId field is required.'],
            'a company id that is not a uuid' => [['companies.0.companyId' => 'company-a'], 'companies.0.companyId', 'The companies.0.companyId field must be a valid UUID.'],
            'a company that does not exist' => [['companies.0.companyId' => '01980000-0000-7000-8000-000000000000'], 'companies.0.companyId', 'The selected companies.0.companyId is invalid.'],
            'the same company twice' => [['companies.1.companyId' => self::COMPANY_A, 'companies.1.dataTypes' => ['payroll']], 'companies.0.companyId', 'The companies.0.companyId field has a duplicate value.'],
            'the same company twice in another case' => [['companies.1.companyId' => self::COMPANY_A_UPPERCASE, 'companies.1.dataTypes' => ['payroll']], 'companies.0.companyId', 'The companies.0.companyId field has a duplicate value.'],
            'a company with no data type' => [['companies.0.dataTypes' => []], 'companies.0.dataTypes', 'The companies.0.dataTypes field is required.'],
            'a data type outside the seven' => [['companies.0.dataTypes' => ['passwords']], 'companies.0.dataTypes.0', 'The selected companies.0.dataTypes.0 is invalid.'],
            'a negative count' => [['companies.0.estimatedCount' => -1], 'companies.0.estimatedCount', 'The companies.0.estimatedCount field must be at least 0.'],
            'a count beyond the largest the record holds' => [['companies.0.estimatedCount' => 4294967296], 'companies.0.estimatedCount', 'The companies.0.estimatedCount field must not be greater than 4294967295.'],
            'a count that is not a number' => [['companies.0.estimatedCount' => 'many'], 'companies.0.estimatedCount', 'The companies.0.estimatedCount field must be an integer.'],
            'an emptied description' => [['description' => null], 'description', 'The description field is required.'],
            'emptied likely consequences' => [['likelyConsequences' => null], 'likelyConsequences', 'The likely consequences field is required.'],
            'emptied measures' => [['measures' => null], 'measures', 'The measures field is required.'],
            'a description over 1,000 characters' => [['description' => str_repeat('a', 1001)], 'description', 'The description field must not be greater than 1000 characters.'],
            'likely consequences over 1,000 characters' => [['likelyConsequences' => str_repeat('a', 1001)], 'likelyConsequences', 'The likely consequences field must not be greater than 1000 characters.'],
            'measures over 1,000 characters' => [['measures' => str_repeat('a', 1001)], 'measures', 'The measures field must not be greater than 1000 characters.'],
            'discovered one second from now' => [['dateDiscovered' => '2026-05-05T09:00:01Z'], 'dateDiscovered', 'The date discovered field must be a date before or equal to now.'],
            'an emptied discovery moment' => [['dateDiscovered' => null], 'dateDiscovered', 'The date discovered field is required.'],
            'a discovery moment without a time' => [['dateDiscovered' => '2026-05-04'], 'dateDiscovered', 'The date discovered field must match the format Y-m-d\TH:i:sp.'],
            'an emptied severity' => [['severity' => null], 'severity', 'The severity field is required.'],
            'a severity outside the four' => [['severity' => 'extreme'], 'severity', 'The selected severity is invalid.'],
        ];
    }

    protected function correctionWith(array $changes): array
    {
        $correction = $this->aCorrection(['companies' => [['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40]]]);

        foreach ($changes as $path => $value) {
            Arr::set($correction, $path, match ($value) {
                self::COMPANY_A => $this->contosoCompany->getKey(),
                self::COMPANY_A_UPPERCASE => strtoupper($this->contosoCompany->getKey()),
                default => $value,
            });
        }

        return $correction;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function provideNoChanges(): array
    {
        return [
            'only a reason' => [[]],
            'the same description' => [['description' => 'A payroll export was emailed to the wrong recipient.']],
            'the same severity' => [['severity' => 'high']],
            'the same likely consequences, measures and discovery moment' => [[
                'likelyConsequences' => 'Salary and bank details may be read by one outside person.',
                'measures' => 'The recipient was asked to delete the file; exports now need a second check.',
                'dateDiscovered' => '2026-05-04T14:00:00Z',
            ]],
        ];
    }

    protected function amendRefusedWith(string $breachId, array $correction): Throwable
    {
        try {
            $this->amendIncident($breachId, $correction);
        } catch (NothingToAmendException|BreachAmendmentRefusedException $throwable) {
            return $throwable;
        }

        $this->fail('The correction was not refused.');
    }

    /**
     * @param  class-string<Throwable>  $refusalClass
     */
    protected function assertRefusedAs(string $refusalClass, string $message, Throwable $throwable): void
    {
        $this->assertInstanceOf($refusalClass, $throwable);
        $this->assertSame($message, $throwable->getMessage());
    }

    /**
     * @return array<string, array{Closure, string}>
     */
    public static function provideClosedStages(): array
    {
        return [
            'resolved' => [fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->resolved(), 'A resolved breach incident cannot be amended.'],
            'a false alarm' => [fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->falseAlarm(), 'A breach incident marked as a false alarm cannot be amended.'],
        ];
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function provideLockedFacts(): array
    {
        return [
            'an earlier discovery moment' => [['dateDiscovered' => '2026-05-03T14:00:00Z'], 'The discovery date is locked once the companies are notified.'],
            'a higher severity' => [['severity' => 'critical'], 'The severity is locked once the companies are notified.'],
            'a higher severity beside a new description' => [['description' => 'Payroll and bank export left on a shared drive', 'severity' => 'critical'], 'The severity is locked once the companies are notified.'],
        ];
    }

    protected function aNotifiedPartOf(Company $company): array
    {
        return ['companyId' => $company->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40];
    }

    /**
     * @return array<string, array{Closure}>
     */
    public static function provideCorrectionsToResend(): array
    {
        return [
            'a severity' => [fn (self $amendBreachIncidentTest): array => ['severity' => 'medium']],
            'a company added' => [fn (self $amendBreachIncidentTest): array => ['companies' => [$amendBreachIncidentTest->aNotifiedPartOf($amendBreachIncidentTest->contosoCompany), ['companyId' => $amendBreachIncidentTest->otherCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 7]]]],
            'a company\'s data types' => [fn (self $amendBreachIncidentTest): array => ['companies' => [['companyId' => $amendBreachIncidentTest->contosoCompany->getKey(), 'dataTypes' => ['pii', 'banking'], 'estimatedCount' => 40]]]],
            'a company\'s count' => [fn (self $amendBreachIncidentTest): array => ['companies' => [['companyId' => $amendBreachIncidentTest->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 55]]]],
        ];
    }

    protected function assertAmendedOnce(string $breachId, array $changes): int
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachAmended::class)->sole();
        $properties = $eloquentStoredEvent->event_properties;

        $this->assertEquals($changes, $properties['changes']);
        $this->assertSame([self::REASON, $this->platformAdmin->getKey()], [$properties['reason'], $properties['amendedByUserId']]);
        $this->assertTrue(CarbonImmutable::now()->equalTo(CarbonImmutable::parse($properties['amendedAt'])));

        return (int) $eloquentStoredEvent->getKey();
    }

    protected function assertHistory(string $breachId, array $rows): void
    {
        $breachAmendments = BreachAmendment::query()->where('breach_incident_id', $breachId)->orderBy('field')->orderBy('company_id')->get();
        $this->assertCount(count($rows), $breachAmendments);

        $this->assertSame($rows, $breachAmendments->map(fn (BreachAmendment $breachAmendment): array => [$breachAmendment->field->value, $breachAmendment->company_id, $breachAmendment->old_value, $breachAmendment->new_value])->all());
        $this->assertSame(
            [[self::REASON], [$this->platformAdmin->getKey()], [CarbonImmutable::now()->toDateTimeString()]],
            [$breachAmendments->pluck('reason')->unique()->values()->all(), $breachAmendments->pluck('amended_by')->unique()->values()->all(), $breachAmendments->map(fn (BreachAmendment $breachAmendment): string => $breachAmendment->amended_at->toDateTimeString())->unique()->values()->all()],
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function provideNewDeadlineEdges(): array
    {
        return [
            'the new deadline is now' => ['2026-05-05T00:00:00Z', false],
            'the new deadline is a second ahead' => ['2026-05-05T00:00:01Z', true],
        ];
    }

    /**
     * @return array<string, array{Closure, Closure, Closure}>
     */
    public static function provideOpenFacts(): array
    {
        return [
            'the description' => [
                fn (self $amendBreachIncidentTest): array => ['description' => 'Payroll and bank export left on a shared drive'],
                fn (self $amendBreachIncidentTest): array => ['field' => 'description', 'companyId' => null, 'old' => 'A payroll export was emailed to the wrong recipient.', 'new' => 'Payroll and bank export left on a shared drive'],
                fn (self $amendBreachIncidentTest, BreachIncidentRecord $breachIncident): mixed => $breachIncident->description,
            ],
            'the likely consequences' => [
                fn (self $amendBreachIncidentTest): array => ['likelyConsequences' => 'Bank details may be used to attempt payment fraud.'],
                fn (self $amendBreachIncidentTest): array => ['field' => 'likely_consequences', 'companyId' => null, 'old' => 'Salary and bank details may be read by one outside person.', 'new' => 'Bank details may be used to attempt payment fraud.'],
                fn (self $amendBreachIncidentTest, BreachIncidentRecord $breachIncident): mixed => $breachIncident->likely_consequences,
            ],
            'the measures' => [
                fn (self $amendBreachIncidentTest): array => ['measures' => 'The shared drive was locked and its access log is being reviewed.'],
                fn (self $amendBreachIncidentTest): array => ['field' => 'measures', 'companyId' => null, 'old' => 'The recipient was asked to delete the file; exports now need a second check.', 'new' => 'The shared drive was locked and its access log is being reviewed.'],
                fn (self $amendBreachIncidentTest, BreachIncidentRecord $breachIncident): mixed => $breachIncident->measures,
            ],
            'a company\'s data types' => [
                fn (self $amendBreachIncidentTest): array => ['companies' => [
                    ['companyId' => $amendBreachIncidentTest->contosoCompany->getKey(), 'dataTypes' => ['pii', 'banking'], 'estimatedCount' => 40],
                    $amendBreachIncidentTest->aNotifiedPartOf($amendBreachIncidentTest->otherCompany),
                ]],
                fn (self $amendBreachIncidentTest): array => ['field' => 'data_types', 'companyId' => $amendBreachIncidentTest->contosoCompany->getKey(), 'old' => ['pii'], 'new' => ['pii', 'banking']],
                fn (self $amendBreachIncidentTest, BreachIncidentRecord $breachIncident): mixed => $breachIncident->companies->firstWhere('company_id', $amendBreachIncidentTest->contosoCompany->getKey())?->data_types,
            ],
        ];
    }

    protected function aNotifiedIncidentWith(array $companies): string
    {
        $breachId = $this->aRecordedIncident(['companies' => $companies]);
        $parts = collect($companies)->mapWithKeys(fn (array $company): array => [
            $company['companyId'] => ['description' => 'A payroll export was emailed to the wrong recipient.'],
        ])->all();
        BreachIncident::retrieve($breachId)->notifyCompanies($this->platformAdmin, $parts)->persist();

        return $breachId;
    }

    protected function assertAmendAudited(string $breachId, int $storedEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => null,
            'stored_event_id' => $storedEventId,
            'event_class' => 'BreachAmended',
            'subject_type' => 'breach_incident',
            'subject_id' => $breachId,
            'subject_label' => null,
            'action' => 'breach_amended',
            'description' => 'Platform admin corrected a data breach record.',
            'metadata' => null,
            'recorded_at' => CarbonImmutable::now()->toDateTimeString(),
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'ip_address' => self::ORIGIN_IP,
            'user_agent' => self::ORIGIN_USER_AGENT,
            'request_id' => self::ORIGIN_REQUEST_ID,
            'severity' => 'critical',
        ]);
    }
}
