<?php

namespace Tests\Feature\PlatformAdmin;

use Tests\TestCase;
use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Facades\DB;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsAuditTrail;
use App\Companies\Enums\CompanyStatus;
use Database\Factories\CompanyFactory;
use App\Companies\Entities\CompanyUser;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use App\Companies\Values\PlatformCounts;
use Illuminate\Support\Facades\Exceptions;
use Tests\Feature\Billing\CreatesInvoices;
use Tests\Concerns\InducesDatabaseFailures;
use App\Foundation\Billing\Enums\BillingPlan;
use Livewire\Features\SupportTesting\Testable;
use App\Foundation\AccessLog\Enums\AccessEvent;
use Filament\Notifications\NotificationMailbox;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Foundation\CountryConfig\Entities\Country;
use App\Foundation\AuditTrail\Values\RequestOrigin;
use App\Foundation\AccessLog\Entities\AccessLogEntry;
use App\Foundation\AuditTrail\Enums\AuditSubjectType;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Companies\UseCases\Interactors\ViewPlatformDashboardInteractor;

abstract class PlatformAdminTestCase extends TestCase
{
    use AssertsAuditTrail;
    use CreatesInvoices;
    use FreeTierCompany;
    use HasPlatformAdmin;
    use InducesDatabaseFailures;

    protected const int PAGE_SIZE = 15;

    protected const string OTHER_COMPANY_NAME = 'Fabrikam';

    protected const string VIEWED_AT = '2026-12-09 10:00:00';

    protected const string FORM_ALREADY_SUBMITTED = 'This form was already submitted.';

    protected const array EVERY_FIGURE_DISTINCT = [
        'signups' => [16, 9],
        'companiesByStatus' => ['trial' => 11, 'trial_expired' => 5],
        'companiesByPlan' => ['none' => 6, 'free' => 2, 'starter' => 3, 'pro' => 4, 'enterprise' => 1],
        'people' => [18, 19],
        'trialsEndingSoon' => 8,
    ];

    protected User $platformAdmin;

    /**
     * The caller was refused with the generic 404 §S21 envelope — byte-identical
     * to any real not-found, so the refusal reveals nothing (the s143
     * no-information rule).
     */
    protected function assertResourceNotFoundNoLeak(TestResponse $response): void
    {
        $response->assertNotFound();
        $response->assertJsonPath('error_code', 'RESOURCE_NOT_FOUND');
        $response->assertJsonPath('message', 'The requested resource was not found.');
        $response->assertJsonPath('errors', []);
        $response->assertJsonStructure(['status', 'message', 'error_code', 'errors', 'correlation_id']);
    }

    /**
     * The insert was rejected by the NOT NULL constraint on $column — the
     * SPECIFIC integrity violation (SQLSTATE 23000) named in the DRIVER
     * message (errorInfo[2]), not the rendered query: the exception message
     * embeds the full insert column list, so matching it would false-pass
     * for a violation on any other column (review finding CR-M-1). A missing
     * table (42S02) cannot satisfy the assertion either.
     */
    protected function assertNotNullViolationOn(QueryException $queryException, string $column): void
    {
        $this->assertSame('23000', (string) $queryException->getCode());
        $this->assertStringContainsString(
            "Column '{$column}' cannot be null",
            (string) ($queryException->errorInfo[2] ?? ''),
        );
    }

    protected function openTheConsoleAs(?User $user): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->get($this->consoleUrl('/'));
    }

    protected function openTheCompanyDetailAs(User $user, string $companyId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/companies/'.$companyId));
    }

    protected function openTheCompanyDetail(): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ViewCompanyDetail::class, ['company' => $this->company->getKey()]);
    }

    protected function consoleUrl(string $path): string
    {
        return 'http://'.config('platform.panel_domain').$path;
    }

    protected function componentSnapshotFrom(TestResponse $pageResponse): string
    {
        preg_match('/wire:snapshot="([^"]+)"/', (string) $pageResponse->getContent(), $matches);
        $snapshot = $matches[1] ?? null;
        $this->assertIsString($snapshot);

        return html_entity_decode($snapshot);
    }

    protected function pageSnapshotFrom(TestResponse $pageResponse, string $pageClass): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $pageResponse->getContent(), $matches);
        $pageName = app('livewire')->new($pageClass)->getName();
        $snapshots = array_values(array_filter(
            array_map(fn (string $encodedSnapshot): string => html_entity_decode($encodedSnapshot), $matches[1]),
            fn (string $snapshot): bool => json_decode($snapshot, true)['memo']['name'] === $pageName,
        ));
        $this->assertCount(1, $snapshots);

        return $snapshots[0];
    }

    /**
     * Where a staff request the test sent from its known device came from, as its audit row records it.
     */
    protected function consoleRequestOriginOf(TestResponse $response): RequestOrigin
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);

        return new RequestOrigin(self::DEVICE_IP, self::DEVICE, $correlationId);
    }

    protected function mountedOnTheConsole(TestResponse $pageResponse, string $pageClass, string $actionName): string
    {
        return $this->updateSnapshotFrom($this->mountOnTheConsole($this->pageSnapshotFrom($pageResponse, $pageClass), $actionName));
    }

    /**
     * @param  array<string, mixed>  $form
     */
    protected function submitTheMountedForm(string $snapshot, array $form): TestResponse
    {
        $updates = collect($form)->mapWithKeys(fn (mixed $value, string $key): array => ["mountedActions.0.data.{$key}" => $value])->all();

        return $this->submitToTheConsole($snapshot, $updates, 'callMountedAction');
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    protected function submitToTheConsole(string $snapshot, array $updates, string $method): TestResponse
    {
        return $this->postJson(
            $this->consoleUrl(app('livewire')->getUpdateUri()),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => $method, 'params' => []]]]]],
            ['X-Livewire' => 'true'],
        );
    }

    /**
     * @return array<string, list<string>>
     */
    public static function provideFilteredFields(): array
    {
        return [
            'plan' => ['plan'],
            'status' => ['status'],
            'country' => ['country'],
        ];
    }

    protected function aCompanyOwnedByTheAdmin(): Company
    {
        $this->travelTo(now()->addDay());
        $company = Company::factory()->named(self::OTHER_COMPANY_NAME)->onTrial()->ownedBy($this->admin)->create();
        $this->attachMember($company, $this->admin, $this->seededRole('owner'));
        $this->travelBack();

        return $company;
    }

    protected function contosoAloneMatching(string $filteredField): string
    {
        return match ($filteredField) {
            'plan' => $this->enterpriseContosoBesideATrial(),
            'status' => $this->expiredContosoBesideATrial(),
            default => $this->contosoBesideAnotherCountry(),
        };
    }

    protected function enterpriseContosoBesideATrial(): string
    {
        $this->company->update(['current_billing_plan' => BillingPlan::Enterprise]);
        Company::factory()->onTrial()->create();
        Company::factory()->onPlan(BillingPlan::Free)->create();

        return BillingPlan::Enterprise->value;
    }

    protected function expiredContosoBesideATrial(): string
    {
        $this->company->update(['status' => CompanyStatus::TrialExpired]);
        Company::factory()->onTrial()->create();

        return CompanyStatus::TrialExpired->value;
    }

    protected function contosoBesideAnotherCountry(): string
    {
        Company::factory()->inCountry(Country::factory()->create())->create();

        return $this->company->country;
    }

    protected function assertReadRecorded(AuditAction $auditAction, AuditSubjectType $auditSubjectType, Model $model): void
    {
        $auditEntry = AuditEntry::query()->where('action', $auditAction)->sole();
        $this->assertSame([$auditSubjectType, $model->getKey(), $this->company->getKey()], [$auditEntry->subject_type, $auditEntry->subject_id, $auditEntry->company_id]);
        $this->assertSame([$this->platformAdmin->getKey(), AuditEntry::STAFF_ROLE_CODE, 'info'], [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->severity]);
        $this->assertSame([self::ORIGIN_IP, self::ORIGIN_USER_AGENT, self::ORIGIN_REQUEST_ID], [$auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id]);
    }

    protected function assertRefusalSentWith(TestResponse $response, string $message): void
    {
        $batch = $response->headers->get('X-Filament-Notifications');
        $this->assertIsString($batch);

        $notifications = app(NotificationMailbox::class)->pull([$batch]);
        $this->assertSame([[$message, 'danger']], array_map(fn (array $notification): array => [$notification['title'], $notification['status']], $notifications));
    }

    protected function assertRefusedWithoutReload(TestResponse $response, string $message): void
    {
        $this->assertRefusalSentWith($response, $message);
        $this->assertNull($response->json('components.0.effects.redirect'));
    }

    protected function assertPagesOfFifteenOnly(Testable $testable): void
    {
        $component = $testable->instance();
        $this->assertInstanceOf(HasTable::class, $component);
        $this->assertSame([self::PAGE_SIZE], $component->getTable()->getPaginationPageOptions());
    }

    protected function assertTableStateRefused(Testable $testable, AuditAction $auditAction): void
    {
        $testable->assertNotified('The list\'s filters, search or page could not be read.');
        $testable->assertCountTableRecords(0);
        $this->assertSame(1, AuditEntry::query()->where('action', $auditAction)->count());
    }

    /**
     * A filter form update redraws only the form, so the refusal clears the form and leaves the table as it was drawn.
     */
    protected function assertFilterFormRefused(Testable $testable, string $statePath, AuditAction $auditAction): void
    {
        $testable->assertNotified('The list\'s filters, search or page could not be read.');
        $testable->assertSet($statePath, null);
        $this->assertSame(1, AuditEntry::query()->where('action', $auditAction)->count());
    }

    protected function clearTheOwnersEmergencyContact(): void
    {
        CompanyUser::query()
            ->where('company_id', $this->company->getKey())
            ->where('user_id', $this->owner->getKey())
            ->update(['emergency_contact_name' => null, 'emergency_contact_email' => null, 'emergency_contact_phone' => null, 'emergency_contact_relationship' => null]);
    }

    protected function viewPlatformDashboard(): PlatformCounts
    {
        return app(ViewPlatformDashboardInteractor::class)->execute();
    }

    /**
     * @param  array{signups: array{?int, ?int}, companiesByStatus: array<string, int>|null, companiesByPlan: array<string, int>|null, people: array{?int, ?int}, trialsEndingSoon: ?int}  $expectedCounts
     */
    protected function assertPlatformCounts(PlatformCounts $platformCounts, array $expectedCounts): void
    {
        $this->assertSame($expectedCounts['signups'], [$platformCounts->signups, $platformCounts->recentSignups]);
        $this->assertSame($expectedCounts['companiesByStatus'], $platformCounts->companiesByStatus);
        $this->assertSame($expectedCounts['companiesByPlan'], $platformCounts->companiesByPlan);
        $this->assertSame($expectedCounts['people'], [$platformCounts->peopleInACompany, $platformCounts->accounts]);
        $this->assertSame($expectedCounts['trialsEndingSoon'], $platformCounts->trialsEndingSoon);
    }

    protected function failTheRead(string $sqlFragment): void
    {
        DB::beforeExecuting(function (string $query) use ($sqlFragment): void {
            if (str_contains($query, $sqlFragment)) {
                throw $this->syntheticQueryException(['sqlstate' => 'HY000', 'code' => 2006, 'message' => 'MySQL server has gone away']);
            }
        });
    }

    protected function aCompanyOwnedByAMember(CompanyFactory $companyFactory): Company
    {
        $owner = User::factory()->create();
        $company = $companyFactory->ownedBy($owner)->createOne();
        $this->attachMember($company, $owner, $this->seededRole('owner'));

        return $company;
    }

    protected function aPlatformWithEveryFigureDistinct(): void
    {
        $createdEarlierAt = now()->subDays(31);
        $endingSoonAt = now()->addDays(3);
        $endingLaterAt = now()->addDays(20);
        $companyFactories = [
            ...array_fill(0, 5, Company::factory()->trialExpired()->createdAt($createdEarlierAt)),
            Company::factory()->onTrial()->onTrialUntil($endingSoonAt)->createdAt($createdEarlierAt),
            Company::factory()->onTrial()->onPlan(BillingPlan::Free)->onTrialUntil($endingSoonAt)->createdAt($createdEarlierAt),
            ...array_fill(0, 3, Company::factory()->onTrial()->onPlan(BillingPlan::Starter)->onTrialUntil($endingSoonAt)),
            ...array_fill(0, 3, Company::factory()->onTrial()->onPlan(BillingPlan::Pro)->onTrialUntil($endingSoonAt)),
            Company::factory()->onTrial()->onPlan(BillingPlan::Pro)->onTrialUntil($endingLaterAt),
            Company::factory()->onTrial()->onPlan(BillingPlan::Enterprise)->onTrialUntil($endingLaterAt),
        ];

        foreach ($companyFactories as $companyFactory) {
            $this->aCompanyOwnedByAMember($companyFactory);
        }
    }

    protected function updateSnapshotFrom(TestResponse $updateResponse): string
    {
        $snapshot = $updateResponse->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function mountOnTheConsole(string $snapshot, string $actionName, array $context = []): TestResponse
    {
        return $this->postJson(
            $this->consoleUrl(app('livewire')->getUpdateUri()),
            ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'mountAction', 'params' => [$actionName, [], $context]]]]]],
            ['X-Livewire' => 'true'],
        );
    }

    /**
     * @param  list<class-string>  $exceptionClasses
     */
    protected function assertReportedExactly(array $exceptionClasses): void
    {
        Exceptions::assertReportedCount(count($exceptionClasses));
        array_map(fn (string $exceptionClass) => Exceptions::assertReported($exceptionClass), $exceptionClasses);
    }

    protected function assertSentToSignIn(TestResponse $response): void
    {
        $response->assertRedirect($this->consoleUrl('/login'));
        $this->assertGuest();
    }

    protected function assertConsoleNotRevealed(TestResponse $response): void
    {
        $response->assertNotFound();
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    protected function assertSentToSetUp(TestResponse $response, User $platformAdmin): void
    {
        $response->assertRedirect($this->consoleUrl('/multi-factor-authentication/set-up'));
        $this->assertAuthenticatedAs($platformAdmin);
    }

    protected function assertOneRefusalCounting(User $user, int $occurrences): void
    {
        $this->assertDatabaseCount('access_log', 1);
        $accessLogEntry = AccessLogEntry::query()->sole();
        $this->assertSame(AccessEvent::NotFound, $accessLogEntry->event);
        $this->assertSame($user->getKey(), $accessLogEntry->user_id);
        $this->assertNull($accessLogEntry->company_id);
        $this->assertSame($occurrences, $accessLogEntry->occurrences);
    }
}
