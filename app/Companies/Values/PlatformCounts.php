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

    /**
     * @return array{signups: ?int, recentSignups: ?int, companiesByStatus: array<string, int>|null, companiesByPlan: array<string, int>|null, peopleInACompany: ?int, accounts: ?int, trialsEndingSoon: ?int}
     */
    public function toArray(): array
    {
        return [
            'signups' => $this->signups,
            'recentSignups' => $this->recentSignups,
            'companiesByStatus' => $this->companiesByStatus,
            'companiesByPlan' => $this->companiesByPlan,
            'peopleInACompany' => $this->peopleInACompany,
            'accounts' => $this->accounts,
            'trialsEndingSoon' => $this->trialsEndingSoon,
        ];
    }
}
