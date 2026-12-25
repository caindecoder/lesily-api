<?php

namespace Tests\Feature\Compliance\Breach;

use Closure;
use RuntimeException;
use Carbon\CarbonImmutable;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use App\Compliance\Breach\Enums\BreachStage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachResolved;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Database\Factories\BreachIncidentRecordFactory;
use App\Compliance\Breach\Aggregates\BreachIncident;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Compliance\Breach\UseCases\Commands\ResolveBreachCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\Exceptions\BreachResolutionRefusedException;
use App\Compliance\Breach\UseCases\Interactors\ResolveBreachInteractor;

class ResolveBreachIncidentTest extends BreachIncidentsTestCase
{
    protected const string ROOT_CAUSE = 'A payroll export job sent files without checking the recipient.';

    protected const string REMEDIATION = 'Exports now need a second person to confirm the recipient; the job was patched.';

    protected const string SUMMARY = 'One file reached one outside person, who deleted it; no further reading was found.';

    protected const string RESOLVED_AT = '2026-05-08 10:00:00';

    protected const string RESOLVED_AT_ISO = '2026-05-08T10:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-05-05T09:00:00Z'));
    }

    // Sad
    #[Test, DataProvider('provideUnknownBreachIds')]
    public function when_the_incident_does_not_exist_then_it_is_not_found(string $breachId): void
    {
        // Given another incident company A was notified of, past its deadline, and no incident under that id
        $otherBreachId = $this->aNotifiedIncident($this->contosoCompany);
        $before = $this->snapshotOf($otherBreachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it
        try {
            $this->resolve($breachId, $this->aResolution());
            $this->fail('The unknown incident was resolved.');
        } catch (ModelNotFoundException) {
        }

        // Then it is not found, and the other incident is untouched
        $this->assertNothingResolved($otherBreachId, $before);
    }

    #[Test, DataProvider('provideInvalidResolutions')]
    public function when_the_resolution_is_invalid_then_it_is_refused_and_nothing_is_recorded(array $override, string $field, string $message): void
    {
        // Given an incident whose company A has been notified, its deadline passed
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it with one fact wrong
        try {
            $this->resolve($breachId, $this->aResolution($override));
            $this->fail('The invalid resolution was accepted.');
        } catch (ValidationException $validationException) {
            // Then the close is refused on that fact
            $this->assertFieldRefused($validationException, $field, $message);
        }
        $this->assertNothingResolved($breachId, $before);
    }

    #[Test]
    public function when_the_companies_are_not_yet_notified_then_the_close_is_refused(): void
    {
        // Given an incident still at recorded, discovered four days ago
        $breachId = $this->aRecordedIncident();
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it with a root cause, remediation steps and a summary
        $breachResolutionRefusedException = $this->resolveRefusedWith($breachId);

        // Then the close is refused and nothing is resolved
        $this->assertSame('A breach incident is resolved only after its companies are notified.', $breachResolutionRefusedException->getMessage());
        $this->assertNothingResolved($breachId, $before);
    }

    #[Test]
    public function when_the_deadline_has_not_passed_then_the_close_is_refused(): void
    {
        // Given an incident at companies_notified discovered at 2026-05-04 14:00 UTC with no filing request
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse('2026-05-07T13:59:59Z'));

        // When staff resolve it a second before its deadline
        $breachResolutionRefusedException = $this->resolveRefusedWith($breachId);

        // Then the close is refused and the stage is still companies_notified
        $this->assertSame('A breach incident is resolved only after its 72-hour deadline has passed.', $breachResolutionRefusedException->getMessage());
        $this->assertNothingResolved($breachId, $before);
    }

    #[Test]
    public function when_a_filing_request_waits_then_the_close_is_refused(): void
    {
        // Given an incident at companies_notified past its deadline affecting companies A and B,
        // and company A's owner asked for a filing Lesily has not sent
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it
        $breachResolutionRefusedException = $this->resolveRefusedWith($breachId);

        // Then the close is refused and nothing is resolved
        $this->assertSame('A breach incident is resolved only once every filing request has been filed.', $breachResolutionRefusedException->getMessage());
        $this->assertNothingResolved($breachId, $before);
    }

    #[Test]
    public function when_a_late_company_s_filing_request_waits_then_the_close_is_refused(): void
    {
        // Given an incident at companies_notified past its deadline affecting company A, with company B
        // added late, and company B's owner asked for a filing Lesily has not sent
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->aLateCompanyOn($breachId, $this->otherCompany);
        $this->aFilingRequestBy($this->otherCompany, $breachId);
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it
        $breachResolutionRefusedException = $this->resolveRefusedWith($breachId);

        // Then the close is refused and nothing is resolved
        $this->assertSame('A breach incident is resolved only once every filing request has been filed.', $breachResolutionRefusedException->getMessage());
        $this->assertNothingResolved($breachId, $before);
    }

    #[Test, DataProvider('provideClosedStages')]
    public function when_the_incident_is_closed_then_the_close_is_refused(Closure $closed, string $message): void
    {
        // Given a closed incident
        $breachId = $closed($this->anIncident())->createOne()->getKey();
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it
        $breachResolutionRefusedException = $this->resolveRefusedWith($breachId);

        // Then it is refused with the stage named, and nothing is resolved
        $this->assertSame($message, $breachResolutionRefusedException->getMessage());
        $this->assertNothingResolved($breachId, $before);
    }

    #[Test]
    public function when_an_incident_already_resolved_is_resolved_again_then_it_is_refused_and_recorded_once(): void
    {
        // Given an incident company A was notified of, already resolved by staff after its deadline
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        $this->expectingNoRefusal(fn () => $this->resolve($breachId, $this->aResolution()));
        $before = $this->snapshotOf($breachId);

        // When staff resolve it again
        $breachResolutionRefusedException = $this->resolveRefusedWith($breachId, ['summary' => 'A second close.']);

        // Then it is refused, the incident is unchanged, and the close is recorded and audited once
        $this->assertSame('A resolved breach incident cannot be resolved again.', $breachResolutionRefusedException->getMessage());
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(1, $this->resolvedEventCountOf($breachId));
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }

    #[Test]
    public function when_the_audit_row_cannot_be_written_then_nothing_is_resolved(): void
    {
        // Given an incident at companies_notified past its deadline, and an audit trail that refuses every write
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $before = $this->snapshotOf($breachId);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff resolve it
        try {
            $this->resolve($breachId, $this->aResolution());
            $this->fail('The close did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then it fails: no BreachResolved is recorded and the incident is unchanged
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNothingResolved($breachId, $before);
    }

    // Edge
    #[Test]
    public function when_resolved_exactly_at_the_deadline_then_the_incident_is_resolved(): void
    {
        // Given an incident at companies_notified discovered at 2026-05-04 14:00 UTC with no filing request
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse('2026-05-07T14:00:00Z'));

        // When staff resolve it at the moment its deadline is reached
        $breachIncident = $this->expectingNoRefusal(fn () => $this->resolve($breachId, $this->aResolution()));

        // Then the incident is resolved
        $this->assertSame(BreachStage::Resolved, $breachIncident->stage);
    }

    #[Test]
    public function when_every_fact_is_at_its_longest_then_the_incident_is_resolved(): void
    {
        // Given an incident at companies_notified past its deadline
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        $longest = [str_repeat('r', 1000), str_repeat('s', 1000), str_repeat('t', 1000)];

        // When staff resolve it with each fact at 1,000 characters
        $this->expectingNoRefusal(fn () => $this->resolve($breachId, array_combine(['rootCause', 'remediationSteps', 'summary'], $longest)));

        // Then the incident is resolved with every fact kept whole
        $breachIncident = BreachIncidentRecord::query()->findOrFail($breachId);
        $this->assertSame($longest, [$breachIncident->root_cause, $breachIncident->remediation_steps, $breachIncident->resolution_summary]);
    }

    #[Test]
    public function when_a_critical_incident_s_requests_are_all_filed_then_it_closes_under_the_same_rule(): void
    {
        // Given a critical incident at companies_notified whose deadline passed an hour ago, company A's filing request sent
        $breachId = $this->aRecordedIncident(['severity' => 'critical']);
        BreachIncident::retrieve($breachId)->notifyCompanies($this->platformAdmin, [
            $this->contosoCompany->getKey() => ['description' => 'A payroll export was emailed to the wrong recipient.'],
        ])->persist();
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        $this->fileFor($this->contosoCompany, $breachId);
        $this->travelTo(CarbonImmutable::parse('2026-05-07T15:00:00Z'));

        // When staff resolve it
        $breachIncident = $this->expectingNoRefusal(fn () => $this->resolve($breachId, $this->aResolution()));

        // Then it is resolved under the same rule as any other severity
        $this->assertSame(BreachStage::Resolved, $breachIncident->stage);
    }

    #[Test]
    public function when_two_incidents_are_resolved_then_each_audit_row_cites_its_own_event(): void
    {
        // Given two incidents company A was notified of, past their deadline, the first already resolved by staff
        $firstBreachId = $this->aNotifiedIncident($this->contosoCompany);
        $secondBreachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));
        $this->expectingNoRefusal(fn () => $this->resolve($firstBreachId, $this->aResolution()));

        // When staff resolve the second
        $this->resolve($secondBreachId, $this->aResolution());

        // Then each close's audit row cites its own incident's BreachResolved
        $closed = LesilyStoredEvent::query()->where('event_class', BreachResolved::class)->orderBy('id')->pluck('id')->all();
        $cited = AuditEntry::query()->where('action', 'breach_resolved')->orderBy('id')->pluck('stored_event_id')->all();
        $this->assertCount(2, $closed);
        $this->assertSame($closed, $cited);
    }

    #[Test]
    public function when_an_incident_is_resolved_then_the_decision_is_made_under_the_incidents_row_lock(): void
    {
        // Given an incident company A was notified of, past its deadline
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it, every statement recorded with its transaction depth
        $capture = $this->recordedQueriesDuring(fn () => $this->resolve($breachId, $this->aResolution()));

        // Then the incident is read under its row lock, inside the action's transaction
        $this->assertDecidedUnderTheRowLockOf('breach_incidents', $capture);
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_close_keeps_them_cut_to_size(): void
    {
        // Given an incident company A was notified of, past its deadline, and a staff origin whose browser
        // and request id are 300 characters each
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it from that origin
        $this->resolve($breachId, $this->aResolution(), $this->oversizedStaffOrigin());

        // Then the close's audit row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachResolved);
    }

    // Happy
    #[Test]
    public function when_an_incident_is_resolved_then_its_companies_see_it_resolved_in_their_list(): void
    {
        // Given an incident company A was notified of, past its deadline, and company A's owner
        $breachId = $this->aNotifiedIncident($this->contosoCompany);
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it
        $this->resolve($breachId, $this->aResolution());

        // Then company A's breach notices list shows the incident resolved
        $response = $this->listNotices($this->owner, $this->contosoCompany);
        $response->assertOk();
        $notices = $response->json('data');
        $this->assertIsList($notices);
        $this->assertSame([[$breachId, 'resolved']], array_map(
            fn (array $notice): array => [$notice['breach_id'], $notice['stage']],
            $notices,
        ));
    }

    #[Test]
    public function when_staff_resolve_an_incident_then_it_is_recorded_projected_audited_and_nobody_is_told(): void
    {
        // Given an incident at companies_notified affecting companies A and B, its deadline passed;
        // company A's owner asked for a filing and Lesily filed for A; company B did not ask
        $breachId = $this->aNotifiedIncident($this->contosoCompany, $this->otherCompany);
        $this->aFilingRequestBy($this->contosoCompany, $breachId);
        $this->fileFor($this->contosoCompany, $breachId);
        Notification::fake();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse(self::PAST_THE_DEADLINE));

        // When staff resolve it with a root cause, remediation steps and a summary
        $breachIncident = $this->resolve($breachId, $this->aResolution());

        // Then the incident is resolved in the event store and the read model, the close is audited,
        // and nobody - neither company nor the regulator - is told
        $this->assertResolvedReturned($breachIncident);
        $this->assertReturnedWithItsCompaniesAndHistory($breachIncident);
        $storedEventId = $this->assertResolutionStored($breachId);
        $this->assertResolutionProjected($breachId);
        $this->assertResolveAudited($breachId, $storedEventId);
        $this->assertNobodyTold();
    }

    protected function resolve(string $breachId, array $resolution, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(ResolveBreachInteractor::class)->execute(
            ResolveBreachCommand::validateAndCreate([...$resolution, 'breachId' => $breachId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function aResolution(array $overrides = []): array
    {
        return [
            'rootCause' => self::ROOT_CAUSE,
            'remediationSteps' => self::REMEDIATION,
            'summary' => self::SUMMARY,
            ...$overrides,
        ];
    }

    protected function assertNothingResolved(string $breachId, array $before): void
    {
        $this->assertSame($before, $this->snapshotOf($breachId));
        $this->assertSame(0, $this->resolvedEventCountOf($breachId));
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    protected function resolvedEventCountOf(string $breachId): int
    {
        return LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->where('event_class', BreachResolved::class)->count();
    }

    public static function provideInvalidResolutions(): array
    {
        return [
            'no root cause' => [['rootCause' => null], 'rootCause', 'The root cause field is required.'],
            'a root cause that is not text' => [['rootCause' => ['a list']], 'rootCause', 'The root cause field must be a string.'],
            'a root cause over 1,000 characters' => [['rootCause' => str_repeat('a', 1001)], 'rootCause', 'The root cause field must not be greater than 1000 characters.'],
            'no remediation steps' => [['remediationSteps' => null], 'remediationSteps', 'The remediation steps field is required.'],
            'remediation steps that are not text' => [['remediationSteps' => ['a list']], 'remediationSteps', 'The remediation steps field must be a string.'],
            'remediation steps over 1,000 characters' => [['remediationSteps' => str_repeat('a', 1001)], 'remediationSteps', 'The remediation steps field must not be greater than 1000 characters.'],
            'no summary' => [['summary' => null], 'summary', 'The summary field is required.'],
            'a summary that is not text' => [['summary' => ['a list']], 'summary', 'The summary field must be a string.'],
            'a summary over 1,000 characters' => [['summary' => str_repeat('a', 1001)], 'summary', 'The summary field must not be greater than 1000 characters.'],
        ];
    }

    protected function resolveRefusedWith(string $breachId, array $overrides = []): BreachResolutionRefusedException
    {
        try {
            $this->resolve($breachId, $this->aResolution($overrides));
        } catch (BreachResolutionRefusedException $breachResolutionRefusedException) {
            return $breachResolutionRefusedException;
        }

        $this->fail('The close was not refused.');
    }

    public static function provideClosedStages(): array
    {
        return [
            'resolved' => [fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->resolved(), 'A resolved breach incident cannot be resolved again.'],
            'a false alarm' => [fn (BreachIncidentRecordFactory $breachIncidentRecordFactory): BreachIncidentRecordFactory => $breachIncidentRecordFactory->falseAlarm(), 'A breach incident marked as a false alarm cannot be resolved.'],
        ];
    }

    protected function fileFor(Company $company, string $breachId): void
    {
        BreachIncident::retrieve($breachId)
            ->fileWithRegulator($this->aFilingCommandFor($breachId, $company), $this->platformAdmin, $this->aRegulatorFiling())
            ->persist();
    }

    protected function assertResolvedReturned(BreachIncidentRecord $breachIncident): void
    {
        $this->assertSame(
            [BreachStage::Resolved, self::ROOT_CAUSE, self::REMEDIATION, self::SUMMARY, $this->platformAdmin->getKey(), self::RESOLVED_AT_ISO],
            [$breachIncident->stage, $breachIncident->root_cause, $breachIncident->remediation_steps, $breachIncident->resolution_summary, $breachIncident->resolved_by, $breachIncident->resolved_at?->toIso8601String()],
        );
    }

    protected function assertResolutionStored(string $breachId): int
    {
        $resolvedEloquentStoredEvent = LesilyStoredEvent::query()->where('aggregate_uuid', $breachId)->latest('id')->firstOrFail();
        $this->assertSame(BreachResolved::class, $resolvedEloquentStoredEvent->event_class);
        $this->assertSame([$breachId, self::ROOT_CAUSE, self::REMEDIATION, self::SUMMARY, $this->platformAdmin->getKey(), self::RESOLVED_AT_ISO], [
            $resolvedEloquentStoredEvent->event_properties['breachId'],
            $resolvedEloquentStoredEvent->event_properties['rootCause'],
            $resolvedEloquentStoredEvent->event_properties['remediationSteps'],
            $resolvedEloquentStoredEvent->event_properties['summary'],
            $resolvedEloquentStoredEvent->event_properties['resolvedByUserId'],
            CarbonImmutable::parse($resolvedEloquentStoredEvent->event_properties['resolvedAt'])->toIso8601String(),
        ]);

        return (int) $resolvedEloquentStoredEvent->getKey();
    }

    protected function assertResolutionProjected(string $breachId): void
    {
        $this->assertResolvedReturned(BreachIncidentRecord::query()->findOrFail($breachId));
    }

    protected function assertResolveAudited(string $breachId, int $storedEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => null,
            'stored_event_id' => $storedEventId,
            'event_class' => 'BreachResolved',
            'subject_type' => 'breach_incident',
            'subject_id' => $breachId,
            'subject_label' => null,
            'action' => 'breach_resolved',
            'description' => 'Platform admin resolved a data breach incident.',
            'metadata' => null,
            'recorded_at' => self::RESOLVED_AT,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'ip_address' => self::ORIGIN_IP,
            'user_agent' => self::ORIGIN_USER_AGENT,
            'request_id' => self::ORIGIN_REQUEST_ID,
            'severity' => 'critical',
        ]);
    }

    protected function assertNobodyTold(): void
    {
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
    }
}
