<?php

namespace Tests\Feature\Foundation;

use App\Models\User;
use RuntimeException;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Notifications\Enums\NotificationType;
use App\Foundation\Notifications\Mail\SystemNotificationMail;
use App\Foundation\Notifications\Entities\NotificationPreference;
use App\Foundation\Notifications\Notifications\SystemNotification;

class ReceiveEmailNotificationTest extends FoundationTestCase
{
    // Sad
    #[Test]
    public function when_email_delivery_fails_then_the_failure_is_logged_without_alerting_the_user(): void
    {
        Exceptions::fake();
        $systemNotificationMail = new SystemNotificationMail(NotificationType::AccountSecurityAlert, 'Contoso');

        $systemNotificationMail->failed(new RuntimeException('Mail server unavailable'));

        $this->assertFailureLoggedWithRetryConfig($systemNotificationMail);
    }

    // Edge
    #[Test]
    public function when_a_notice_carries_details_then_its_email_and_in_app_record_keep_them(): void
    {
        // Given a user
        Mail::fake();
        $recipient = User::factory()->create();
        $details = ['request' => '0199e3a4-7b2c-7d10-9f3e-5a6b7c8d9e0f', 'deadline' => '31 Oct 2026, 09:00 UTC'];

        // When a notice naming a request and its deadline is raised for them
        $recipient->notify(new SystemNotification(NotificationType::DsarDeadlineMissed, 'Contoso', null, $details));

        // Then its email and its in-app record both keep those details
        Mail::assertQueued(SystemNotificationMail::class, fn (SystemNotificationMail $systemNotificationMail): bool => $systemNotificationMail->details === $details);
        $this->assertSame($details, $recipient->notifications()->sole()->data['details']);
    }

    #[Test]
    public function when_a_notice_concerns_the_whole_account_then_it_is_stored_without_a_company(): void
    {
        // Given a user
        Mail::fake();
        $recipient = User::factory()->create();

        // When an account-level notice is raised for them
        $recipient->notify(new SystemNotification(NotificationType::PasswordChanged, 'Contoso', null));

        // Then its in-app record belongs to no company
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $recipient->getKey(),
            'company_id' => null,
        ]);
    }

    #[Test]
    #[DataProvider('provideOptOutTypes')]
    public function when_user_opted_out_of_a_non_critical_notification_then_email_is_skipped_but_in_app_is_created(NotificationType $notificationType): void
    {
        // Given a user who opted out of this type's email
        Mail::fake();
        $recipient = User::factory()->create();
        $this->optOutOfMail($recipient, $notificationType);

        // When a notice of the type is raised for them
        $recipient->notify(new SystemNotification($notificationType, 'Contoso', null));

        // Then only the in-app record is delivered
        $this->assertOnlyInAppDelivered($recipient);
    }

    #[Test]
    #[DataProvider('provideCriticalTypes')]
    public function when_notification_is_critical_then_user_opt_out_is_ignored_and_email_is_sent(NotificationType $notificationType): void
    {
        // Given a user who opted out of this critical type's email
        Mail::fake();
        $recipient = User::factory()->create();
        $this->optOutOfMail($recipient, $notificationType);

        // When a notice of the type is raised for them
        $recipient->notify(new SystemNotification($notificationType, 'Contoso', null));

        // Then the email is queued anyway, beside the in-app record
        $this->assertEmailQueuedAndInAppCreated($recipient);
    }

    #[Test]
    #[DataProvider('preferredLocaleProvider')]
    public function when_recipient_has_a_preferred_locale_then_the_email_is_rendered_in_that_locale(string $locale): void
    {
        Mail::fake();
        $recipient = User::factory()->locale($locale)->create();

        $recipient->notify(new SystemNotification(NotificationType::AccountSecurityAlert, 'Contoso', null));

        $this->assertEmailRenderedInLocale($locale);
    }

    #[Test]
    public function when_notification_is_dispatched_then_its_content_is_scoped_to_the_recipient_company(): void
    {
        Mail::fake();
        $recipientCompany = Company::factory()->create();
        $otherCompany = Company::factory()->create();
        $recipient = User::factory()->create();

        $recipient->notify(new SystemNotification(NotificationType::AccountSecurityAlert, $recipientCompany->name, $recipientCompany->getKey()));

        $this->assertContentScopedToCompany($recipient, $recipientCompany, $otherCompany);
    }

    #[Test]
    public function when_a_notification_is_dispatched_then_the_in_app_record_is_created_and_email_is_queued_independently(): void
    {
        Mail::fake();
        $recipient = User::factory()->create();

        $recipient->notify(new SystemNotification(NotificationType::AccountSecurityAlert, 'Contoso', null));

        $this->assertInAppCreatedAndEmailQueuedIndependently($recipient);
    }

    // Happy
    #[Test]
    public function when_the_email_is_built_then_its_subject_is_the_localised_template_with_the_company_name(): void
    {
        $systemNotificationMail = new SystemNotificationMail(NotificationType::AccountSecurityAlert, 'Contoso');

        $this->assertSame('Security alert for Contoso', $systemNotificationMail->envelope()->subject);
    }

    #[Test]
    public function when_a_notification_is_raised_for_a_user_then_an_email_and_an_in_app_notification_are_delivered(): void
    {
        Mail::fake();
        $recipient = User::factory()->create();

        $recipient->notify(new SystemNotification(NotificationType::AccountSecurityAlert, 'Contoso', null));

        $this->assertDeliveredAcrossBothChannels($recipient);
    }

    protected function assertFailureLoggedWithRetryConfig(SystemNotificationMail $systemNotificationMail): void
    {
        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame(3, $systemNotificationMail->tries);
        $this->assertSame([1, 5, 15], $systemNotificationMail->backoff);
    }

    /**
     * @return array<string, array{NotificationType}>
     */
    public static function provideOptOutTypes(): array
    {
        return [
            'an account notice' => [NotificationType::GeneralAccountNotice],
            'a team welcome' => [NotificationType::TeamWelcome],
            'a withdrawn data request' => [NotificationType::DsarRequestWithdrawn],
        ];
    }

    protected function optOutOfMail(User $recipient, NotificationType $notificationType): void
    {
        NotificationPreference::factory()->mailDisabled($recipient, $notificationType)->create();
    }

    protected function assertOnlyInAppDelivered(User $recipient): void
    {
        Mail::assertNotQueued(SystemNotificationMail::class);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $recipient->getKey()]);
    }

    /**
     * @return array<string, array{NotificationType}>
     */
    public static function provideCriticalTypes(): array
    {
        return [
            'a security alert' => [NotificationType::AccountSecurityAlert],
            'a password change' => [NotificationType::PasswordChanged],
            'a Google account link' => [NotificationType::GoogleAccountLinked],
            'a Google account unlink' => [NotificationType::GoogleAccountUnlinked],
            'an ownership handover' => [NotificationType::OwnershipReceived],
            'a ready data export' => [NotificationType::DsarExportReady],
            'a failed data export' => [NotificationType::DsarExportFailed],
            'a missed data-request deadline' => [NotificationType::DsarDeadlineMissed],
            'a breach notice to a company' => [NotificationType::BreachCompanyNotice],
            "a company's breach filing request" => [NotificationType::BreachFilingRequested],
            'a breach filed with the regulator' => [NotificationType::BreachFiledWithRegulator],
            'a missed breach deadline' => [NotificationType::BreachDeadlineMissed],
        ];
    }

    protected function assertEmailQueuedAndInAppCreated(User $recipient): void
    {
        Mail::assertQueued(SystemNotificationMail::class);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $recipient->getKey()]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function preferredLocaleProvider(): array
    {
        return [
            'Sinhala' => ['si'],
            'Tamil' => ['ta'],
            'English' => ['en'],
        ];
    }

    protected function assertEmailRenderedInLocale(string $expected): void
    {
        Mail::assertQueued(
            SystemNotificationMail::class,
            fn (SystemNotificationMail $systemNotificationMail): bool => $systemNotificationMail->locale === $expected,
        );
    }

    protected function assertContentScopedToCompany(User $recipient, Company $recipientCompany, Company $otherCompany): void
    {
        $databaseNotification = $recipient->notifications()->sole();
        $this->assertSame($recipientCompany->getKey(), $databaseNotification->company_id);
        $this->assertSame($recipientCompany->name, $databaseNotification->data['company_name']);
        $this->assertNotSame($otherCompany->name, $databaseNotification->data['company_name']);
        $this->assertSame(NotificationType::AccountSecurityAlert->value, $databaseNotification->data['notification_type']);
    }

    protected function assertInAppCreatedAndEmailQueuedIndependently(User $recipient): void
    {
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $recipient->getKey(),
            'type' => SystemNotification::class,
        ]);
        Mail::assertQueued(SystemNotificationMail::class);
    }

    protected function assertDeliveredAcrossBothChannels(User $recipient): void
    {
        Mail::assertQueued(
            SystemNotificationMail::class,
            fn (SystemNotificationMail $systemNotificationMail): bool => $systemNotificationMail->hasTo($recipient->email)
                && $systemNotificationMail->envelope()->replyTo !== [],
        );
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $recipient->getKey()]);
    }
}
