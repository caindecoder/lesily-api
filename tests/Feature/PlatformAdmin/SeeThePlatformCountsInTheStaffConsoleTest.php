<?php

namespace Tests\Feature\PlatformAdmin;

use Livewire\Livewire;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use App\Companies\IO\Filament\Pages\ViewPlatformDashboard;

class SeeThePlatformCountsInTheStaffConsoleTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::VIEWED_AT);
        $this->makeFreeTierCompany();
        URL::forceRootUrl('http://'.config('platform.panel_domain'));
        $this->platformAdmin = $this->aPlatformAdminWithTwoStep();
    }

    // Edge
    #[Test]
    public function when_a_count_cannot_be_read_then_the_dashboard_shows_a_dash_for_it_and_the_other_counts(): void
    {
        // Given Contoso, and the trials-ending read failing
        Exceptions::fake();
        $this->failTheRead('`trial_ends_at`');

        // When staff open the dashboard
        $testable = $this->openTheDashboard();

        // Then that figure shows it could not be loaded, Contoso's signup still shows, and the failure is reported once
        $testable->assertSeeTextInOrder(['All time', '1', 'Trials ending in the next 7 days', '—', "couldn't load"]);
        Exceptions::assertReportedCount(1);
    }

    #[Test]
    public function when_companies_and_people_exist_then_the_dashboard_names_none_of_them(): void
    {
        // Given Contoso, its owner, admin and employee

        // When staff open the dashboard
        $testable = $this->openTheDashboard();

        // Then the counts show, and no company or person is named
        $testable->assertSeeText('People in a company');
        $testable->assertDontSeeText([$this->company->name, $this->owner->name, $this->owner->email, $this->member->name]);
    }

    // Happy
    #[Test]
    public function when_staff_open_the_dashboard_then_the_platform_counts_are_shown_in_order(): void
    {
        // Given Contoso beside fifteen companies, so that every figure is a different number
        $this->aPlatformWithEveryFigureDistinct();

        // When staff open the dashboard
        $testable = $this->openTheDashboard();

        // Then every figure shows under its label, in the page's order
        $testable->assertSeeTextInOrder([
            'All time', '16', 'Last 30 days', '9',
            'On trial', '11', 'Trial ended', '5',
            'No plan', '6', 'Free', '2', 'Starter', '3', 'Pro', '4', 'Enterprise', '1',
            'People in a company', '18', 'All accounts', '19',
            'Trials ending in the next 7 days', '8',
        ]);
    }

    protected function openTheDashboard(): Testable
    {
        $this->actingAs($this->platformAdmin);

        return Livewire::test(ViewPlatformDashboard::class);
    }
}
