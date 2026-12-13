<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use Laravel\Sanctum\Sanctum;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsAuditTrail;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use Tests\Concerns\AssertsMembershipAuditRows;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;

abstract class OwnershipTransferCasesTestCase extends PlatformAdminTestCase
{
    use AssertsAuditTrail;
    use AssertsMembershipAuditRows;
    use FreeTierCompany;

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

    protected function aClosedCaseFor(Company $company, OwnershipTransferCaseOutcome $ownershipTransferCaseOutcome): OwnershipTransferCase
    {
        $ownershipTransferCaseFactory = OwnershipTransferCase::factory()->forCompany($company);

        $ownershipTransferCaseFactory = $ownershipTransferCaseOutcome === OwnershipTransferCaseOutcome::Executed
            ? $ownershipTransferCaseFactory->closedExecuted()
            : $ownershipTransferCaseFactory->closedRejected();

        return $ownershipTransferCaseFactory->create();
    }

    /**
     * The request's one audit row evidences the case read, subject-pinned to the
     * case and company-attributed (the UC-1-122 detail-read shape), with
     * request-context columns IDENTITY-pinned per the sibling standard.
     */
    protected function assertCaseReadAudited(OwnershipTransferCase $ownershipTransferCase, User $actor, TestResponse $response): void
    {
        $this->assertDatabaseHas('audit_trail', [
            'event_class' => 'OwnershipTransferCaseViewed',
            'subject_type' => 'ownership_transfer_case',
            'subject_id' => $ownershipTransferCase->getKey(),
            'subject_label' => null,
            'action' => 'case_viewed',
            'description' => 'Platform admin viewed an ownership-transfer case.',
            'company_id' => $ownershipTransferCase->company_id,
            'actor_user_id' => $actor->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $actor->name,
            'stored_event_id' => null,
            'metadata' => null,
            'severity' => 'info',
            'ip_address' => '127.0.0.1',
        ]);

        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $auditEntry = AuditEntry::query()->where('request_id', $correlationId)->sole();
        $this->assertSame('Symfony', $auditEntry->user_agent);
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
     * The request's one audit row evidences the queue read (UC-1-127 postcondition:
     * one row per PAGE, not per case row). A list has no single subject, so
     * subject_id and company_id are NULL and the read's query context
     * (filters, result_count, page) rides metadata — compared
     * order-insensitively, since MySQL canonicalizes JSON object key order.
     * Request-context columns IDENTITY-pinned per the sibling
     * assertCaseOpenAudited standard.
     */
    protected function assertQueueReadAudited(User $actor, TestResponse $response, array $expectedMetadata): void
    {
        $this->assertDatabaseHas('audit_trail', [
            'event_class' => 'OwnershipTransferCaseQueueViewed',
            'subject_type' => 'ownership_transfer_case_queue',
            'subject_id' => null,
            'subject_label' => null,
            'action' => 'case_queue_viewed',
            'description' => 'Platform admin viewed a page of the ownership-transfer case queue.',
            'company_id' => null,
            'actor_user_id' => $actor->getKey(),
            'actor_role_code' => 'platform_super_admin',
            'actor_label' => $actor->name,
            'stored_event_id' => null,
            'severity' => 'info',
            'ip_address' => '127.0.0.1',
        ]);

        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $auditEntry = AuditEntry::query()->where('request_id', $correlationId)->sole();
        $this->assertEquals($expectedMetadata, $auditEntry->metadata);
        $this->assertSame('Symfony', $auditEntry->user_agent);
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

    /**
     * @param  list<class-string>  $exceptionClasses
     */
    protected function assertReportedExactly(array $exceptionClasses): void
    {
        Exceptions::assertReportedCount(count($exceptionClasses));
        array_map(fn (string $exceptionClass) => Exceptions::assertReported($exceptionClass), $exceptionClasses);
    }
}
