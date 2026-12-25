<?php

namespace Tests\Feature\Compliance\Breach;

use Closure;
use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachAmendment;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Database\Factories\BreachIncidentRecordFactory;
use App\Compliance\Breach\Events\BreachCompanyAdded;
use App\Compliance\Breach\Enums\BreachAmendmentField;
use App\Compliance\Breach\Events\BreachCompanyNotified;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Foundation\Notifications\Enums\NotificationType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use Tests\Feature\Foundation\InteractsWithQueuedReactors;
use App\Foundation\Notifications\Notifications\SystemNotification;
use App\Compliance\Breach\UseCases\Commands\AddBreachCompanyCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\Exceptions\LateBreachCompanyRefusedException;
use App\Compliance\Breach\UseCases\Interactors\AddBreachCompanyInteractor;

class AddLateBreachCompanyTest extends BreachIncidentsTestCase
{
    use InteractsWithQueuedReactors;

    protected const string REASON = "The export also reached Initech's folder.";

    protected const string ADDED_AT = '2026-05-06 10:00:00';

    protected const string ADDED_AT_ISO = '2026-05-06T10:00:00+00:00';

    protected Company $initechCompany;

    /** @var list<User> */
    protected array $initechMembers;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-05-05T09:00:00Z'));
        $this->initechCompany = Company::factory()->named('Initech Systems')->createOne();
        $this->initechMembers = $this->anOwnerAndAdmins($this->initechCompany);
    }

    // Sad
    #[Test, DataProvider('provideUnknownBreachIds')]
    public function when_the_incident_does_not_exist_then_it_is_not_found(string $breachId): void
    {
        // Given another incident whose companies A and B have been notified, and no incident under that id
        $otherBreachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->stateOf($otherBreachId);

        // When staff add Initech to it
        try {
            $this->addCompany($breachId, $this->aLateCompany());
            $this->fail('A company was added to the unknown incident.');
        } catch (ModelNotFoundException) {
        }

        // Then it is not found, the other incident is untouched and nothing is queued
        $this->assertNothingAdded($otherBreachId, $before);
    }

    #[Test, DataProvider('provideInvalidAdditions')]
    public function when_the_addition_is_invalid_then_it_is_refused_and_nothing_is_added(array $override, string $field, string $message): void
    {
        // Given an incident whose companies A and B have been notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->stateOf($breachId);

        // When staff add Initech with one value wrong
        try {
            $this->addCompany($breachId, $this->aLateCompany($override));
            $this->fail('The invalid addition was accepted.');
        } catch (ValidationException $validationException) {
            // Then the addition is refused on that field
            $this->assertFieldRefused($validationException, $field, $message);
        }
        $this->assertNothingAdded($breachId, $before);
    }

    #[Test]
    public function when_the_incident_is_not_yet_notified_then_the_late_company_is_refused(): void
    {
        // Given an incident still at recorded, affecting company A
        $breachId = $this->aRecordedIncident();
        $before = $this->stateOf($breachId);

        // When staff add Initech as a late company
        $lateBreachCompanyRefusedException = $this->addRefusedWith($breachId);

        // Then it is refused (the list is still corrected through the amendment) and nothing is added
        $this->assertSame('A company is added late only after the notices; correct the company list instead.', $lateBreachCompanyRefusedException->getMessage());
        $this->assertNothingAdded($breachId, $before);
    }

    #[Test, DataProvider('provideClosedStages')]
    public function when_the_incident_is_closed_then_the_late_company_is_refused(Closure $closed, string $message): void
    {
        // Given a closed incident
        $breachId = $closed($this->anIncident())->createOne()->getKey();
        $before = $this->stateOf($breachId);

        // When staff add Initech as a late company
        $lateBreachCompanyRefusedException = $this->addRefusedWith($breachId);

        // Then it is refused with the stage named, and nothing is added
        $this->assertSame($message, $lateBreachCompanyRefusedException->getMessage());
        $this->assertNothingAdded($breachId, $before);
    }

    #[Test]
    public function when_the_company_is_already_on_the_incident_then_it_is_refused_and_nobody_is_told(): void
    {
        // Given an incident whose companies A and B have been notified
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->stateOf($breachId);

        // When staff add company A again as a late company
        $lateBreachCompanyRefusedException = $this->addRefusedWith($breachId, ['companyId' => $this->contosoCompany->getKey()]);

        // Then it is refused, nothing is added and no second notice is queued
        $this->assertSame('The company is already on this breach incident.', $lateBreachCompanyRefusedException->getMessage());
        $this->assertNothingAdded($breachId, $before);
    }

    #[Test]
    public function when_a_late_company_is_added_again_then_it_is_refused_and_nobody_is_told_twice(): void
    {
        // Given an incident whose companies A and B have been notified, and Initech already added late
        $breachId = $this->anIncidentNotifiedEarlier();
        $this->expectingNoRefusal(fn () => $this->addCompany($breachId, $this->aLateCompany()));
        $before = $this->stateOf($breachId);

        // When staff add Initech again
        $lateBreachCompanyRefusedException = $this->addRefusedWith($breachId);

        // Then it is refused and no second notice is recorded or queued
        $this->assertSame('The company is already on this breach incident.', $lateBreachCompanyRefusedException->getMessage());
        $this->assertSame($before, $this->stateOf($breachId));
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_neither_event_nor_row_is_written(): void
    {
        // Given an incident whose companies A and B have been notified, and an audit trail that refuses every write
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $before = $this->stateOf($breachId);
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff add Initech as a late company
        try {
            $this->addCompany($breachId, $this->aLateCompany());
            $this->fail('The addition did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then it fails: neither event is recorded and no row is written
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNoEventOrRowWritten($breachId, $before);
    }

    // Edge
    #[Test]
    public function when_a_company_is_added_late_then_no_notice_is_sent_until_the_queued_reactor_runs(): void
    {
        // Given an incident at companies_notified affecting companies A and B
        $breachId = $this->anIncidentNotifiedEarlier();

        // When staff add Initech as a late company
        $this->expectingNoRefusal(fn () => $this->addCompany($breachId, $this->aLateCompany()));

        // Then no notice has gone out yet: Initech's notice waits on the queue
        $this->assertReactorDeferred(BreachCompanyNotified::class, SystemNotification::class);
    }

    #[Test]
    public function when_a_late_company_s_count_is_not_known_then_its_notice_says_so(): void
    {
        // Given an incident at companies_notified affecting companies A and B
        $breachId = $this->anIncidentNotifiedEarlier();

        // When staff add Initech with no count, and the notice leaves the queue
        $this->addCompany($breachId, $this->aLateCompany(['estimatedCount' => null]));
        $this->runQueuedHandlersFor(BreachCompanyNotified::class);

        // Then Initech's owner and admins are told the count is not known
        $this->assertCount(3, $this->initechMembers);
        foreach ($this->initechMembers as $member) {
            Notification::assertSentTo($member, SystemNotification::class, fn (SystemNotification $systemNotification): bool => $systemNotification->details['count'] === 'Not yet known');
        }
    }

    #[Test]
    public function when_a_company_on_another_incident_is_added_late_then_that_incident_is_untouched(): void
    {
        // Given an incident naming Initech, and a second incident at companies_notified affecting companies A and B
        $otherBreachId = $this->aNotifiedIncident($this->initechCompany);
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $otherBefore = $this->stateOf($otherBreachId);

        // When staff add Initech to the second incident as a late company
        $this->expectingNoRefusal(fn () => $this->addCompany($breachId, $this->aLateCompany()));

        // Then the first incident's record, events and rows are unchanged
        $this->assertSame(array_slice($otherBefore, 0, 2), array_slice($this->stateOf($otherBreachId), 0, 2));
    }

    #[Test]
    public function when_two_late_companies_are_added_then_each_audit_row_cites_its_own_event(): void
    {
        // Given an incident at companies_notified affecting companies A and B, Initech added late,
        // and a fourth company found late too
        $breachId = $this->anIncidentNotifiedEarlier();
        $this->expectingNoRefusal(fn () => $this->addCompany($breachId, $this->aLateCompany()));
        $hooliCompany = Company::factory()->named('Hooli Retail')->createOne();

        // When staff add Hooli
        $this->addCompany($breachId, $this->aLateCompany(['companyId' => $hooliCompany->getKey()]));

        // Then each audit row cites the BreachCompanyAdded event of its own company
        $added = LesilyStoredEvent::query()->where('event_class', BreachCompanyAdded::class)->orderBy('id')->pluck('id')->all();
        $cited = AuditEntry::query()->where('action', 'breach_company_added')->orderBy('id')->pluck('stored_event_id')->all();
        $this->assertCount(2, $added);
        $this->assertSame($added, $cited);
    }

    #[Test]
    public function when_a_late_company_is_added_then_its_owner_sees_the_notice_in_the_company_list(): void
    {
        // Given an incident at companies_notified affecting companies A and B, and Initech's owner
        $breachId = $this->anIncidentNotifiedEarlier();
        $owner = $this->aCompanyMember($this->initechCompany, 'owner');

        // When staff add Initech as a late company
        $this->addCompany($breachId, $this->aLateCompany());

        // Then Initech's breach notices list holds this incident with Initech's own figures
        $response = $this->listNotices($owner, $this->initechCompany);
        $response->assertOk();
        $notices = $response->json('data');
        $this->assertIsList($notices);
        $this->assertSame([[$breachId, ['payroll', 'banking'], 15]], array_map(
            fn (array $notice): array => [$notice['breach_id'], $notice['data_types'], $notice['estimated_count']],
            $notices,
        ));
    }

    #[Test]
    public function when_a_late_company_is_added_then_the_decision_is_made_under_the_incidents_row_lock(): void
    {
        // Given an incident whose companies were notified earlier
        $breachId = $this->anIncidentNotifiedEarlier();

        // When staff add a company found late, every statement recorded with its transaction depth
        $capture = $this->recordedQueriesDuring(fn () => $this->addCompany($breachId, $this->aLateCompany()));

        // Then the incident is read under its row lock, inside the action's transaction
        $this->assertDecidedUnderTheRowLockOf('breach_incidents', $capture);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_late_company_keeps_them_cut_to_size(): void
    {
        // Given an incident whose companies were notified earlier, and a staff origin whose browser and
        // request id are 300 characters each
        $breachId = $this->anIncidentNotifiedEarlier();

        // When staff add Initech from that origin
        $this->addCompany($breachId, $this->aLateCompany(), $this->oversizedStaffOrigin());

        // Then the addition's audit row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachCompanyAdded);
    }

    // Happy
    #[Test]
    public function when_staff_add_a_company_found_late_then_it_is_recorded_projected_audited_and_told(): void
    {
        // Given an incident at companies_notified affecting companies A and B, whose owners and admins
        // already hold their notices
        $breachId = $this->anIncidentNotifiedEarlier();
        $this->travelTo(self::ADDED_AT);

        // When staff add Initech with its data types, about 15 people and a reason, and the notice leaves the queue
        $breachIncident = $this->addCompany($breachId, $this->aLateCompany());
        $this->runQueuedHandlersFor(BreachCompanyNotified::class);

        // Then Initech is added and notified in the event store and the read model, the action is audited,
        // and only Initech's owner and admins hear Initech's own part
        $this->assertLateCompanyReturned($breachIncident);
        $this->assertReturnedWithItsCompaniesAndHistory($breachIncident);
        $storedEventId = $this->assertLateCompanyStored($breachId);
        $this->assertLateCompanyProjected($breachId);
        $this->assertAddAudited($breachId, $storedEventId);
        $this->assertOnlyInitechTold();
    }

    /**
     * @return array{0: array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}, 1: int, 2: int}
     */
    protected function stateOf(string $breachId): array
    {
        return [
            $this->snapshotOf($breachId),
            LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->count(),
            $this->queuedHandlerCountFor(BreachCompanyNotified::class),
        ];
    }

    protected function addCompany(string $breachId, array $lateCompany, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(AddBreachCompanyInteractor::class)->execute(
            AddBreachCompanyCommand::validateAndCreate([...$lateCompany, 'breachId' => $breachId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function aLateCompany(array $overrides = []): array
    {
        return [
            'companyId' => $this->initechCompany->getKey(),
            'dataTypes' => ['payroll', 'banking'],
            'estimatedCount' => 15,
            'reason' => self::REASON,
            ...$overrides,
        ];
    }

    protected function assertNothingAdded(string $breachId, array $before): void
    {
        $this->assertNoEventOrRowWritten($breachId, $before);
        $this->assertSame($before[2], $this->queuedHandlerCountFor(BreachCompanyNotified::class));
    }

    protected function assertNoEventOrRowWritten(string $breachId, array $before): void
    {
        $this->assertSame(array_slice($before, 0, 2), array_slice($this->stateOf($breachId), 0, 2));
        $this->assertDatabaseCount('breach_amendments', 0);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    public static function provideInvalidAdditions(): array
    {
        return [
            'no company' => [['companyId' => null], 'companyId', 'The company id field is required.'],
            'a company id that is not a uuid' => [['companyId' => 'initech'], 'companyId', 'The company id field must be a valid UUID.'],
            'a company that does not exist' => [['companyId' => '01980000-0000-7000-8000-000000000000'], 'companyId', 'The selected company id is invalid.'],
            'no data types' => [['dataTypes' => null], 'dataTypes', 'The data types field is required.'],
            'an empty list of data types' => [['dataTypes' => []], 'dataTypes', 'The data types field is required.'],
            'data types that are not a list' => [['dataTypes' => 'payroll'], 'dataTypes', 'The data types field must be an array.'],
            'data types keyed by name' => [['dataTypes' => ['first' => 'payroll']], 'dataTypes', 'The data types field must be a list.'],
            'a data type outside the seven' => [['dataTypes' => ['passwords']], 'dataTypes.0', 'The selected dataTypes.0 is invalid.'],
            'a negative count' => [['estimatedCount' => -1], 'estimatedCount', 'The estimated count field must be at least 0.'],
            'a count beyond the largest the record holds' => [['estimatedCount' => 4294967296], 'estimatedCount', 'The estimated count field must not be greater than 4294967295.'],
            'a count that is not a number' => [['estimatedCount' => 'many'], 'estimatedCount', 'The estimated count field must be an integer.'],
            'no reason' => [['reason' => null], 'reason', 'The reason field is required.'],
            'a reason over 1,000 characters' => [['reason' => str_repeat('a', 1001)], 'reason', 'The reason field must not be greater than 1000 characters.'],
            'a reason that is not text' => [['reason' => ['a list']], 'reason', 'The reason field must be a string.'],
        ];
    }

    protected function addRefusedWith(string $breachId, array $overrides = []): LateBreachCompanyRefusedException
    {
        try {
            $this->addCompany($breachId, $this->aLateCompany($overrides));
        } catch (LateBreachCompanyRefusedException $lateBreachCompanyRefusedException) {
            return $lateBreachCompanyRefusedException;
        }

        $this->fail('The late company was not refused.');
    }

    public static function provideClosedStages(): array
    {
        return [
            'resolved' => [fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->resolved(), 'A company cannot be added to a resolved breach incident.'],
            'a false alarm' => [fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->falseAlarm(), 'A company cannot be added to a breach incident marked as a false alarm.'],
        ];
    }

    protected function anIncidentNotifiedEarlier(): string
    {
        $this->aCompanyMember($this->company, 'admin');
        $this->anOwnerAndAdmins($this->otherCompany);
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        Queue::fake();

        return $breachId;
    }

    protected function assertLateCompanyReturned(BreachIncidentRecord $breachIncident): void
    {
        $initechBreachIncidentCompany = $breachIncident->companies->firstWhere('company_id', $this->initechCompany->getKey());
        $this->assertInstanceOf(BreachIncidentCompany::class, $initechBreachIncidentCompany);
        $this->assertSame(
            [BreachStage::CompaniesNotified, ['payroll', 'banking'], 15, self::ADDED_AT_ISO],
            [$breachIncident->stage, $initechBreachIncidentCompany->data_types, $initechBreachIncidentCompany->estimated_count, $initechBreachIncidentCompany->notified_at?->toIso8601String()],
        );
        $this->assertSame(
            [[BreachAmendmentField::LateCompanyAdded, $this->initechCompany->getKey(), self::REASON]],
            $breachIncident->amendments->map(fn (BreachAmendment $breachAmendment): array => [$breachAmendment->field, $breachAmendment->company_id, $breachAmendment->reason])->all(),
        );
    }

    protected function assertLateCompanyStored(string $breachId): int
    {
        $eloquentStoredEvents = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->orderBy('id')->get();
        $this->assertSame([BreachCompanyAdded::class, BreachCompanyNotified::class], $eloquentStoredEvents->slice(-2)->pluck('event_class')->values()->all());
        $this->assertCount(6, $eloquentStoredEvents);

        $addedEloquentStoredEvent = $eloquentStoredEvents->firstWhere('event_class', BreachCompanyAdded::class);
        $notifiedEloquentStoredEvent = $eloquentStoredEvents->last();
        $this->assertInstanceOf(LesilyStoredEvent::class, $addedEloquentStoredEvent);
        $this->assertInstanceOf(LesilyStoredEvent::class, $notifiedEloquentStoredEvent);
        $this->assertEquals([$breachId, $this->initechCompany->getKey(), ['payroll', 'banking'], 15, self::REASON, $this->platformAdmin->getKey(), self::ADDED_AT_ISO], [
            $addedEloquentStoredEvent->event_properties['breachId'],
            $addedEloquentStoredEvent->event_properties['companyId'],
            $addedEloquentStoredEvent->event_properties['dataTypes'],
            $addedEloquentStoredEvent->event_properties['estimatedCount'],
            $addedEloquentStoredEvent->event_properties['reason'],
            $addedEloquentStoredEvent->event_properties['addedByUserId'],
            CarbonImmutable::parse($addedEloquentStoredEvent->event_properties['addedAt'])->toIso8601String(),
        ]);
        $this->assertEquals([$this->initechCompany->getKey(), $this->platformAdmin->getKey(), self::ADDED_AT_ISO, $this->initechPart()], [
            $notifiedEloquentStoredEvent->event_properties['companyId'],
            $notifiedEloquentStoredEvent->event_properties['notifiedByUserId'],
            CarbonImmutable::parse($notifiedEloquentStoredEvent->event_properties['notifiedAt'])->toIso8601String(),
            $notifiedEloquentStoredEvent->event_properties['part'],
        ]);

        return (int) $addedEloquentStoredEvent->getKey();
    }

    /**
     * @return array<string, string>
     */
    protected function initechPart(): array
    {
        return [
            'discovered' => '4 May 2026, 14:00 UTC',
            'deadline' => '7 May 2026, 14:00 UTC',
            'description' => 'A payroll export was emailed to the wrong recipient.',
            'consequences' => 'Salary and bank details may be read by one outside person.',
            'measures' => 'The recipient was asked to delete the file; exports now need a second check.',
            'data_types' => 'Payroll records, Bank details',
            'count' => '15',
        ];
    }

    protected function assertLateCompanyProjected(string $breachId): void
    {
        $breachIncidentCompany = BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->where('company_id', $this->initechCompany->getKey())->sole();
        $this->assertSame([['payroll', 'banking'], 15, self::REASON, $this->platformAdmin->getKey()], [$breachIncidentCompany->data_types, $breachIncidentCompany->estimated_count, $breachIncidentCompany->added_reason, $breachIncidentCompany->added_by]);
        $this->assertSame([self::ADDED_AT_ISO, self::ADDED_AT_ISO], [$breachIncidentCompany->added_at->toIso8601String(), $breachIncidentCompany->notified_at?->toIso8601String()]);

        $breachAmendment = BreachAmendment::query()->where('breach_incident_id', $breachId)->sole();
        $this->assertEquals(
            [BreachAmendmentField::LateCompanyAdded, $this->initechCompany->getKey(), null, ['dataTypes' => ['payroll', 'banking'], 'estimatedCount' => 15], self::REASON, $this->platformAdmin->getKey()],
            [$breachAmendment->field, $breachAmendment->company_id, $breachAmendment->old_value, $breachAmendment->new_value, $breachAmendment->reason, $breachAmendment->amended_by],
        );
        $this->assertSame(BreachStage::CompaniesNotified, BreachIncidentRecord::query()->findOrFail($breachId)->stage);
    }

    protected function assertAddAudited(string $breachId, int $storedEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => null,
            'stored_event_id' => $storedEventId,
            'event_class' => 'BreachCompanyAdded',
            'subject_type' => 'breach_incident',
            'subject_id' => $breachId,
            'subject_label' => null,
            'action' => 'breach_company_added',
            'description' => 'Platform admin added a company found after the breach notices and told it.',
            'metadata' => null,
            'recorded_at' => self::ADDED_AT,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'ip_address' => self::ORIGIN_IP,
            'user_agent' => self::ORIGIN_USER_AGENT,
            'request_id' => self::ORIGIN_REQUEST_ID,
            'severity' => 'critical',
        ]);
    }

    protected function assertOnlyInitechTold(): void
    {
        $this->assertCount(3, $this->initechMembers);
        foreach ($this->initechMembers as $member) {
            Notification::assertSentToTimes($member, SystemNotification::class, 1);
            Notification::assertSentTo($member, SystemNotification::class, fn (SystemNotification $systemNotification): bool => $systemNotification->notificationType === NotificationType::BreachCompanyNotice
                && $systemNotification->companyName === 'Initech Systems'
                && $systemNotification->companyId === $this->initechCompany->getKey()
                && $systemNotification->details === $this->initechPart());
        }
        Notification::assertCount(3);
    }
}
