<?php

namespace App\Companies\Values;

/**
 * The platform's counts for the staff dashboard; a figure that could not be read is null.
 */
readonly class PlatformCounts
{
    /**
     * @param  array<string, int>|null  $companiesByStatus
     * @param  array<string, int>|null  $companiesByPlan
     */
    public function __construct(
        public ?int $signups,
        public ?int $recentSignups,
        public ?array $companiesByStatus,
        public ?array $companiesByPlan,
        public ?int $peopleInACompany,
        public ?int $accounts,
        public ?int $trialsEndingSoon,
    ) {}
}
