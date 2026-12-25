<?php

namespace Tests\Feature\Compliance\Breach;

use Closure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RecordsQueriesByDepth;
use Illuminate\Support\Facades\Notification;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Compliance\Breach\Events\BreachRecorded;
use App\Compliance\Breach\Values\RegulatorFiling;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use Database\Factories\BreachIncidentRecordFactory;
use App\Compliance\Breach\Aggregates\BreachIncident;
use Database\Factories\BreachIncidentCompanyFactory;
use Tests\Feature\PlatformAdmin\PlatformAdminTestCase;
use App\Compliance\Breach\Entities\BreachIncidentRecord;
use App\Compliance\Breach\Entities\BreachIncidentCompany;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Compliance\Breach\UseCases\Commands\RecordBreachCommand;
use App\Compliance\Breach\UseCases\Commands\ResolveBreachCommand;
use App\Compliance\Breach\UseCases\Commands\AddBreachCompanyCommand;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Compliance\Breach\UseCases\Commands\ReviewBreachQueueCommand;
use App\Compliance\Breach\UseCases\Interactors\RecordBreachInteractor;
use App\Compliance\Breach\UseCases\Commands\RequestBreachFilingCommand;
use App\Compliance\Breach\UseCases\Commands\MarkBreachFalseAlarmCommand;
use App\Compliance\Breach\UseCases\Commands\NotifyBreachCompaniesCommand;
use App\Compliance\Breach\UseCases\Commands\FileBreachWithRegulatorCommand;
use App\Compliance\Breach\UseCases\Interactors\ReviewBreachQueueInteractor;
use App\Compliance\Breach\UseCases\Interactors\NotifyBreachCompaniesInteractor;

abstract class BreachIncidentsTestCase extends PlatformAdminTestCase
{
    use RecordsQueriesByDepth;

    protected const string PAST_THE_DEADLINE = '2026-05-08T10:00:00Z';

    protected Company $contosoCompany;

    protected Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->makeFreeTierCompany();
        Notification::fake();

        $this->platformAdmin = $this->aPlatformAdmin();
        $this->contosoCompany = $this->company;
        $this->otherCompany = Company::factory()->create();
    }

    protected function anIncident(): BreachIncidentRecordFactory
    {
        return BreachIncidentRecord::factory()->recordedBy($this->platformAdmin);
    }

    protected function aRecordedIncident(array $overrides = []): string
    {
        $breachId = Str::uuid7()->toString();

        BreachIncident::retrieve($breachId)
            ->record(RecordBreachCommand::from($this->validPayload($overrides)), $this->platformAdmin)
            ->persist();

        return $breachId;
    }

    protected function aNotifiedIncident(Company ...$companies): string
    {
        $breachId = $this->aRecordedIncident(['companies' => array_map(fn (Company $company): array => [
            'companyId' => $company->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40,
        ], $companies)]);

        $this->notifyTheCompaniesOf($breachId, ...$companies);

        return $breachId;
    }

    protected function notifyTheCompaniesOf(string $breachId, Company ...$companies): void
    {
        $parts = collect($companies)->mapWithKeys(fn (Company $company): array => [
            $company->getKey() => ['description' => 'A payroll export was emailed to the wrong recipient.'],
        ])->all();
        BreachIncident::retrieve($breachId)->notifyCompanies($this->platformAdmin, $parts)->persist();
    }

    protected function aFilingRequestBy(Company $company, string $breachId): User
    {
        $owner = $company->is($this->company) ? $this->owner : ($company->owner() ?? $this->anOwnerOf($company));

        BreachIncident::retrieve($breachId)
            ->requestFiling(RequestBreachFilingCommand::from(['breachId' => $breachId, 'company' => $company]), $owner)
            ->persist();

        return $owner;
    }

    protected function anIncidentFiledFor(Company $company): string
    {
        $breachId = $this->aNotifiedIncident($company);
        $this->aFilingRequestBy($company, $breachId);

        $this->fileForTheRegulator($breachId, $company);

        return $breachId;
    }

    protected function fileForTheRegulator(string $breachId, Company $company): void
    {
        BreachIncident::retrieve($breachId)
            ->fileWithRegulator($this->aFilingCommandFor($breachId, $company), $this->platformAdmin, $this->aRegulatorFiling())
            ->persist();
    }

    /**
     * The incident a staff action returns carries its companies, each one's company, and its history, loaded.
     */
    protected function assertReturnedWithItsCompaniesAndHistory(BreachIncidentRecord $breachIncident): void
    {
        $this->assertTrue($breachIncident->relationLoaded('companies'));
        $this->assertTrue($breachIncident->companies->every(fn (BreachIncidentCompany $breachIncidentCompany): bool => $breachIncidentCompany->relationLoaded('company')));
        $this->assertTrue($breachIncident->relationLoaded('amendments'));
    }

    protected function aLateCompanyOn(string $breachId, Company $company): void
    {
        $addBreachCompanyCommand = AddBreachCompanyCommand::from([
            'breachId' => $breachId,
            'companyId' => $company,
            'dataTypes' => ['payroll'],
            'estimatedCount' => 12,
            'reason' => 'The export also reached this company.',
        ]);

        BreachIncident::retrieve($breachId)
            ->addLateCompany($addBreachCompanyCommand, $this->platformAdmin, ['description' => 'A payroll export was emailed to the wrong recipient.'])
            ->persist();
    }

    protected function aFilingCommandFor(string $breachId, Company $company): FileBreachWithRegulatorCommand
    {
        return FileBreachWithRegulatorCommand::from(['breachId' => $breachId, 'company' => $company]);
    }

    protected function aRegulatorFiling(): RegulatorFiling
    {
        return new RegulatorFiling('Acme (Pvt) Ltd', 'dpa@regulator.test', ['count' => '40'], hash('sha256', 'the regulator notice'));
    }

    /**
     * Staff notify every company an incident names through the use case, as the incident page does.
     */
    protected function notifyTheCompaniesAsStaff(string $breachId, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(NotifyBreachCompaniesInteractor::class)->execute(
            NotifyBreachCompaniesCommand::validateAndCreate(['breachId' => $breachId]),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    /**
     * @return list<User>
     */
    protected function anOwnerAndAdmins(Company $company): array
    {
        return [
            $this->aCompanyMember($company, 'owner'),
            $this->aCompanyMember($company, 'admin'),
            $this->aCompanyMember($company, 'admin'),
        ];
    }

    protected function aNoticeFor(BreachIncidentRecordFactory $breachIncidentRecordFactory, Company $company, CarbonImmutable $notifiedAt): BreachIncidentCompany
    {
        return BreachIncidentCompany::factory()
            ->forIncident($breachIncidentRecordFactory->createOne(), $company)
            ->notifiedAt($notifiedAt)
            ->createOne();
    }

    protected function aPartFor(BreachIncidentRecord $breachIncident, Company $company): BreachIncidentCompanyFactory
    {
        return BreachIncidentCompany::factory()->forIncident($breachIncident, $company);
    }

    /**
     * @param  list<string>  $breachIds
     */
    protected function assertNoticesListed(TestResponse $response, array $breachIds): void
    {
        $response->assertOk();
        $this->assertSame($breachIds, $response->json('data.*.breach_id'));
    }

    protected function listNotices(?User $actor, Company $company, array $query = []): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->getJson("/api/v1/companies/{$company->getKey()}/breach-notices?".http_build_query($query));
    }

    protected function requestFiling(?User $actor, Company $company, string $breachId): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->postJson("/api/v1/companies/{$company->getKey()}/breach-notices/{$breachId}/filing-request");
    }

    protected function listNoticesWithBody(User $actor, Company $company, array $body): TestResponse
    {
        Sanctum::actingAs($actor);

        return $this->json('GET', "/api/v1/companies/{$company->getKey()}/breach-notices", $body);
    }

    /**
     * Staff record a breach through its use case, as the queue page's form does.
     *
     * @param  array<string, mixed>  $body
     */
    protected function recordBreach(array $body, ?RequestOrigin $requestOrigin = null): BreachIncidentRecord
    {
        return app(RecordBreachInteractor::class)->execute(
            RecordBreachCommand::validateAndCreate($body),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    protected function validPayload(array $overrides = []): array
    {
        return [
            'description' => 'A payroll export was emailed to the wrong recipient.',
            'likelyConsequences' => 'Salary and bank details may be read by one outside person.',
            'measures' => 'The recipient was asked to delete the file; exports now need a second check.',
            'dateDiscovered' => '2026-05-04T14:00:00Z',
            'severity' => 'high',
            'companies' => [
                ['companyId' => $this->contosoCompany->getKey(), 'dataTypes' => ['pii'], 'estimatedCount' => 40],
            ],
            ...$overrides,
        ];
    }

    protected function assertNothingRecorded(): void
    {
        $this->assertDatabaseCount('breach_incidents', 0);
        $this->assertDatabaseCount('breach_incident_companies', 0);
        $this->assertSame(0, LesilyStoredEvent::query()->where('event_class', BreachRecorded::class)->count());
    }

    /**
     * @param  array<string, array{list<string>, ?int}>  $companies  each company id with its data types and count
     */
    protected function assertIncidentProjected(string $breachId, array $companies): void
    {
        $this->assertDatabaseHas('breach_incidents', ['id' => $breachId, 'stage' => 'recorded']);
        $this->assertDatabaseCount('breach_incident_companies', count($companies));
        $this->assertNotEmpty($companies);

        foreach ($companies as $companyId => [$dataTypes, $estimatedCount]) {
            $breachIncidentCompany = BreachIncidentCompany::query()
                ->where('breach_incident_id', $breachId)
                ->where('company_id', $companyId)
                ->sole();
            $this->assertSame([$dataTypes, $estimatedCount, $this->platformAdmin->getKey()], [$breachIncidentCompany->data_types, $breachIncidentCompany->estimated_count, $breachIncidentCompany->added_by]);
            $this->assertTrue($breachIncidentCompany->added_at->equalTo(BreachIncidentRecord::query()->findOrFail($breachId)->recorded_at));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnknownBreachIds(): array
    {
        return [
            'a random uuid' => ['019a5b2e-7c1d-7f00-8a00-000000000000'],
            'not a uuid' => ['not-a-breach'],
        ];
    }

    protected function anOwnerOf(Company $company): User
    {
        return $this->aCompanyMember($company, 'owner');
    }

    protected function aFactoryNotice(BreachIncidentRecordFactory $breachIncidentRecordFactory, Closure $state): BreachIncidentCompany
    {
        return $state($this->aPartFor($breachIncidentRecordFactory->createOne(), $this->contosoCompany))->createOne();
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
     */
    protected function snapshotOf(string $breachId): array
    {
        return [
            BreachIncidentRecord::query()->whereKey($breachId)->firstOrFail()->getAttributes(),
            BreachIncidentCompany::query()->where('breach_incident_id', $breachId)->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }

    protected function assertRefusedAsNotOpen(TestResponse $response, string $message): void
    {
        $this->assertRefusedWith($response, Response::HTTP_CONFLICT, ApiErrorCode::StateGuardViolation);
        $response->assertJsonPath('message', $message);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function assertBreachQueueReadAudited(RequestOrigin $requestOrigin, array $metadata): void
    {
        $auditEntry = AuditEntry::query()->where('action', 'breach_queue_viewed')->sole();

        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'company_id' => null,
            'stored_event_id' => null,
            'event_class' => 'BreachIncidentQueueViewed',
            'subject_type' => 'breach_incident_queue',
            'subject_id' => null,
            'subject_label' => null,
            'description' => 'Platform admin viewed a page of the breach queue.',
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
            'severity' => 'info',
        ]);
        /** @var array{filters: array<string, mixed>} $stored */
        $stored = $auditEntry->metadata;
        $this->assertEquals($metadata, $stored);
        $this->assertContainsOnlyString($stored['filters']);
    }

    /**
     * Staff review the breach queue through its use case, as the queue page does.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, BreachIncidentRecord>
     */
    protected function reviewTheQueue(array $filters, ?RequestOrigin $requestOrigin = null): LengthAwarePaginator
    {
        return app(ReviewBreachQueueInteractor::class)->execute(
            ReviewBreachQueueCommand::validateAndCreate($filters),
            $this->platformAdmin,
            $requestOrigin ?? $this->staffOrigin(),
        );
    }

    /**
     * Sixteen incidents due on consecutive days from 2 May, created in that order — one more than a default page.
     *
     * @return list<BreachIncidentRecord>
     */
    protected function sixteenIncidents(): array
    {
        return array_map(
            fn (int $day): BreachIncidentRecord => $this->anIncident()->dueAt(sprintf('2026-05-%02d 09:00:00', $day + 1))->createOne(),
            range(1, 16),
        );
    }

    protected function assertBreachReadAudited(BreachIncidentRecord $breachIncident, RequestOrigin $requestOrigin): void
    {
        $auditEntry = AuditEntry::query()->where('action', 'breach_admin_viewed')->sole();

        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'company_id' => null,
            'stored_event_id' => null,
            'event_class' => 'BreachIncidentViewedByAdmin',
            'subject_type' => 'breach_incident',
            'subject_id' => $breachIncident->getKey(),
            'subject_label' => null,
            'description' => 'Platform admin viewed a data breach.',
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
            'metadata' => null,
            'severity' => 'info',
        ]);
    }

    protected function aFalseAlarmFor(string $breachId): MarkBreachFalseAlarmCommand
    {
        return MarkBreachFalseAlarmCommand::from([
            'breachId' => $breachId,
            'reason' => 'monitoring misconfiguration',
            'findings' => 'The alert fired on the company\'s own test export.',
        ]);
    }

    protected function aResolutionFor(string $breachId): ResolveBreachCommand
    {
        return ResolveBreachCommand::from([
            'breachId' => $breachId,
            'rootCause' => 'A payroll export job sent files without checking the recipient.',
            'remediationSteps' => 'Exports now need a second person to confirm the recipient.',
            'summary' => 'One file reached one outside person, who deleted it.',
        ]);
    }
}
