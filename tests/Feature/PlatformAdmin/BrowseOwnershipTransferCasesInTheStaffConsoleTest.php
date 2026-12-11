<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Livewire\Livewire;
use App\Companies\Entities\Company;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Livewire\Features\SupportTesting\Testable;
use App\Companies\Enums\OwnershipTransferCaseOutcome;
use App\Companies\IO\Filament\Pages\ListOwnershipTransferCases;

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
