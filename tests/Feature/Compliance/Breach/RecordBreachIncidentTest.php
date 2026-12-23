<?php

namespace Tests\Feature\Compliance\Breach;

use RuntimeException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use Spatie\EventSourcing\Projectionist;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Compliance\Breach\Events\BreachRecorded;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use App\Compliance\Breach\Projectors\BreachIncidentProjector;
use App\Compliance\Breach\Projectors\BreachAmendmentProjector;
use App\Compliance\Breach\Projectors\BreachIncidentCompanyProjector;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;

class RecordBreachIncidentTest extends BreachIncidentsTestCase
{
    protected const string COMPANY_A = 'company A';

    protected const string COMPANY_A_UPPERCASE = 'company A in upper case';

    // Sad
    #[Test, DataProvider('invalidBreachProvider')]
    public function when_the_breach_details_are_invalid_then_the_breach_is_refused_and_nothing_is_recorded(array $changes, string $field, string $message): void
    {
        // Given the clock reads 2026-05-10 09:00 UTC and one detail of the breach is invalid
        $this->travelTo(CarbonImmutable::parse('2026-05-10T09:00:00Z'));

        // When staff record the breach
        try {
            $this->recordBreach($this->payloadWith($changes));
            $this->fail('The invalid breach was recorded.');
        } catch (ValidationException $validationException) {
            // Then the breach is refused on that detail and nothing is recorded
            $this->assertFieldRefused($validationException, $field, $message);
        }
        $this->assertNothingRecorded();
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_audit_entry_cannot_be_written_then_no_breach_is_recorded(): void
    {
        // Given the audit write fails after its row is inserted — only the record's transaction can take it back out
        AuditEntry::created(fn () => throw new RuntimeException('induced audit failure'));

        // When staff record a breach
        try {
            $this->recordBreach($this->validPayload());
            $this->fail('The record did not fail.');
        } catch (RuntimeException $runtimeException) {
            // Then the record fails, and the event, the rows and the audit row are all absent
            $this->assertSame('induced audit failure', $runtimeException->getMessage());
        }
        $this->assertNothingRecorded();
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    // Edge
    #[Test]
    public function when_the_breach_was_discovered_this_moment_then_it_is_recorded(): void
    {
        // Given the clock reads 2026-05-10 09:00 UTC, the moment the breach was discovered
        $this->travelTo(CarbonImmutable::parse('2026-05-10T09:00:00Z'));

        // When staff record it
        $breachIncident = $this->expectingNoRefusal(fn (): BreachIncidentRecord => $this->recordBreach($this->validPayload(['dateDiscovered' => '2026-05-10T09:00:00Z'])));

        // Then it is recorded
        $this->assertIncidentProjected($breachIncident->getKey(), [$this->contosoCompany->getKey() => [['pii'], 40]]);
    }

    #[Test]
    public function when_the_discovery_moment_carries_an_offset_then_it_is_kept_in_utc(): void
    {
        // Given a breach discovered at 19:30 in Colombo (+05:30), which is 14:00 UTC
        $payload = $this->validPayload(['dateDiscovered' => '2026-05-04T19:30:00+05:30']);

        // When staff record it
        $breachIncident = $this->expectingNoRefusal(fn (): BreachIncidentRecord => $this->recordBreach($payload));

        // Then the discovery moment and the deadline are kept in UTC
        $storedBreachIncident = BreachIncidentRecord::query()->whereKey($breachIncident->getKey())->firstOrFail();
        $this->assertSame(['2026-05-04 14:00:00', '2026-05-07 14:00:00'], [$storedBreachIncident->getRawOriginal('date_discovered'), $storedBreachIncident->getRawOriginal('deadline')]);
    }

    #[Test]
    public function when_a_low_severity_breach_is_recorded_then_it_is_recorded_like_any_other(): void
    {
        // Given a breach staff judge low severity
        $payload = $this->validPayload(['severity' => 'low']);

        // When staff record it
        $breachIncident = $this->recordBreach($payload);

        // Then it is recorded at stage recorded with its severity
        $this->assertDatabaseHas('breach_incidents', ['id' => $breachIncident->getKey(), 'stage' => 'recorded', 'severity' => 'low']);
    }

    #[Test]
    public function when_a_company_count_is_not_yet_known_then_it_is_recorded_empty(): void
    {
        // Given company A's number of affected people is not yet known
        $payload = $this->validPayload(['companies' => [['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => null]]]);

        // When staff record the breach
        $breachIncident = $this->recordBreach($payload);

        // Then company A's count is left empty
        $this->assertIncidentProjected($breachIncident->getKey(), [$this->contosoCompany->getKey() => [['pii'], null]]);
    }

    #[Test]
    public function when_two_companies_are_affected_then_each_keeps_its_own_data_types_and_count(): void
    {
        // Given company A lost contact details of 40 people and company B payroll and bank details of 7
        $payload = $this->validPayload(['companies' => [
            ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40],
            ['companyId' => $this->otherCompany->getKey(), 'dataTypes' => ['payroll', 'banking'], 'estimatedCount' => 7],
        ]]);

        // When staff record the breach
        $breachIncident = $this->recordBreach($payload);

        // Then each company keeps its own figures, stored per company and never as one incident-wide figure
        $this->assertIncidentProjected($breachIncident->getKey(), [
            $this->contosoCompany->getKey() => [['pii'], 40],
            $this->otherCompany->getKey() => [['payroll', 'banking'], 7],
        ]);
    }

    #[Test]
    public function when_the_company_projector_is_registered_first_then_a_recorded_breach_still_projects_its_rows(): void
    {
        // Given the breach projectors registered with the company projector ahead of the incident projector
        app(Projectionist::class)->withoutEventHandlers()->addProjectors([
            BreachIncidentCompanyProjector::class,
            BreachAmendmentProjector::class,
            BreachIncidentProjector::class,
        ]);

        // When a breach affecting company A is recorded
        $breachId = $this->aRecordedIncident();

        // Then the incident row and its company row are both projected
        $this->assertTrue(BreachIncidentRecord::query()->whereKey($breachId)->exists());
        $this->assertSame([$this->contosoCompany->getKey()], BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->pluck('company_id')->all());
    }

    #[Test]
    public function when_the_browser_and_request_ids_are_oversized_then_the_record_keeps_them_cut_to_size(): void
    {
        // Given a staff origin whose browser and request id are 300 characters each

        // When staff record a breach from that origin
        $this->recordBreach($this->validPayload(), $this->oversizedStaffOrigin());

        // Then the record's audit row keeps both cut to the column's 255 characters
        $this->assertStaffRowKeptCutToSize(AuditAction::BreachRecorded);
    }

    // Happy
    #[Test]
    public function when_a_breach_is_recorded_then_the_deadline_is_72_hours_after_the_discovery_moment(): void
    {
        // Given a breach discovered on 2026-05-04 at 14:00 UTC
        $payload = $this->validPayload(['dateDiscovered' => '2026-05-04T14:00:00Z']);

        // When staff record it
        $breachIncident = $this->recordBreach($payload);

        // Then its deadline is 2026-05-07 at 14:00 UTC
        $this->assertTrue(BreachIncidentRecord::query()->whereKey($breachIncident->getKey())->firstOrFail()->deadline->equalTo(CarbonImmutable::parse('2026-05-07T14:00:00Z')));
    }

    #[Test]
    public function when_staff_record_a_breach_then_it_is_stored_projected_audited_and_nothing_is_sent(): void
    {
        // Given the clock reads 2026-05-10 09:00 UTC and a breach at company A discovered on 2026-05-04 14:00 UTC
        $this->travelTo(CarbonImmutable::parse('2026-05-10T09:00:00Z'));

        // When staff record the breach
        $breachIncident = $this->recordBreach($this->validPayload());

        // Then the incident is returned, stored as its genesis event, projected,
        // audited once with no company, and no one is told anything yet
        $this->assertBreachRecordReturned($breachIncident);
        $storedEventId = $this->assertBreachRecordedStored($breachIncident->getKey());
        $this->assertIncidentProjected($breachIncident->getKey(), [$this->contosoCompany->getKey() => [['pii'], 40]]);
        $this->assertRecordAudited($breachIncident->getKey(), $storedEventId);
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidBreachProvider(): array
    {
        return [
            'no affected company' => [['companies' => []], 'companies', 'At least one affected company must be selected.'],
            'no company list' => [['companies' => null], 'companies', 'At least one affected company must be selected.'],
            'a company entry that is not a company' => [['companies.0' => 'company A'], 'companies.0', 'The companies.0 field must be an array.'],
            'a company without its id' => [['companies.0.companyId' => null], 'companies.0.companyId', 'The companies.0.companyId field is required.'],
            'a company id that is not a uuid' => [['companies.0.companyId' => 'company-a'], 'companies.0.companyId', 'The companies.0.companyId field must be a valid UUID.'],
            'a company that does not exist' => [['companies.0.companyId' => '01980000-0000-7000-8000-000000000000'], 'companies.0.companyId', 'The selected companies.0.companyId is invalid.'],
            'the same company twice' => [['companies.1.companyId' => self::COMPANY_A, 'companies.1.dataTypes' => ['payroll']], 'companies.0.companyId', 'The companies.0.companyId field has a duplicate value.'],
            'the same company twice in another case' => [['companies.1.companyId' => self::COMPANY_A_UPPERCASE, 'companies.1.dataTypes' => ['payroll']], 'companies.0.companyId', 'The companies.0.companyId field has a duplicate value.'],
            'no description' => [['description' => null], 'description', 'The description field is required.'],
            'no likely consequences' => [['likelyConsequences' => null], 'likelyConsequences', 'The likely consequences field is required.'],
            'no measures' => [['measures' => null], 'measures', 'The measures field is required.'],
            'a description over 1,000 characters' => [['description' => str_repeat('a', 1001)], 'description', 'The description field must not be greater than 1000 characters.'],
            'likely consequences over 1,000 characters' => [['likelyConsequences' => str_repeat('a', 1001)], 'likelyConsequences', 'The likely consequences field must not be greater than 1000 characters.'],
            'measures over 1,000 characters' => [['measures' => str_repeat('a', 1001)], 'measures', 'The measures field must not be greater than 1000 characters.'],
            'discovered one second from now' => [['dateDiscovered' => '2026-05-10T09:00:01Z'], 'dateDiscovered', 'The date discovered field must be a date before or equal to now.'],
            'no discovery moment' => [['dateDiscovered' => null], 'dateDiscovered', 'The date discovered field is required.'],
            'a discovery moment without a time' => [['dateDiscovered' => '2026-05-04'], 'dateDiscovered', 'The date discovered field must match the format Y-m-d\TH:i:sp.'],
            'no severity' => [['severity' => null], 'severity', 'The severity field is required.'],
            'a severity outside the four' => [['severity' => 'extreme'], 'severity', 'The selected severity is invalid.'],
            'a company with no data type' => [['companies.0.dataTypes' => []], 'companies.0.dataTypes', 'The companies.0.dataTypes field is required.'],
            'a data type outside the seven' => [['companies.0.dataTypes' => ['passwords']], 'companies.0.dataTypes.0', 'The selected companies.0.dataTypes.0 is invalid.'],
            'a negative count' => [['companies.0.estimatedCount' => -1], 'companies.0.estimatedCount', 'The companies.0.estimatedCount field must be at least 0.'],
            'a count beyond the largest the record holds' => [['companies.0.estimatedCount' => 4294967296], 'companies.0.estimatedCount', 'The companies.0.estimatedCount field must not be greater than 4294967295.'],
            'a count that is not a number' => [['companies.0.estimatedCount' => 'many'], 'companies.0.estimatedCount', 'The companies.0.estimatedCount field must be an integer.'],
        ];
    }

    protected function payloadWith(array $changes): array
    {
        $payload = $this->validPayload();

        foreach ($changes as $path => $value) {
            Arr::set($payload, $path, match ($value) {
                self::COMPANY_A => $this->contosoCompany->getKey(),
                self::COMPANY_A_UPPERCASE => strtoupper($this->contosoCompany->getKey()),
                default => $value,
            });
        }

        return $payload;
    }

    protected function assertBreachRecordReturned(BreachIncidentRecord $breachIncident): void
    {
        $this->assertSame(
            [
                'recorded', 'high', $this->validPayload()['description'], $this->validPayload()['likelyConsequences'], $this->validPayload()['measures'],
                '2026-05-04T14:00:00.000000Z', '2026-05-07T14:00:00.000000Z', '2026-05-10T09:00:00.000000Z', $this->platformAdmin->getKey(),
            ],
            [
                $breachIncident->stage->value, $breachIncident->severity->value, $breachIncident->description, $breachIncident->likely_consequences,
                $breachIncident->measures, $breachIncident->date_discovered->toISOString(), $breachIncident->deadline->toISOString(),
                $breachIncident->recorded_at->toISOString(), $breachIncident->recorded_by,
            ],
        );
        $this->assertSame(
            [true, true, true],
            [$breachIncident->relationLoaded('companies'), $breachIncident->companies->sole()->relationLoaded('company'), $breachIncident->relationLoaded('amendments')],
        );
        $this->assertSame([$this->contosoCompany->getKey()], $breachIncident->companies->pluck('company_id')->all());
    }

    protected function assertBreachRecordedStored(string $breachId): int
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $breachId)
            ->where('event_class', BreachRecorded::class)
            ->sole();

        $properties = $eloquentStoredEvent->event_properties;
        $this->assertNull($eloquentStoredEvent->meta_data['company_id'] ?? null);
        $this->assertSame([$breachId, $this->platformAdmin->getKey(), 'high'], [$properties['breachId'], $properties['recordedByUserId'], $properties['severity']]);
        $this->assertTrue(CarbonImmutable::parse($properties['deadline'])->equalTo(CarbonImmutable::parse('2026-05-07T14:00:00Z')));
        $this->assertSame([['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40]], $properties['companies']);

        return (int) $eloquentStoredEvent->getKey();
    }

    protected function assertRecordAudited(string $breachId, int $storedEventId): void
    {
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        $this->assertDatabaseHas('audit_trail', [
            'company_id' => null,
            'stored_event_id' => $storedEventId,
            'event_class' => 'BreachRecorded',
            'subject_type' => 'breach_incident',
            'subject_id' => $breachId,
            'subject_label' => null,
            'action' => 'breach_recorded',
            'description' => 'Platform admin recorded a data breach.',
            'metadata' => null,
            'recorded_at' => '2026-05-10 09:00:00',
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
