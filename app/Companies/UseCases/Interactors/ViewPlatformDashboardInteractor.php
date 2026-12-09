<?php

namespace App\Companies\UseCases\Interactors;

use App\Companies\Values\PlatformCounts;

class ViewPlatformDashboardInteractor
{
    public function execute(): PlatformCounts
    {
        return new PlatformCounts(
            0,
            0,
            ['trial' => 0, 'trial_expired' => 0],
            ['none' => 0, 'free' => 0, 'starter' => 0, 'pro' => 0, 'enterprise' => 0],
            0,
            1,
            0,
        );
    }
}
