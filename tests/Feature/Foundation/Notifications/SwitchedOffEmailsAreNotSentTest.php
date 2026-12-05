<?php

namespace Tests\Feature\Foundation\Notifications;

use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Mail\SystemNotificationMail;

class SwitchedOffEmailsAreNotSentTest extends NotificationsTestCase
{
    // Happy
    #[Test]
    public function when_a_welcome_from_my_other_company_arrives_after_i_switched_welcomes_off_then_it_reaches_my_inbox_without_an_email(): void
    {
        // Given the member also belongs to Fabrikam and switched team welcome emails off
        $otherCompany = $this->theMemberAlsoInFabrikam();
        $this->changeEmailPreferences($this->member, [self::WELCOMES_OFF]);
        Mail::fake();

        // When Fabrikam welcomes them to the team
        $notificationId = $this->aNotificationFor($this->member, NotificationType::TeamWelcome, $otherCompany);

        // Then the welcome is in their inbox under Fabrikam, and no email is queued
        $this->assertInInboxWithoutEmail($notificationId, $otherCompany);
    }

    protected function assertInInboxWithoutEmail(string $notificationId, Company $company): void
    {
        $this->assertDatabaseHas('notifications', ['id' => $notificationId, 'company_id' => $company->getKey()]);
        Mail::assertNotQueued(SystemNotificationMail::class);
    }
}
