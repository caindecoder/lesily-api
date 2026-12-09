<?php

namespace Tests\Feature\PlatformAdmin;

use PHPUnit\Framework\Attributes\Test;

class ViewThePlatformDashboardBeforeAnyCompanyTest extends PlatformAdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::VIEWED_AT);
    }

    // Edge
    #[Test]
    public function when_no_company_exists_then_every_company_count_is_zero_and_only_the_staff_are_accounts(): void
    {
        // Given no company has signed up, and a staff member looks
        $this->aPlatformAdmin();

        // When staff view the dashboard
        $platformCounts = $this->viewPlatformDashboard();

        // Then every company count is zero, no one is in a company, and the staff member is the one account
        $this->assertPlatformCounts($platformCounts, [
            'signups' => [0, 0],
            'companiesByStatus' => ['trial' => 0, 'trial_expired' => 0],
            'companiesByPlan' => ['none' => 0, 'free' => 0, 'starter' => 0, 'pro' => 0, 'enterprise' => 0],
            'people' => [0, 1],
            'trialsEndingSoon' => 0,
        ]);
    }
}
