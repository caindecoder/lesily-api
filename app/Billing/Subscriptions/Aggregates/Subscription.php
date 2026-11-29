<?php

namespace App\Billing\Subscriptions\Aggregates;

use Carbon\CarbonImmutable;
use App\Foundation\EventStore\AggregateRoot;
use App\Billing\Subscriptions\Enums\SubscriptionStatus;
use App\Billing\Subscriptions\Events\SubscriptionTrialEnded;
use App\Billing\Subscriptions\Events\SubscriptionTrialStarted;
use App\Billing\Subscriptions\UseCases\Commands\StartTrialCommand;
use App\Billing\Subscriptions\Exceptions\SubscriptionAlreadyStartedException;

class Subscription extends AggregateRoot
{
    protected ?SubscriptionStatus $subscriptionStatus = null;

    public function startTrial(StartTrialCommand $startTrialCommand): static
    {
        if ($this->subscriptionStatus !== null) {
            throw SubscriptionAlreadyStartedException::withId($this->uuid());
        }

        return $this->forCompany($startTrialCommand->company->getKey())
            ->recordThat(new SubscriptionTrialStarted(
                companyId: $startTrialCommand->company->getKey(),
                trialEndsAt: $startTrialCommand->trialEndsAt,
            ));
    }

    public function endTrial(string $source): static
    {
        if ($this->subscriptionStatus !== SubscriptionStatus::Trial) {
            return $this;
        }

        return $this->recordThat(new SubscriptionTrialEnded(source: $source, endedAt: CarbonImmutable::now()));
    }

    protected function applySubscriptionTrialStarted(SubscriptionTrialStarted $subscriptionTrialStarted): void
    {
        $this->subscriptionStatus = SubscriptionStatus::Trial;
    }

    protected function applySubscriptionTrialEnded(SubscriptionTrialEnded $subscriptionTrialEnded): void
    {
        $this->subscriptionStatus = SubscriptionStatus::Cancelled;
    }
}
