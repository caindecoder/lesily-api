<?php

namespace Tests\Feature\Compliance\Breach;

use Closure;
use RuntimeException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachRecorded;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Database\Factories\BreachIncidentRecordFactory;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Events\BreachMarkedFalseAlarm;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\Exceptions\BreachFalseAlarmRefusedException;
use App\Compliance\Breach\UseCases\Commands\MarkBreachFalseAlarmCommand;
use App\Compliance\Breach\UseCases\Interactors\MarkBreachFalseAlarmInteractor;

class MarkBreachIncidentAsFalseAlarmTest extends BreachIncidentsTestCase
{
    protected const string REASON = 'monitoring misconfiguration';

    protected const string FINDINGS = 'The alert fired on the company\'s own test export; no personal data left Lesily.';

    protected const string MARKED_AT = '2026-05-05 10:00:00';

    protected const string MARKED_AT_ISO = '2026-05-05T10:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-05-05T09:00:00Z'));
    }

    // Sad
    #[Test, DataProvider('provideUnknownBreachIds')]
    public function when_the_incident_does_not_exist_then_it_is_not_found(string $breachId): void
    {
        // Given another recorded incident affecting company A, and no incident under that id
        $otherBreachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($otherBreachId);

        // When staff mark it a false alarm
        try {
            $this->markFalseAlarm($breachId, $this->aFalseAlarm());
            $this->fail('The unknown incident was marked.');
        } catch (ModelNotFoundException) {
        }

        // Then it is not found, and the other incident is untouched
        $this->assertNothingMarked($otherBreachId, $before);
    }

    #[Test, DataProvider('provideInvalidFalseAlarms')]
    public function when_the_false_alarm_is_invalid_then_it_is_refused_and_nothing_is_recorded(array $override, string $field, string $message): void
    {
        // Given a recorded incident affecting company A
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);

        // When staff mark it a false alarm with one text wrong
        try {
            $this->markFalseAlarm($breachId, $this->aFalseAlarm($override));
            $this->fail('The invalid false alarm was accepted.');
        } catch (ValidationException $validationException) {
            // Then the false alarm is refused on that text
            $this->assertFieldRefused($validationException, $field, $message);
        }
        $this->assertNothingMarked($breachId, $before);
    }

    #[Test]
    public function when_the_companies_were_notified_then_the_false_alarm_is_refused(): void
    {
        // Given an incident whose companies A and B have been notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->snapshotOf($breachId);
        Notification::fake();
        Mail::fake();

        // When staff mark it a false alarm
        $breachFalseAlarmRefusedException = $this->markRefusedWith($breachId);

        // Then it is refused because the notices are out, nothing is marked and nobody is told
        $this->assertSame('A breach incident is marked a false alarm only before its companies are notified.', $breachFalseAlarmRefusedException->getMessage());
        $this->assertNothingMarked($breachId, $before);
        $this->assertNobodyTold();
    }

    #[Test, DataProvider('provideClosedStages')]
    public function when_the_incident_is_closed_then_the_false_alarm_is_refused(Closure $closed, string $message): void
    {
        // Given a closed incident
        $breachId = $closed($this->anIncident())->createOne()->getKey();
        $before = $this->snapshotOf($breachId);

        // When staff mark it a false alarm
        $breachFalseAlarmRefusedException = $this->markRefusedWith($breachId);

        // Then it is refused with the stage named, and nothing is marked
        $this->assertSame($message, $breachFalseAlarmRefusedException->getMessage());
        $this->assertNothingMarked($breachId, $before);
    }

    #[Test]
    public function when_an_incident_already_a_false_alarm_is_marked_again_then_it_is_refused_and_recorded_once(): void
    {
        // Given a recorded incident affecting company A, already marked a false alarm by staff
        $breachId = $this->aRecordedIncident();
        $this->expectingNoRefusal(fn () => $this->markFalseAlarm($breachId, $this->aFalseAlarm()));
        $before = $this->snapshotOf($breachId);

        // When staff mark it a false alarm again
        $breachFalseAlarmRefusedException = $this->markRefusedWith($breachId, ['findings' => 'A second look found the same.']);

        // Then it is refused, the incident is unchanged, and the close is recorded and audited once
        $this->assertSame('A breach incident already marked as a false alarm cannot be marked again.', $breachFalseAlarmRefusedException->getMessage());
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(1, $this->markedEventCountOf($breachId));
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_nothing_is_marked(): void
    {
        // Given a recorded incident affecting company A, and an audit trail that refuses every write
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff mark it a false alarm
        try {
            $this->markFalseAlarm($breachId, $this->aFalseAlarm());
            $this->fail('The false alarm did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then it fails: no BreachMarkedFalseAlarm is recorded and the incident is unchanged
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNothingMarked($breachId, $before);
    }

    // Edge
    #[Test]
    public function when_every_text_is_at_its_longest_then_the_incident_is_marked(): void
    {
        // Given a recorded incident affecting company A, and a reason and findings of 1,000 characters each
        $breachId = $this->aRecordedIncident();
        $reason = str_repeat('r', 1000);
        $findings = str_repeat('f', 1000);

        // When staff mark it a false alarm
        $this->expectingNoRefusal(fn () => $this->markFalseAlarm($breachId, $this->aFalseAlarm(['reason' => $reason, 'findings' => $findings])));

        // Then it is marked with both texts whole
        $breachIncident = BreachIncidentRecord::query()->findOrFail($breachId);
        $this->assertSame([BreachStage::FalseAlarm, $reason, $findings], [$breachIncident->stage, $breachIncident->false_alarm_reason, $breachIncident->false_alarm_findings]);
    }

    #[Test]
    public function when_a_recorded_incident_has_missed_its_deadline_then_it_is_still_marked(): void
    {
        // Given a recorded incident affecting company A, flagged as past its 72-hour deadline
        $breachId = $this->aRecordedIncident();
        $this->travelTo(CarbonImmutable::parse('2026-05-08T10:00:00Z'));
        BreachIncident::retrieve($breachId)->flagMissedDeadline(CarbonImmutable::now())->persist();

        // When staff mark it a false alarm
        $this->expectingNoRefusal(fn () => $this->markFalseAlarm($breachId, $this->aFalseAlarm()));

        // Then it is marked, and the missed deadline stays on the record
        $breachIncident = BreachIncidentRecord::query()->findOrFail($breachId);
        $this->assertSame([BreachStage::FalseAlarm, '2026-05-08T10:00:00+00:00'], [$breachIncident->stage, $breachIncident->deadline_missed_at?->toIso8601String()]);
    }

    #[Test]
    public function when_two_incidents_are_marked_then_each_audit_row_cites_its_own_event(): void
    {
        // Given two recorded incidents, the first already marked a false alarm by staff
        $firstBreachId = $this->aRecordedIncident();
        $secondBreachId = $this->aRecordedIncident();
        $this->expectingNoRefusal(fn () => $this->markFalseAlarm($firstBreachId, $this->aFalseAlarm()));

        // When staff mark the second a false alarm
        $this->markFalseAlarm($secondBreachId, $this->aFalseAlarm());

        // Then each close's audit row cites its own incident's BreachMarkedFalseAlarm
        $closed = LesilyStoredEvent::query()->where('event_class', BreachMarkedFalseAlarm::class)->orderBy('id')->pluck('id')->all();
        $cited = AuditEntry::query()->where('action', 'breach_marked_false_alarm')->orderBy('id')->pluck('stored_event_id')->all();
        $this->assertCount(2, $closed);
        $this->assertSame($closed, $cited);
    }

    #[Test]
    public function when_an_incident_is_marked_a_false_alarm_then_the_decision_is_made_under_the_incidents_row_lock(): void
    {
        // Given a recorded incident
        $breachId = $this->aRecordedIncident();

        // When staff mark it a false alarm, every statement recorded with its transaction depth
        $capture = $this->recordedQueriesDuring(fn () => $this->markFalseAlarm($breachId, $this->aFalseAlarm()));

        // Then the incident is read under its row lock, inside the action's transaction
        $this->assertDecidedUnderTheRowLockOf('breach_incidents', $capture);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_false_alarm_keeps_them_cut_to_size(): void
    {
        // Given a recorded incident, and a staff origin whose browser and request id are 300 characters each
        $breachId = $this->aRecordedIncident();

        // When staff mark it a false alarm from that origin
        $this->markFalseAlarm($breachId, $this->aFalseAlarm(), $this->oversizedStaffOrigin());

        // Then the false alarm's audit row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachMarkedFalseAlarm);
    }

    // Happy
    #[Test]
    public function when_an_incident_is_marked_then_the_queue_shows_it_as_a_false_alarm(): void
    {
        // Given a recorded incident affecting company A, marked a false alarm by staff
        $breachId = $this->aRecordedIncident();
        $this->expectingNoRefusal(fn () => $this->markFalseAlarm($breachId, $this->aFalseAlarm()));

        // When staff review the queue at the false-alarm stage
        $breachIncidents = $this->reviewTheQueue(['stage' => 'false_alarm']);

        // Then the incident is the one row, at the false-alarm stage
        $this->assertSame([[$breachId, 'false_alarm']], array_map(
            fn (BreachIncidentRecord $breachIncident): array => [$breachIncident->getKey(), $breachIncident->stage->value],
            $breachIncidents->items(),
        ));
    }

    #[Test]
    public function when_staff_mark_a_recorded_incident_then_it_is_recorded_projected_audited_and_nobody_is_told(): void
    {
        // Given a recorded incident affecting companies A and B, discovered 20 hours ago
        $breachId = $this->aRecordedIncident(['companies' => [
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40],
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['payroll'], 'estimatedCount' => 12],
        ]]);
        Notification::fake();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse(self::MARKED_AT));

        // When staff mark it a false alarm with the reason and the findings
        $breachIncident = $this->markFalseAlarm($breachId, $this->aFalseAlarm());

        // Then the incident is a false alarm in the event store and the read model, the close is audited,
        // and nobody - neither company nor the regulator - is told, nor any notice recorded
        $this->assertMarkReturned($breachIncident);
        $this->assertReturnedWithItsCompaniesAndHistory($breachIncident);
        $storedEventId = $this->assertMarkStored($breachId);
        $this->assertMarkProjected($breachId);
        $this->assertMarkAudited($breachId, $storedEventId);
        $this->assertNobodyTold();
    }

    protected function markFalseAlarm(string $breachId, array $falseAlarm, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(MarkBreachFalseAlarmInteractor::class)->execute(
            MarkBreachFalseAlarmCommand::validateAndCreate([...$falseAlarm, 'breachId' => $breachId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function aFalseAlarm(array $overrides = []): array
    {
        return [
            'reason' => self::REASON,
            'findings' => self::FINDINGS,
            ...$overrides,
        ];
    }

    protected function assertNothingMarked(string $breachId, array $before): void
    {
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(0, $this->markedEventCountOf($breachId));
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    protected function markedEventCountOf(string $breachId): int
    {
        return LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachMarkedFalseAlarm::class)->count();
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function provideInvalidFalseAlarms(): array
    {
        return [
            'no reason' => [['reason' => null], 'reason', 'The reason field is required.'],
            'a reason that is not text' => [['reason' => ['a list']], 'reason', 'The reason field must be a string.'],
            'a reason over 1,000 characters' => [['reason' => str_repeat('a', 1001)], 'reason', 'The reason field must not be greater than 1000 characters.'],
            'no findings' => [['findings' => null], 'findings', 'The findings field is required.'],
            'findings that are not text' => [['findings' => ['a list']], 'findings', 'The findings field must be a string.'],
            'findings over 1,000 characters' => [['findings' => str_repeat('a', 1001)], 'findings', 'The findings field must not be greater than 1000 characters.'],
        ];
    }

    protected function markRefusedWith(string $breachId, array $overrides = []): BreachFalseAlarmRefusedException
    {
        try {
            $this->markFalseAlarm($breachId, $this->aFalseAlarm($overrides));
        } catch (BreachFalseAlarmRefusedException $breachFalseAlarmRefusedException) {
            return $breachFalseAlarmRefusedException;
        }

        $this->fail('The false alarm was not refused.');
    }

    protected function assertNobodyTold(): void
    {
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    /**
     * @return array<string, array{Closure(BreachIncidentRecordFactory): BreachIncidentRecordFactory, string}>
     */
    public static function provideClosedStages(): array
    {
        return [
            'resolved' => [
                fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->resolved(),
                'A resolved breach incident cannot be marked a false alarm.',
            ],
            'a false alarm' => [
                fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->falseAlarm(),
                'A breach incident already marked as a false alarm cannot be marked again.',
            ],
        ];
    }

    protected function assertMarkReturned(BreachIncidentRecord $breachIncident): void
    {
        $this->assertSame(
            [BreachStage::FalseAlarm, self::REASON, self::FINDINGS, $this->platformAdmin->getKey(), self::MARKED_AT_ISO],
            [$breachIncident->stage, $breachIncident->false_alarm_reason, $breachIncident->false_alarm_findings, $breachIncident->false_alarm_by, $breachIncident->false_alarm_at?->toIso8601String()],
        );
    }

    protected function assertMarkStored(string $breachId): int
    {
        $this->assertSame(
            [BreachRecorded::class, BreachMarkedFalseAlarm::class],
            LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->orderBy('id')->pluck('event_class')->all(),
        );

        $markedEloquentStoredEvent = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->latest('id')->firstOrFail();
        $this->assertSame([$breachId, self::REASON, self::FINDINGS, $this->platformAdmin->getKey(), self::MARKED_AT_ISO], [
            $markedEloquentStoredEvent->event_properties['breachId'],
            $markedEloquentStoredEvent->event_properties['reason'],
            $markedEloquentStoredEvent->event_properties['findings'],
            $markedEloquentStoredEvent->event_properties['markedByUserId'],
            CarbonImmutable::parse($markedEloquentStoredEvent->event_properties['markedAt'])->toIso8601String(),
        ]);

        return (int) $markedEloquentStoredEvent->getKey();
    }

    protected function assertMarkProjected(string $breachId): void
    {
        $this->assertMarkReturned(BreachIncidentRecord::query()->findOrFail($breachId));
    }

    protected function assertMarkAudited(string $breachId, int $storedEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => null,
            'stored_event_id' => $storedEventId,
            'event_class' => 'BreachMarkedFalseAlarm',
            'subject_type' => 'breach_incident',
            'subject_id' => $breachId,
            'subject_label' => null,
            'action' => 'breach_marked_false_alarm',
            'description' => 'Platform admin marked a data breach incident a false alarm.',
            'metadata' => null,
            'recorded_at' => self::MARKED_AT,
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
