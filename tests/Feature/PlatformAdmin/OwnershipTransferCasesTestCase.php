<?php

namespace Tests\Feature\PlatformAdmin;

use Closure;
use Throwable;
use PDOException;
use App\Models\User;
use Livewire\Livewire;
use Laravel\Sanctum\Sanctum;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsAuditTrail;
use Filament\Notifications\Notification;
use Tests\Concerns\RecordsQueriesByDepth;
use Livewire\Features\SupportTesting\Testable;
use Tests\Concerns\AssertsMembershipAuditRows;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use App\Companies\Exceptions\OwnershipTransferContentionException;

abstract class OwnershipTransferCasesTestCase extends PlatformAdminTestCase
{
    use AssertsAuditTrail;
    use AssertsMembershipAuditRows;
    use FreeTierCompany;
    use RecordsQueriesByDepth;

    protected User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->makeFreeTierCompany();

        $this->platformAdmin = $this->aPlatformAdmin();
    }

    protected function listCases(?User $actor, array $query = []): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        $queryString = $query === [] ? '' : '?'.http_build_query($query);

        return $this->getJson('/api/v1/admin/ownership-transfer-cases'.$queryString);
    }

    protected function showCase(?User $actor, string $caseId): TestResponse
    {
        if ($actor !== null) {
            Sanctum::actingAs($actor);
        }

        return $this->getJson('/api/v1/admin/ownership-transfer-cases/'.$caseId);
    }

    protected function anOpenCaseFor(Company $company, ?User $newOwner = null): OwnershipTransferCase
    {
        $ownershipTransferCaseFactory = OwnershipTransferCase::factory()->forCompany($company);

        if ($newOwner !== null) {
            $ownershipTransferCaseFactory = $ownershipTransferCaseFactory->proposedOwner($newOwner);
        }

        return $ownershipTransferCaseFactory->create();
    }

    protected function aVerifiedCaseFor(Company $company, ?User $newOwner = null): OwnershipTransferCase
    {
        $ownershipTransferCaseFactory = OwnershipTransferCase::factory()->forCompany($company);

        if ($newOwner !== null) {
            $ownershipTransferCaseFactory = $ownershipTransferCaseFactory->proposedOwner($newOwner);
        }

        return $ownershipTransferCaseFactory->verified()->create();
    }

    protected function aClosedCaseFor(Company $company, OwnershipTransferCaseOutcome $ownershipTransferCaseOutcome, ?User $newOwner = null): OwnershipTransferCase
    {
        $ownershipTransferCaseFactory = OwnershipTransferCase::factory()->forCompany($company);

        if ($newOwner !== null) {
            $ownershipTransferCaseFactory = $ownershipTransferCaseFactory->proposedOwner($newOwner);
        }

        $ownershipTransferCaseFactory = $ownershipTransferCaseOutcome === OwnershipTransferCaseOutcome::Executed
            ? $ownershipTransferCaseFactory->closedExecuted()
            : $ownershipTransferCaseFactory->closedRejected();

        return $ownershipTransferCaseFactory->create();
    }

    /**
     * The read mutated nothing: status, outcome and updated_at untouched.
     */
    protected function assertCaseUnchanged(OwnershipTransferCase $ownershipTransferCase): void
    {
        $freshOwnershipTransferCase = $ownershipTransferCase->fresh();
        $this->assertInstanceOf(OwnershipTransferCase::class, $freshOwnershipTransferCase);
        $this->assertSame($ownershipTransferCase->status, $freshOwnershipTransferCase->status);
        $this->assertSame($ownershipTransferCase->closed_outcome, $freshOwnershipTransferCase->closed_outcome);
        $this->assertEquals($ownershipTransferCase->updated_at, $freshOwnershipTransferCase->updated_at);
    }

    /**
     * The pagination meta is exactly this (api-conventions §8.3 envelope).
     */
    protected function assertCasePage(TestResponse $response, array $meta): void
    {
        $this->assertSame($meta, $response->json('meta.pagination'));
    }

    /**
     * The page lists exactly these cases, in exactly this order.
     */
    protected function assertCasesListedInOrder(TestResponse $response, array $caseIdsInOrder): void
    {
        $response->assertOk();
        $this->assertSame($caseIdsInOrder, $response->json('data.*.id'));
    }

    /**
     * Runs a use-case call that must be served — any refusal fails the test as an assertion.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @return TResult
     */
    protected function expectingNoRefusal(Closure $action): mixed
    {
        try {
            return $action();
        } catch (Throwable $throwable) {
            $this->fail('The case was refused: '.$throwable->getMessage());
        }
    }

    protected function assertRefusedAsUnknownCase(ModelNotFoundException $modelNotFoundException): void
    {
        $this->assertSame(OwnershipTransferCase::class, $modelNotFoundException->getModel());
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    /**
     * Exactly one row records this action on the case, by the staff person, from
     * $requestOrigin; $ownColumns are the action's own.
     */
    protected function assertCaseActionAudited(OwnershipTransferCase $ownershipTransferCase, RequestOrigin $requestOrigin, array $ownColumns): void
    {
        $this->assertSame(1, AuditEntry::query()->where('action', $ownColumns['action'])->count());
        $this->assertDatabaseHas('audit_trail', [
            'subject_type' => 'ownership_transfer_case',
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'company_id' => $ownershipTransferCase->company_id,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'metadata' => null,
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
            ...$ownColumns,
        ]);
    }

    protected function assertCaseReadAudited(OwnershipTransferCase $ownershipTransferCase, RequestOrigin $requestOrigin): void
    {
        $this->assertCaseActionAudited($ownershipTransferCase, $requestOrigin, [
            'event_class' => 'OwnershipTransferCaseViewed',
            'action' => 'case_viewed',
            'description' => 'Platform admin viewed an ownership-transfer case.',
            'stored_event_id' => null,
            'severity' => 'info',
        ]);
    }

    /**
     * Exactly one row records this read of the queue: platform-level, one per
     * page, its filters, count and page in the metadata (MySQL reorders JSON
     * keys, so they are compared in any order).
     */
    protected function assertQueueReadAudited(RequestOrigin $requestOrigin, array $expectedMetadata): void
    {
        $auditEntry = AuditEntry::query()->where('action', 'case_queue_viewed')->sole();
        $this->assertDatabaseHas('audit_trail', [
            'id' => $auditEntry->getKey(),
            'event_class' => 'OwnershipTransferCaseQueueViewed',
            'subject_type' => 'ownership_transfer_case_queue',
            'subject_id' => null,
            'subject_label' => null,
            'action' => 'case_queue_viewed',
            'description' => 'Platform admin viewed a page of the ownership-transfer case queue.',
            'company_id' => null,
            'actor_user_id' => $this->platformAdmin->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $this->platformAdmin->name,
            'stored_event_id' => null,
            'severity' => 'info',
            'ip_address' => $requestOrigin->ip,
            'user_agent' => $requestOrigin->userAgent,
            'request_id' => $requestOrigin->requestId,
        ]);
        $this->assertEquals($expectedMetadata, $auditEntry->metadata);
    }

    /**
     * The database failures that mean another request held the row.
     */
    public static function provideLockFights(): array
    {
        return array_map(
            fn (array $row): array => [$row[0]],
            array_filter(self::contentionProvider(), fn (array $row): bool => $row[1] === Response::HTTP_CONFLICT),
        );
    }

    /**
     * Refused as a lost lock fight, the driver's own failure kept as its cause.
     */
    protected function assertLostToALockFight(Throwable $throwable, array $failure): void
    {
        $this->assertInstanceOf(OwnershipTransferContentionException::class, $throwable);
        $this->assertSame('The transfer lost to a concurrent change. Please retry.', $throwable->getMessage());
        $previousThrowable = $throwable->getPrevious();
        $this->assertInstanceOf(PDOException::class, $previousThrowable);
        $this->assertStringContainsString($failure['message'], $previousThrowable->getMessage());
    }

    /**
     * The decision was made under the case-row lock, inside one transaction: the
     * first read of the cases is the locked one, the update follows it, and
     * both sit inside the only top-level transaction.
     */
    protected function assertCaseDecidedUnderItsRowLock(array $capture): void
    {
        $lockIndex = null;
        $updateIndex = null;

        foreach ($capture['queries'] as $index => $query) {
            $readsCases = str_starts_with($query['sql'], 'select')
                && str_contains($query['sql'], 'from `ownership_transfer_cases`');

            if ($lockIndex === null && $readsCases) {
                $this->assertStringContainsString('for update', $query['sql'], 'The FIRST read of ownership_transfer_cases must be the locked one.');
                $this->assertGreaterThan($capture['ambient'], $query['depth']);
                $lockIndex = $index;
            }

            if ($updateIndex === null && str_starts_with($query['sql'], 'update `ownership_transfer_cases`')) {
                $this->assertGreaterThan($capture['ambient'], $query['depth']);
                $updateIndex = $index;
            }
        }

        $this->assertNotNull($lockIndex, 'No locked read of ownership_transfer_cases was recorded.');
        $this->assertNotNull($updateIndex, 'No update of ownership_transfer_cases was recorded.');
        $this->assertGreaterThan($lockIndex, $updateIndex);
        $this->assertSame(1, $capture['transactions'], 'Expected exactly one top-level transaction.');
    }

    protected function assertCaseActionSucceeded(Testable $testable, string $title): void
    {
        $testable->assertNotified(Notification::make()->title($title)->success());
        $testable->assertHasNoActionErrors();
    }

    protected function reviewTheCase(OwnershipTransferCase $ownershipTransferCase): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ReviewOwnershipTransferCase::class, ['case' => $ownershipTransferCase->getKey()]);
    }

    protected function assertCaseActionRefused(Testable $testable, OwnershipTransferCase $ownershipTransferCase, string $message): void
    {
        $testable->assertNotified(Notification::make()->title($message)->danger());
        $testable->assertHasNoActionErrors();
        $testable->assertRedirect(ReviewOwnershipTransferCase::getUrl(['case' => $ownershipTransferCase->getKey()]));
    }
}
