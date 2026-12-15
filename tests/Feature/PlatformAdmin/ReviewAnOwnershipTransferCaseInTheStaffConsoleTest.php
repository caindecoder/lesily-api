<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Companies\Entities\OwnershipTransferCase;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class ReviewAnOwnershipTransferCaseInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected const array CASE_ACTIONS = ['verify', 'execute', 'reject'];

    protected const string ASKED_CONTEXT = 'The owner has left the country; the board named the new owner.';

    protected const string OPENED_ON = '2026-11-02';

    protected const string VERIFIED_ON = '2026-11-05';

    protected const string CARRIED_OUT_ON = '2026-11-09';

    protected const string VERIFIED_BY = 'Vera Verifier';

    protected const string EXECUTED_BY = 'Ezra Executor';

    protected User $verifiedBy;

    protected User $executedBy;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
        $this->verifiedBy = User::factory()->named(self::VERIFIED_BY)->create();
        $this->executedBy = User::factory()->named(self::EXECUTED_BY)->create();
        $this->allowlist([$this->platformAdmin->getKey(), $this->verifiedBy->getKey(), $this->executedBy->getKey()]);
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_a_case_then_nothing_is_found(): void
    {
        // Given an open case on Contoso, and Contoso's owner, who is not on the staff list
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When they open the case's page
        $response = $this->openTheCasePageAs($this->owner, $ownershipTransferCase->getKey());

        // Then nothing is found, and no view is recorded
        $this->assertCasePageRefused($response);
    }

    #[Test]
    public function when_staff_open_an_unknown_case_then_nothing_is_found_and_no_view_is_recorded(): void
    {
        // Given no case with the id staff open
        // When staff open the page of a case that does not exist
        $response = $this->openTheCasePageAs($this->platformAdmin, (string) Str::uuid());

        // Then nothing is found, and only the ready-made company's rows are in the trail
        $this->assertCasePageRefused($response);
        $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS);
    }

    #[Test]
    public function when_the_case_the_page_acts_on_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given Contoso's open case is on the page, and another open case
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);
        $otherOwnershipTransferCase = $this->anOpenCaseFor($this->company);
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // When a client changes the case the page acts on
        try {
            $testable->set('caseId', $otherOwnershipTransferCase->getKey());
            $this->fail('the case id was changed');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, and the page still acts on its own case
            $testable->assertSet('caseId', $ownershipTransferCase->getKey());
        }
    }

    #[Test]
    #[DataProvider('provideCaseFields')]
    public function when_the_page_is_sent_back_what_it_shows_then_the_change_is_refused(string $field): void
    {
        // Given Contoso's open case on its page, and what the page shows in the field
        $testable = $this->reviewTheCase($this->anOpenCaseFor($this->company));
        $shownValue = $testable->get($field);
        $auditRows = AuditEntry::query()->count();

        // When a request sends that value back to the page
        try {
            $testable->set($field, $shownValue);
            $this->fail("The page let {$field} be rewritten.");
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, the field keeps its value and nothing more is recorded
            $testable->assertSet($field, $shownValue);
            $this->assertDatabaseCount('audit_trail', $auditRows);
        }
    }

    // Edge
    #[Test]
    #[DataProvider('provideCaseStates')]
    public function when_the_case_is_in_a_given_state_then_the_page_shows_that_states_fields(string $state): void
    {
        // Given a case on Contoso in that state
        $ownershipTransferCase = $this->aCaseIn($state);

        // When staff open the case's page
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // Then the page shows that state's fields, in order, and a dash for what the state has not reached
        $this->assertStateShown($testable, $state);
    }

    /**
     * @param  list<string>  $offeredActions
     */
    #[Test]
    #[DataProvider('provideActionsByState')]
    public function when_the_case_is_in_a_given_state_then_only_its_actions_are_offered(string $state, array $offeredActions): void
    {
        // Given a case on Contoso in that state
        $ownershipTransferCase = $this->aCaseIn($state);

        // When staff open the case's page
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // Then only the actions that state allows are offered
        $this->assertActionsOffered($testable, $offeredActions);
    }

    // Happy
    #[Test]
    public function when_staff_click_the_company_then_its_page_opens(): void
    {
        // Given an open case on Contoso
        $ownershipTransferCase = $this->anOpenCaseFor($this->company);

        // When staff open the case's page
        $testable = $this->reviewTheCase($ownershipTransferCase);

        // Then the company's name leads to its company page
        $testable->assertSeeHtml('href="'.ViewCompanyDetail::getUrl(['company' => $this->company->getKey()]).'"');
    }

    #[Test]
    public function when_staff_open_a_case_then_its_details_are_shown_and_the_view_is_recorded(): void
    {
        // Given a case on Contoso, opened, verified by one staff member and carried out by another on three different days, naming Contoso's member as the new owner
        $ownershipTransferCase = $this->aCarriedOutCase();

        // When staff open the case's page
        $response = $this->openTheCasePageAs($this->platformAdmin, $ownershipTransferCase->getKey());

        // Then every detail of the case is shown, and the view is recorded
        $this->assertCaseShown($response, $ownershipTransferCase);
        $this->assertCaseReadAudited($ownershipTransferCase, $this->platformAdmin, $response);
    }

    protected function openTheCasePageAs(User $user, string $caseId): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/ownership-transfer-cases/'.$caseId));
    }

    protected function assertCasePageRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'case_viewed']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideCaseFields(): array
    {
        return [
            'the details' => ['details'],
            'the company' => ['company'],
            'the people' => ['people'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function provideCaseStates(): array
    {
        return [
            'open' => ['open'],
            'verified' => ['verified'],
            'carried out' => ['carried out'],
            'turned down' => ['turned down'],
        ];
    }

    protected function aCaseIn(string $state): OwnershipTransferCase
    {
        $ownershipTransferCaseFactory = OwnershipTransferCase::factory()->forCompany($this->company);

        return match ($state) {
            'open' => $ownershipTransferCaseFactory->create(),
            'verified' => $ownershipTransferCaseFactory->verified()->verifiedBy($this->verifiedBy, CarbonImmutable::parse(self::VERIFIED_ON))->create(),
            'carried out' => $ownershipTransferCaseFactory->closedExecuted()->executedBy($this->executedBy, CarbonImmutable::parse(self::CARRIED_OUT_ON))->create(),
            default => $this->aClosedCaseFor($this->company, OwnershipTransferCaseOutcome::Rejected),
        };
    }

    protected function assertStateShown(Testable $testable, string $state): void
    {
        $testable->assertSeeTextInOrder(match ($state) {
            'open' => ['Open', '—', 'What was asked', 'Verified by', '—', 'Carried out by', '—'],
            'verified' => ['Verified', 'Verified by', self::VERIFIED_BY, self::VERIFIED_ON, 'Carried out by', '—'],
            'carried out' => ['Closed', 'Carried out', 'Carried out by', self::EXECUTED_BY, self::CARRIED_OUT_ON],
            default => ['Closed', 'Turned down', 'Identity could not be confirmed'],
        });
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function provideActionsByState(): array
    {
        return [
            'open' => ['open', ['verify', 'reject']],
            'verified' => ['verified', ['execute', 'reject']],
            'carried out' => ['carried out', []],
            'turned down' => ['turned down', []],
        ];
    }

    /**
     * @param  list<string>  $offeredActions
     */
    protected function assertActionsOffered(Testable $testable, array $offeredActions): void
    {
        foreach (self::CASE_ACTIONS as $caseAction) {
            in_array($caseAction, $offeredActions, true)
                ? $testable->assertActionVisible($caseAction)
                : $testable->assertActionHidden($caseAction);
        }
    }

    protected function aCarriedOutCase(): OwnershipTransferCase
    {
        $this->travelTo(self::OPENED_ON);
        $ownershipTransferCase = OwnershipTransferCase::factory()
            ->forCompany($this->company)
            ->withRequestedContext(self::ASKED_CONTEXT)
            ->proposedOwner($this->member)
            ->closedExecuted()
            ->verifiedBy($this->verifiedBy, CarbonImmutable::parse(self::VERIFIED_ON))
            ->executedBy($this->executedBy, CarbonImmutable::parse(self::CARRIED_OUT_ON))
            ->create();
        $this->travelBack();

        return $ownershipTransferCase;
    }

    protected function assertCaseShown(TestResponse $response, OwnershipTransferCase $ownershipTransferCase): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder([
            $ownershipTransferCase->getKey(), 'Closed', 'Carried out', self::ASKED_CONTEXT, self::OPENED_ON,
            $this->company->name,
            $this->member->name, self::VERIFIED_BY, self::VERIFIED_ON, self::EXECUTED_BY, self::CARRIED_OUT_ON,
        ]);
    }
}
