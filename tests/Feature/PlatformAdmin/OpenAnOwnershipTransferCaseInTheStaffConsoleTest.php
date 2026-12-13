<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use Filament\Notifications\NotificationMailbox;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class OpenAnOwnershipTransferCaseInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected const string ASKED_CONTEXT = 'The owner has died; the family sent the death certificate and named the admin.';

    protected const string CASE_OPENED = 'The ownership-transfer case is open.';

    protected const string ALREADY_SUBMITTED = 'This form was already submitted.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_staff_open_a_case_without_saying_what_was_asked_then_the_field_shows_why_and_no_case_is_opened(): void
    {
        // Given Contoso's page is open
        $testable = $this->openTheCompanyDetail();

        // When staff open a case without saying what was asked
        $testable->callAction('openOwnershipTransferCase', data: ['requestedContext' => '']);

        // Then the field shows why, and nothing beyond the page's view is recorded
        $testable->assertHasActionErrors(['requestedContext' => 'The requested context field is required.']);
        $this->assertNoCaseOpened();
    }

    #[Test]
    public function when_the_same_open_form_is_submitted_twice_then_the_second_is_refused_and_one_case_is_opened(): void
    {
        // Given the open-case form is open on Contoso's page, and was submitted once
        $snapshot = $this->theOpenCaseFormOnTheConsole();
        $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => self::ASKED_CONTEXT], 'callMountedAction');

        // When staff submit the same form again
        $response = $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => self::ASKED_CONTEXT], 'callMountedAction');

        // Then the second is refused, and one case is opened
        $this->assertRefusalSentWith($response, self::ALREADY_SUBMITTED);
        $this->assertOneCaseOpened();
    }

    #[Test]
    public function when_the_open_case_token_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given Contoso's page is open with its form token
        $testable = $this->openTheCompanyDetail();
        $openCaseToken = $testable->get('openCaseToken');

        // When a client changes the token
        try {
            $testable->set('openCaseToken', 'a-token-of-their-own');
            $this->fail('the form token was changed');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, and the page keeps its own token
            $testable->assertSet('openCaseToken', $openCaseToken);
        }
    }

    #[Test]
    public function when_opening_the_case_fails_then_the_failure_is_raised_and_no_case_is_opened(): void
    {
        // Given the open-case form is open on Contoso's page, and the audit trail then fails
        $snapshot = $this->theOpenCaseFormOnTheConsole();
        $this->failTheAuditTrail();

        // When staff submit the form
        $response = $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => self::ASKED_CONTEXT], 'callMountedAction');

        // Then the failure is raised, and no case is opened
        $response->assertInternalServerError();
        $this->assertNoCaseOpened();
    }

    // Edge
    #[Test]
    public function when_staff_correct_a_refused_open_form_and_submit_it_again_then_the_case_is_opened(): void
    {
        // Given the open-case form is open on Contoso's page, and was submitted once without saying what was asked
        $snapshot = $this->theOpenCaseFormOnTheConsole();
        $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => ''], 'callMountedAction');

        // When staff submit the same form again with what was asked
        $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => self::ASKED_CONTEXT], 'callMountedAction');

        // Then the case is opened
        $this->assertOneCaseOpened();
    }

    #[Test]
    public function when_staff_submit_the_open_form_again_after_it_failed_then_the_case_is_opened(): void
    {
        // Given the open-case form is open on Contoso's page, the next audit entry fails, and the form was submitted once
        $snapshot = $this->theOpenCaseFormOnTheConsole();
        $this->failTheNextAuditEntry();
        $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => self::ASKED_CONTEXT], 'callMountedAction');

        // When staff submit the same form again
        $response = $this->submitToTheConsole($snapshot, ['mountedActions.0.data.requestedContext' => self::ASKED_CONTEXT], 'callMountedAction');

        // Then the case is opened, and its page opens
        $this->assertOneCaseOpened();
        $this->assertSentToTheOpenedCase($response);
    }

    #[Test]
    public function when_staff_open_a_second_case_from_a_fresh_page_then_it_is_opened_too(): void
    {
        // Given a case already opened from Contoso's page
        $this->openTheCompanyDetail()->callAction('openOwnershipTransferCase', data: ['requestedContext' => self::ASKED_CONTEXT]);

        // When staff open the page again and open a second case
        $this->openTheCompanyDetail()->callAction('openOwnershipTransferCase', data: ['requestedContext' => self::ASKED_CONTEXT]);

        // Then both cases are opened
        $this->assertDatabaseCount('ownership_transfer_cases', 2);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 4);
    }

    #[Test]
    public function when_staff_open_the_form_then_the_incoming_owner_choices_are_the_companys_members(): void
    {
        // Given Contoso's people named against the order they joined, and another company with a member of its own
        $this->owner->update(['name' => 'Ann Owner']);
        $this->admin->update(['name' => 'Cleo Admin']);
        $this->member->update(['name' => 'Ben Member']);
        $this->aCompanyMember($this->aCompanyOwnedByTheAdmin());
        $testable = $this->openTheCompanyDetail();

        // When staff open the form
        $testable->mountAction('openOwnershipTransferCase');

        // Then the choices are Contoso's three people, by name
        $this->assertIncomingOwnerChoices($testable, [$this->owner, $this->admin, $this->member]);
    }

    // Happy
    #[Test]
    public function when_staff_open_a_case_then_it_is_recorded_and_its_page_opens(): void
    {
        // Given Contoso's page is open
        $testable = $this->openTheCompanyDetail();

        // When staff open a case naming the admin as the incoming owner
        $testable->callAction('openOwnershipTransferCase', data: ['requestedContext' => self::ASKED_CONTEXT, 'newOwnerUserId' => $this->admin->getKey()]);

        // Then the success is shown, the case is on the record, and its page opens
        $this->assertCaseActionSucceeded($testable, self::CASE_OPENED);
        $this->assertCaseOpenedFromThePage($testable);
    }

    protected function assertNoCaseOpened(): void
    {
        $this->assertDatabaseCount('ownership_transfer_cases', 0);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
    }

    protected function theOpenCaseFormOnTheConsole(): string
    {
        $pageSnapshot = $this->companyPageSnapshotFrom($this->openTheCompanyDetailAs($this->platformAdmin, $this->company->getKey()));

        return $this->updateSnapshotFrom($this->mountOnTheConsole($pageSnapshot, 'openOwnershipTransferCase'));
    }

    protected function companyPageSnapshotFrom(TestResponse $pageResponse): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $pageResponse->getContent(), $matches);
        $pageName = app('livewire')->new(ViewCompanyDetail::class)->getName();
        $snapshots = array_values(array_filter(
            array_map(fn (string $encodedSnapshot): string => html_entity_decode($encodedSnapshot), $matches[1]),
            fn (string $snapshot): bool => json_decode($snapshot, true)['memo']['name'] === $pageName,
        ));
        $this->assertCount(1, $snapshots);

        return $snapshots[0];
    }

    protected function updateSnapshotFrom(TestResponse $updateResponse): string
    {
        $snapshot = $updateResponse->json('components.0.snapshot');
        $this->assertIsString($snapshot);

        return $snapshot;
    }

    protected function mountOnTheConsole(string $snapshot, string $actionName): TestResponse
    {
        return $this->postJson(
            $this->consoleUrl(app('livewire')->getUpdateUri()),
            ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'mountAction', 'params' => [$actionName]]]]]],
            ['X-Livewire' => 'true'],
        );
    }

    protected function assertRefusalSentWith(TestResponse $response, string $message): void
    {
        $batch = $response->headers->get('X-Filament-Notifications');
        $this->assertIsString($batch);

        $notifications = app(NotificationMailbox::class)->pull([$batch]);
        $this->assertSame([[$message, 'danger']], array_map(fn (array $notification): array => [$notification['title'], $notification['status']], $notifications));
    }

    protected function assertOneCaseOpened(): void
    {
        $this->assertDatabaseCount('ownership_transfer_cases', 1);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 2);
    }

    protected function assertSentToTheOpenedCase(TestResponse $response): void
    {
        $redirectUrl = $response->json('components.0.effects.redirect');
        $this->assertIsString($redirectUrl);
        $this->assertSame(ReviewOwnershipTransferCase::getUrl(['case' => OwnershipTransferCase::query()->sole()->getKey()]), $redirectUrl);
    }

    /**
     * @param  list<User>  $members
     */
    protected function assertIncomingOwnerChoices(Testable $testable, array $members): void
    {
        $expectedChoices = collect($members)->sortBy('name')->mapWithKeys(fn (User $member): array => [$member->getKey() => $member->name])->all();

        $testable->assertFormFieldExists('newOwnerUserId', fn (Select $select): bool => $select->getOptions() === $expectedChoices);
        $this->assertCount(3, $expectedChoices);
    }

    protected function assertCaseOpenedFromThePage(Testable $testable): void
    {
        $ownershipTransferCase = OwnershipTransferCase::query()->sole();

        $this->assertSame([$this->company->getKey(), self::ASKED_CONTEXT, $this->admin->getKey()], [$ownershipTransferCase->company_id, $ownershipTransferCase->requested_context, $ownershipTransferCase->new_owner_user_id]);
        $this->assertDatabaseHas('audit_trail', ['action' => 'case_opened', 'subject_id' => $ownershipTransferCase->getKey(), 'actor_user_id' => $this->platformAdmin->getKey()]);
        $testable->assertRedirect(ReviewOwnershipTransferCase::getUrl(['case' => $ownershipTransferCase->getKey()]));
    }
}
