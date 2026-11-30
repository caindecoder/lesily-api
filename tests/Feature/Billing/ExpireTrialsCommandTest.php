<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use RuntimeException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Support\Facades\Queue;
use App\Companies\Enums\CompanyStatus;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\AssertionFailedError;
use Illuminate\Support\Facades\Notification;
use App\Companies\Events\CompanyTrialExpired;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Enums\AuditAction;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Reactors\TrialExpiredEmailReactor;
use App\Billing\Subscriptions\Aggregates\Subscription;
use App\Billing\Subscriptions\Enums\SubscriptionStatus;
use App\Companies\Entities\Company as CompanyReadModel;
use App\Companies\Aggregates\Company as CompanyAggregate;
use Tests\Feature\Foundation\InteractsWithQueuedReactors;
use App\Billing\Subscriptions\Events\SubscriptionTrialEnded;
use App\Foundation\EventStore\StoredEvents\Models\LesilyStoredEvent;
use App\Billing\Subscriptions\UseCases\Commands\ApplyTrialExpirationCommand;
use App\Billing\Subscriptions\Entities\Subscription as SubscriptionReadModel;
use App\Billing\Subscriptions\UseCases\Interactors\ApplyTrialExpirationInteractor;

/**
 * @testclass-carveout: console-command — the artifact IS the behavior (the trials:expire
 * scheduled scan; conv-plan §2.14 Rule B).
 */
class ExpireTrialsCommandTest extends BillingTestCase
{
    use FreeTierCompany;
    use InteractsWithQueuedReactors;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-07-02 09:00:00'));

        // Post-#04 every genesis enrolls its owner, so expiry fires the #08
        // owner-notification reactor; this suite tests expiry mechanics only.
        Notification::fake();
    }

    // Sad
    #[Test]
    public function when_the_trial_expiry_cannot_be_audited_then_the_company_stays_in_trial(): void
    {
        // Given a company whose trial elapsed yesterday, and an audit trail that cannot be written
        [$companyId, $subscriptionId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());
        $this->failTheAuditTrail();

        try {
            // When the daily scan runs
            $this->runExpireTrials()->run();
            $this->fail('The scan should surface the audit failure.');
        } catch (AssertionFailedError $assertionFailedError) {
            throw $assertionFailedError;
        } catch (RuntimeException) {
            // Then the company and its subscription are still in trial, with no expiry recorded
            $this->assertSame(CompanyStatus::Trial, CompanyReadModel::findOrFail($companyId)->status);
            $this->assertSame(SubscriptionStatus::Trial, SubscriptionReadModel::findOrFail($subscriptionId)->status);
            $this->assertSame(0, LesilyStoredEvent::query()->whereIn('event_class', [CompanyTrialExpired::class, SubscriptionTrialEnded::class])->count());
        }
    }

    // Edge
    #[Test]
    public function when_no_trial_has_elapsed_then_the_default_scan_expires_nothing(): void
    {
        // Given a company still within its trial
        [$companyId] = $this->givenTrialEndingAt(CarbonImmutable::now()->addDay());

        // When the daily scan runs with no --date (defaults to now)
        $this->runExpireTrials()->expectsOutputToContain('0 trial(s) expired.')->assertSuccessful();

        // Then the company is untouched — nothing audited beyond its signup
        $this->assertSame(CompanyStatus::Trial, CompanyReadModel::findOrFail($companyId)->status);
        $this->assertDatabaseCount('audit_trail', self::SIGNUP_AUDIT_ROWS);
    }

    // The cancelled subscription is filtered out of the scan, so a second run finds nothing
    #[Test]
    public function when_an_already_expired_trial_is_scanned_again_then_nothing_is_re_expired(): void
    {
        // Given a company whose elapsed trial was already expired by an earlier run
        [$companyId, $subscriptionId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());
        $this->runExpireTrials()->assertSuccessful();

        // When the daily scan runs again
        // Then nothing is re-expired — zero reported and each expiry event recorded exactly once
        $this->runExpireTrials()->expectsOutputToContain('0 trial(s) expired.')->assertSuccessful();
        $this->assertExpiredExactlyOnce($companyId);
    }

    // Kept for replay and future callers; the scan skips cancelled subscriptions, so only a direct call reaches them
    #[Test]
    public function when_an_already_expired_trial_is_expired_again_then_nothing_changes(): void
    {
        // Given a company and subscription whose trial has already been expired once
        [$companyId, $subscriptionId] = $this->givenTrialEndingAt(CarbonImmutable::now()->addDays(30));
        app(ApplyTrialExpirationInteractor::class)->execute(
            $this->expiryCommandFor($companyId, $subscriptionId),
        );

        // When the trial-expiry interactor runs again for them
        app(ApplyTrialExpirationInteractor::class)->execute(
            $this->expiryCommandFor($companyId, $subscriptionId),
        );

        // Then nothing changes — each expiry event was recorded, and audited, exactly once
        $this->assertExpiredExactlyOnce($companyId);
        $this->assertSame(1, AuditEntry::query()->where('action', AuditAction::TrialExpired)->count());
    }

    // A reactor run inside the expiry transaction would roll both aggregates back when it failed
    #[Test]
    public function when_a_queued_reactor_fails_after_the_trial_expiry_commits_then_the_expiry_is_not_undone(): void
    {
        // Given an elapsed trial and a reactor that fails at delivery time
        [$companyId, $subscriptionId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());
        Queue::fake();
        $this->bindThrowingTrialExpiredReactor();

        // When the daily scan runs and the deferred handlers are drained
        $this->runExpireTrials()->expectsOutputToContain('1 trial(s) expired.')->assertSuccessful();

        try {
            $this->runQueuedHandlersFor(CompanyTrialExpired::class);
            $this->fail('Draining the queued reactor should surface the induced failure.');
        } catch (AssertionFailedError $assertionFailedError) {
            throw $assertionFailedError;
        } catch (RuntimeException $runtimeException) {
            // Then the committed expiry survived the delivery failure
            $this->assertExpirySurvivedReactorFailure($companyId, $subscriptionId, $runtimeException);
        }
    }

    // The within-trial and exactly-at-cutoff rows force the strict trial_ends_at < asOf filter
    #[Test]
    #[DataProvider('cutoffBoundaryProvider')]
    public function when_the_command_runs_then_a_company_is_expired_only_if_its_trial_has_elapsed(
        string $trialEndsAt,
        string $asOf,
        CompanyStatus $companyStatus,
    ): void {
        // Given a company whose trial ends at a known instant
        [$companyId] = $this->givenTrialEndingAt(CarbonImmutable::parse($trialEndsAt));

        // When the daily trials:expire scan runs as of a given date
        $this->runExpireTrials($asOf)->assertSuccessful();

        // Then the company is expired only if its trial elapsed before the cutoff
        $this->assertSame($companyStatus, CompanyReadModel::findOrFail($companyId)->status);
    }

    // Happy
    #[Test]
    public function when_a_trial_has_elapsed_then_its_subscription_is_cancelled_as_trial_expired(): void
    {
        // Given a company whose trial elapsed yesterday
        [$companyId, $subscriptionId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());

        // When the daily scan runs for today (no --date — defaults to now)
        $this->runExpireTrials()->expectsOutputToContain('1 trial(s) expired.')->assertSuccessful();

        // Then the subscription ended as trial-expired
        $this->assertSubscriptionCancelledAsTrialExpired($subscriptionId);
    }

    #[Test]
    public function when_multiple_trials_have_elapsed_then_all_of_them_are_expired(): void
    {
        // Given two companies whose trials have elapsed
        [$firstCompanyId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());
        [$secondCompanyId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());

        // When the daily scan runs
        $this->runExpireTrials()->expectsOutputToContain('2 trial(s) expired.')->assertSuccessful();

        // Then both companies are read-only, each with its own expiry audited
        $this->assertBothCompaniesExpired($firstCompanyId, $secondCompanyId);
        $this->assertSame([1, 1], [$this->trialExpiryRowsOf($firstCompanyId), $this->trialExpiryRowsOf($secondCompanyId)]);
    }

    #[Test]
    public function when_a_trial_expires_then_it_is_audited_as_a_system_action(): void
    {
        // Given Contoso, whose trial elapsed yesterday
        [$companyId] = $this->givenTrialEndingAt(CarbonImmutable::now()->subDay());

        // When the daily scan runs
        $this->runExpireTrials()->assertSuccessful();

        // Then Contoso's expiry is audited as a system action
        $this->assertTrialExpiryAudited($companyId);
    }

    /**
     * A company as signup leaves it, created so its one trial ends at $trialEndsAt; the clock is back where it was.
     *
     * @return array{0: string, 1: string} the company id and its subscription id
     */
    protected function givenTrialEndingAt(CarbonInterface $trialEndsAt): array
    {
        $calledAt = CarbonImmutable::now();
        $this->travelTo(CarbonImmutable::instance($trialEndsAt)->subDays(CompanyAggregate::TRIAL_DAYS));
        $this->seedRbacCatalog();
        $company = $this->createCompanyOnTrialFor(User::factory()->create());
        $this->travelTo($calledAt);

        return [$company->getKey(), $this->subscriptionOf($company)->getKey()];
    }

    protected function runExpireTrials(?string $asOf = null): PendingCommand
    {
        $command = $this->artisan('trials:expire', $asOf !== null ? ['--date' => $asOf] : []);
        assert($command instanceof PendingCommand);

        return $command;
    }

    protected function assertExpiredExactlyOnce(string $companyId): void
    {
        $companyExpiries = LesilyStoredEvent::query()->whereForCompany($companyId)
            ->where('event_class', CompanyTrialExpired::class)->count();
        $subscriptionEndings = LesilyStoredEvent::query()->whereForCompany($companyId)
            ->where('event_class', SubscriptionTrialEnded::class)->count();

        $this->assertSame(1, $companyExpiries);
        $this->assertSame(1, $subscriptionEndings);
    }

    protected function expiryCommandFor(string $companyId, string $subscriptionId): ApplyTrialExpirationCommand
    {
        return ApplyTrialExpirationCommand::from([
            'company' => CompanyReadModel::query()->findOrFail($companyId),
            'subscription' => SubscriptionReadModel::query()->findOrFail($subscriptionId),
        ]);
    }

    protected function bindThrowingTrialExpiredReactor(): void
    {
        $this->app->bind(TrialExpiredEmailReactor::class, fn (): TrialExpiredEmailReactor => new class extends TrialExpiredEmailReactor
        {
            public function onCompanyTrialExpired(CompanyTrialExpired $event): void
            {
                throw new RuntimeException('Induced delivery-time reactor failure.');
            }
        });
    }

    protected function assertExpirySurvivedReactorFailure(string $companyId, string $subscriptionId, RuntimeException $runtimeException): void
    {
        $this->assertSame('Induced delivery-time reactor failure.', $runtimeException->getMessage());
        $this->assertSame(CompanyStatus::TrialExpired, CompanyReadModel::findOrFail($companyId)->status);
        $this->assertSubscriptionCancelledAsTrialExpired($subscriptionId);
    }

    protected function assertSubscriptionCancelledAsTrialExpired(string $subscriptionId): void
    {
        $subscription = SubscriptionReadModel::findOrFail($subscriptionId);

        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->status);
        $this->assertSame('trial-expired', $subscription->ended_source);
        $this->assertNotNull($subscription->cancelled_at);
    }

    // The exact-cutoff row sits at midnight = the parsed --date, so trial_ends_at < asOf is
    // strictly false — this is the row that pins `<` against a `<=` mutation.
    public static function cutoffBoundaryProvider(): array
    {
        return [
            'trial not yet elapsed' => ['2026-08-01 00:00:00', '2026-07-02', CompanyStatus::Trial],
            'trial ends exactly at cutoff' => ['2026-07-01 00:00:00', '2026-07-01', CompanyStatus::Trial],
            'trial elapsed' => ['2026-07-01 00:00:00', '2026-07-02', CompanyStatus::TrialExpired],
        ];
    }

    protected function assertBothCompaniesExpired(string $firstCompanyId, string $secondCompanyId): void
    {
        $this->assertSame(CompanyStatus::TrialExpired, CompanyReadModel::findOrFail($firstCompanyId)->status);
        $this->assertSame(CompanyStatus::TrialExpired, CompanyReadModel::findOrFail($secondCompanyId)->status);
    }

    protected function trialExpiryRowsOf(string $companyId): int
    {
        return AuditEntry::query()->where(['action' => AuditAction::TrialExpired, 'company_id' => $companyId])->count();
    }

    protected function assertTrialExpiryAudited(string $companyId): void
    {
        $eloquentStoredEvent = LesilyStoredEvent::query()
            ->where('aggregate_uuid', $companyId)
            ->where('event_class', CompanyTrialExpired::class)
            ->sole();
        $auditEntry = AuditEntry::query()->where('action', AuditAction::TrialExpired)->sole();

        $this->assertSame([
            'company_id' => $companyId,
            'stored_event_id' => $eloquentStoredEvent->getKey(),
            'event_class' => 'CompanyTrialExpired',
            'subject' => ['company', $companyId, 'Contoso'],
            'description' => 'Trial expired',
            'actor_and_origin' => [null, null, null, null, null, null],
            'severity' => 'info',
        ], [
            'company_id' => $auditEntry->company_id,
            'stored_event_id' => $auditEntry->stored_event_id,
            'event_class' => $auditEntry->event_class,
            'subject' => [$auditEntry->subject_type->value, $auditEntry->subject_id, $auditEntry->subject_label],
            'description' => $auditEntry->description,
            'actor_and_origin' => [$auditEntry->actor_user_id, $auditEntry->actor_role_code, $auditEntry->actor_label, $auditEntry->ip_address, $auditEntry->user_agent, $auditEntry->request_id],
            'severity' => $auditEntry->severity,
        ]);
    }
}
