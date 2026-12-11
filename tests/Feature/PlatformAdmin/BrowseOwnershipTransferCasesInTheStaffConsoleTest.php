<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use App\Companies\Entities\OwnershipTransferCase;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ListOwnershipTransferCases;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

class BrowseOwnershipTransferCasesInTheStaffConsoleTest extends OwnershipTransferCasesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Sad
    #[Test]
    public function when_a_signed_in_person_who_is_not_staff_opens_the_case_queue_then_nothing_is_found(): void
    {
        // Given Contoso's owner, who is not on the staff list
        // When they open the case queue
        $response = $this->openTheCaseQueueAs($this->owner);

        // Then nothing is found, and no view is recorded
        $this->assertQueueRefused($response);
    }

    #[Test]
    public function when_the_queue_is_opened_for_a_malformed_company_then_staff_see_the_refusal_and_no_cases(): void
    {
        // Given an open case on Contoso
        $this->anOpenCaseFor($this->company);

        // When staff open the queue for a company id that is not one
        $testable = $this->browseTheCaseQueue('not-a-company-id');

        // Then staff see the refusal, no case is shown, and no view is recorded
        $this->assertRefusalShown($testable);
    }

    #[Test]
    public function when_the_company_the_queue_is_narrowed_to_is_changed_from_the_page_then_the_change_is_refused(): void
    {
        // Given Contoso's queue is open, and another company the ready-made admin owns
        $testable = $this->browseTheCaseQueue($this->company->getKey());
        $otherCompany = $this->aCompanyOwnedByTheAdmin();

        // When a request rewrites the company the queue is narrowed to
        try {
            $testable->set('companyId', $otherCompany->getKey());
            $this->fail('The queue let its company be rewritten.');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, and only Contoso's view is recorded
            $this->assertDatabaseCount('audit_trail', self::READY_MADE_AUDIT_ROWS + 1);
        }
    }

    // Edge
    #[Test]
    public function when_there_are_no_cases_then_the_page_says_so(): void
    {
        // Given Contoso, with no ownership-transfer case
        // When staff open the case queue
        $testable = $this->browseTheCaseQueue();

        // Then the page says there are none
        $this->assertNothingQueued($testable);
    }

    // Happy
    #[Test]
    public function when_the_queue_is_opened_for_one_company_then_only_its_cases_are_shown(): void
    {
        // Given an open case on Contoso and one on a company the ready-made admin owns
        $contososCase = $this->anOpenCaseFor($this->company);
        $otherCompanysCase = $this->anOpenCaseFor($this->aCompanyOwnedByTheAdmin());

        // When staff open the queue for Contoso
        $testable = $this->browseTheCaseQueue($this->company->getKey());

        // Then only Contoso's case is shown
        $this->assertOnlyCaseShown($testable, $contososCase, $otherCompanysCase);
    }

    #[Test]
    public function when_staff_open_the_case_queue_then_each_case_shows_its_details_and_the_view_is_recorded(): void
    {
        // Given another company's case, turned down, opened two days ago, and then Contoso's open case, opened today
        $otherCompany = $this->anOlderTurnedDownCaseBesideContosos();

        // When staff open the case queue
        $response = $this->openTheCaseQueueAs($this->platformAdmin);

        // Then each case shows its details, newest first, and the view is recorded
        $this->assertCasesShown($response, $otherCompany);
        $this->assertQueueReadAudited($this->platformAdmin, $response, ['filters' => [], 'result_count' => 2, 'page' => 1]);
    }

    protected function openTheCaseQueueAs(User $user, string $query = ''): TestResponse
    {
        $this->actingAs($user);

        return $this->get($this->consoleUrl('/ownership-transfer-cases'.$query));
    }

    protected function assertQueueRefused(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertDatabaseMissing('audit_trail', ['action' => 'case_queue_viewed']);
    }

    protected function assertRefusalShown(Testable $testable): void
    {
        $testable->assertNotified('The company id field must be a valid UUID.');
        $testable->assertCountTableRecords(0);
        $this->assertDatabaseMissing('audit_trail', ['action' => 'case_queue_viewed']);
    }

    protected function browseTheCaseQueue(?string $companyId = null): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::withQueryParams($companyId === null ? [] : ['company' => $companyId])
            ->test(ListOwnershipTransferCases::class);
    }

    protected function assertNothingQueued(Testable $testable): void
    {
        $testable->assertSeeText('No ownership-transfer cases');
        $testable->assertCountTableRecords(0);
    }

    protected function assertOnlyCaseShown(Testable $testable, OwnershipTransferCase $shownCase, OwnershipTransferCase $hiddenCase): void
    {
        $testable->assertCanSeeTableRecords([$shownCase]);
        $testable->assertCanNotSeeTableRecords([$hiddenCase]);
        $testable->assertCountTableRecords(1);
    }

    protected function anOlderTurnedDownCaseBesideContosos(): Company
    {
        $otherCompany = $this->aCompanyOwnedByTheAdmin();
        $this->travelTo(now()->subDays(2));
        $this->aClosedCaseFor($otherCompany, OwnershipTransferCaseOutcome::Rejected);
        $this->travelBack();
        $this->anOpenCaseFor($this->company);

        return $otherCompany;
    }

    protected function assertCasesShown(TestResponse $response, Company $otherCompany): void
    {
        $response->assertOk();
        $response->assertSeeTextInOrder([
            $this->company->name, 'Open', '—', now()->format('Y-m-d'),
            $otherCompany->name, 'Closed', 'Turned down', now()->subDays(2)->format('Y-m-d'),
        ]);
    }
}
