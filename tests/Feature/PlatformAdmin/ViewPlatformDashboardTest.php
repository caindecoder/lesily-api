<?php

namespace Tests\Feature\PlatformAdmin;

use RuntimeException;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;

class ViewPlatformDashboardTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const array READY_MADE_COUNTED = [
        'signups' => [1, 1],
        'companiesByStatus' => ['trial' => 1, 'trial_expired' => 0],
        'companiesByPlan' => ['none' => 0, 'free' => 1, 'starter' => 0, 'pro' => 0, 'enterprise' => 0],
        'people' => [self::READY_MADE_PEOPLE, self::READY_MADE_PEOPLE + 1],
        'trialsEndingSoon' => 0,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::VIEWED_AT);
        $this->makeFreeTierCompany();
        $this->platformAdmin = $this->aPlatformAdmin();
    }

    // Edge
    #[Test, DataProvider('provideFailingReads')]
    public function when_a_count_cannot_be_read_then_it_is_reported_and_the_other_counts_still_return(string $sqlFragment, string $figure, array $blankedCounts): void
    {
        // Given Contoso, and one of the dashboard's reads failing
        Exceptions::fake();
        $this->failTheRead($sqlFragment);

        // When staff view the dashboard
        $platformCounts = $this->viewPlatformDashboard();

        // Then that read's figures are missing, the others are Contoso's, and the failure is reported
        $this->assertPlatformCounts($platformCounts, array_replace(self::READY_MADE_COUNTED, $blankedCounts));
        Exceptions::assertReported(fn (RuntimeException $runtimeException): bool => $runtimeException->getMessage() === "Platform count {$figure} could not be read.");
    }

    #[Test, DataProvider('provideSignupDates')]
    public function when_a_company_was_created_near_the_thirty_day_line_then_only_one_inside_it_is_a_recent_signup(int $secondsBeforeTheView, int $recentSignups): void
    {
        // Given Contoso, and a company on its trial created that long before the view
        $this->aCompanyOwnedByAMember(Company::factory()->onTrial()->createdAt(now()->subSeconds($secondsBeforeTheView)));

        // When staff view the dashboard
        $platformCounts = $this->viewPlatformDashboard();

        // Then both are signups, and only those created at or after thirty days before are recent
        $this->assertPlatformCounts($platformCounts, array_replace(self::READY_MADE_COUNTED, [
            'signups' => [2, $recentSignups],
            'companiesByStatus' => ['trial' => 2, 'trial_expired' => 0],
            'companiesByPlan' => ['none' => 1, 'free' => 1, 'starter' => 0, 'pro' => 0, 'enterprise' => 0],
            'people' => [self::READY_MADE_PEOPLE + 1, self::READY_MADE_PEOPLE + 2],
        ]));
    }

    public static function provideFailingReads(): array
    {
        return [
            'signups' => ['as recent', 'signups', ['signups' => [null, null]]],
            'companies by status' => ['group by `status`', 'companies by status', ['companiesByStatus' => null]],
            'companies by plan' => ['group by `current_billing_plan`', 'companies by plan', ['companiesByPlan' => null]],
            'people in a company' => ['from `company_user`', 'people in a company', ['people' => [null, self::READY_MADE_PEOPLE + 1]]],
            'accounts' => ['from `users`', 'accounts', ['people' => [self::READY_MADE_PEOPLE, null]]],
            'trials ending soon' => ['`trial_ends_at`', 'trials ending soon', ['trialsEndingSoon' => null]],
        ];
    }

    public static function provideSignupDates(): array
    {
        return [
            'created exactly thirty days before' => [30 * 86400, 2],
            'created thirty days and a second before' => [30 * 86400 + 1, 1],
            'created at the moment of the view' => [0, 2],
        ];
    }
}
