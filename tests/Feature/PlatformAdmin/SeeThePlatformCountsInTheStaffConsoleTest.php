<?php

namespace Tests\Feature\PlatformAdmin;

use Livewire\Livewire;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AuditTrail\Entities\AuditEntry;
use App\Companies\IO\Filament\Pages\ViewPlatformDashboard;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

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

    // Sad
    #[Test]
    public function when_the_dashboard_is_sent_back_its_counts_then_the_change_is_refused(): void
    {
        // Given the dashboard is open, and the counts it shows
        $testable = $this->openTheDashboard();
        $shownCounts = $testable->get('figures');
        $auditRows = AuditEntry::query()->count();

        // When a request sends those counts back to the page
        try {
            $testable->set('figures', $shownCounts);
            $this->fail('The page let figures be rewritten.');
        } catch (CannotUpdateLockedPropertyException) {
            // Then the change is refused, the counts stay as shown and nothing is recorded
            $testable->assertSet('figures', $shownCounts);
            $this->assertDatabaseCount('audit_trail', $auditRows);
        }
    }

    // Edge
    #[Test, DataProvider('provideFiguresThatFailToLoad')]
    public function when_a_count_cannot_be_read_then_the_dashboard_shows_a_dash_for_it_and_the_other_counts(string $sqlFragment, string $figureLabel): void
    {
        // Given Contoso beside fifteen companies, and one of the dashboard's reads failing
        $this->aPlatformWithEveryFigureDistinct();
        Exceptions::fake();
        $this->failTheRead($sqlFragment);

        // When staff open the dashboard
        $testable = $this->openTheDashboard();

        // Then that figure shows it could not be loaded, the others still show, and the failure is reported once
        $testable->assertSeeTextInOrder([$figureLabel, '—', "couldn't load"]);
        $testable->assertSeeTextInOrder(['All time', '16', 'People in a company', '18']);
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

    public static function provideFiguresThatFailToLoad(): array
    {
        return [
            'trials ending soon' => ['`trial_ends_at`', 'Trials ending in the next 7 days'],
            'companies by status' => ['group by `status`', 'On trial'],
            'companies by plan' => ['group by `current_billing_plan`', 'No plan'],
        ];
    }
}
