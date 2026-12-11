<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Illuminate\Support\Facades\URL;
use Filament\Forms\Components\Select;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;

class OpenAnOwnershipTransferCaseInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected const string ASKED_CONTEXT = 'The owner has died; the family sent the death certificate and named the admin.';

    protected const string CASE_OPENED = 'The ownership-transfer case is open.';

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

    // Happy
    #[Test]
    public function when_staff_open_the_form_then_the_incoming_owner_choices_are_the_companys_members(): void
    {
        // Given Contoso's page is open, and another company with a member of its own
        $this->aCompanyMember($this->aCompanyOwnedByTheAdmin());
        $testable = $this->openTheCompanyDetail();

        // When staff open the form
        $testable->mountAction('openOwnershipTransferCase');

        // Then the choices are Contoso's three people, by name
        $this->assertIncomingOwnerChoices($testable, [$this->owner, $this->admin, $this->member]);
    }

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
