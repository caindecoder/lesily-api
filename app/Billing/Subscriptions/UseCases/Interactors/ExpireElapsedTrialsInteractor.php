<?php

namespace App\Billing\Subscriptions\UseCases\Interactors;

use Carbon\CarbonInterface;
use App\Billing\Subscriptions\UseCases\Commands\ApplyTrialExpirationCommand;
use App\Billing\Subscriptions\UseCases\Repositories\SubscriptionRepositoryInterface;

/**
 * Daily scan that ends every elapsed trial. The boundary (the `trials:expire` command) hands
 * it the cutoff; it reads the (company, subscription) pairs from the repository and runs
 * the Pattern-A ApplyTrialExpirationInteractor once per pair. Delivery stays a thin appendix.
 */
class ExpireElapsedTrialsInteractor
{
    public function __construct(
        private SubscriptionRepositoryInterface $subscriptionRepository,
        private ApplyTrialExpirationInteractor $applyTrialExpirationInteractor,
    ) {}

    public function execute(CarbonInterface $runAt): int
    {
        $expiringTrials = $this->subscriptionRepository->listExpiringTrials($runAt);

        foreach ($expiringTrials as $expiringTrial) {
            $this->applyTrialExpirationInteractor->execute(ApplyTrialExpirationCommand::from($expiringTrial));
        }

        return count($expiringTrials);
    }
}
