<?php

namespace Tests\Feature\Companies;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use App\Companies\Aggregates\Company;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Notification;
use App\Companies\Events\CompanyTrialExpired;
use App\Companies\Entities\Company as CompanyReadModel;
use App\Foundation\Notifications\Enums\NotificationType;
use Tests\Feature\Foundation\InteractsWithQueuedReactors;
use App\Foundation\Notifications\Notifications\SystemNotification;

class TrialExpiredNotificationTest extends CompaniesTestCase
{
    use FreeTierCompany;
    use InteractsWithQueuedReactors;

    private const COMPANY_NAME = 'Contoso';

    // Edge
    // Only the owner-role filter keeps the demoted member here from being emailed.
    #[Test]
    public function when_an_expired_company_has_members_but_no_owner_then_no_notification_is_sent(): void
    {
        // Given a trial company whose only membership no longer holds the owner role
        Notification::fake();
        $companyId = $this->givenTrialCompany();
        $this->demoteGenesisOwner($companyId);

        // When the trial expires
        $this->expire($companyId);

        // Then nothing is sent
        Notification::assertNothingSent();
    }

    #[Test]
    public function when_a_trial_expires_then_another_companys_owner_is_not_notified(): void
    {
        // Given a trial company with its genesis-enrolled owner, and another company with its own owner
        Notification::fake();
        $companyId = $this->givenTrialCompany();
        $owner = $this->genesisOwnerOf($companyId);
        $otherUser = $this->aCompanyMember(CompanyReadModel::factory()->create(), 'owner');

        // When the first company's trial expires
        $this->expire($companyId);

        // Then only its own owner is notified, not the other company's
        $this->assertNotifiedExactly($owner, $otherUser, $companyId);
    }

    #[Test]
    public function when_a_trial_expires_then_the_owner_notice_is_queued_not_sent_inline(): void
    {
        // Given a trial company, with the fakes armed only after genesis
        $companyId = $this->givenTrialCompany();
        Notification::fake();
        Queue::fake();

        // When the trial expires
        $this->expire($companyId);

        // Then the notice is deferred — not sent inline — and delivers to the owner at the drain
        $this->assertReactorDeferred(CompanyTrialExpired::class, SystemNotification::class);
        $this->runQueuedHandlersFor(CompanyTrialExpired::class);
        Notification::assertSentTo($this->genesisOwnerOf($companyId), SystemNotification::class);
    }

    // Happy
    // Other members get no email; their read-only banner lives in the frontend.
    #[Test]
    public function when_a_trial_expires_then_only_the_owner_is_notified(): void
    {
        // Given a trial company with its genesis-enrolled owner and a non-owner member
        Notification::fake();
        $companyId = $this->givenTrialCompany();
        $owner = $this->genesisOwnerOf($companyId);
        $member = $this->aCompanyMember(CompanyReadModel::query()->findOrFail($companyId), 'admin');

        // When the trial expires
        $this->expire($companyId);

        // Then only the owner receives the trial-ended notification
        $this->assertNotifiedExactly($owner, $member, $companyId);
    }

    protected function givenTrialCompany(): string
    {
        $this->seedRbacCatalog();

        return $this->createCompanyOnTrialFor(User::factory()->create())->getKey();
    }

    protected function demoteGenesisOwner(string $companyId): void
    {
        CompanyReadModel::query()->findOrFail($companyId)
            ->users()->updateExistingPivot(
                $this->genesisOwnerOf($companyId)->getKey(),
                ['role_id' => $this->seededRole('admin')->getKey()],
            );
    }

    protected function genesisOwnerOf(string $companyId): User
    {
        $ownerId = CompanyReadModel::query()->findOrFail($companyId)->owner_id;

        return User::query()->findOrFail($ownerId);
    }

    protected function expire(string $companyId): void
    {
        Company::retrieve($companyId)->trialExpire()->persist();
    }

    protected function assertNotifiedExactly(User $recipient, User $otherUser, string $companyId): void
    {
        Notification::assertSentTo(
            $recipient,
            SystemNotification::class,
            fn (SystemNotification $systemNotification): bool => $systemNotification->notificationType === NotificationType::GeneralAccountNotice
                && $systemNotification->companyName === self::COMPANY_NAME
                && $systemNotification->companyId === $companyId,
        );
        Notification::assertNotSentTo($otherUser, SystemNotification::class);
    }
}
