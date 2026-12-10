<?php

namespace Database\Factories;

use App\Models\User;
use DateTimeInterface;
use App\Companies\Entities\Company;
use App\Companies\Enums\CompanyStatus;
use App\Foundation\Billing\Enums\Addon;
use App\Companies\Entities\CompanySettings;
use App\Foundation\Billing\Enums\BillingPlan;
use App\Foundation\CountryConfig\Entities\Country;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    protected $model = Company::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'br_number' => fake()->unique()->numerify('PV-########'),
            'epf_number' => fake()->unique()->numerify('EPF-#######'),
            'country' => 'LK',
            'owner_id' => User::factory(),
            'current_billing_plan' => BillingPlan::Free,
            'status' => CompanyStatus::Trial,
        ];
    }

    /**
     * A company whose 30-day trial has lapsed (Day-31 read-only state). A
     * trial-expired company has never subscribed, so its plan is NULL by
     * construction (ERD-1-02) — the state encodes both for realism.
     */
    public function trialExpired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CompanyStatus::TrialExpired,
            'current_billing_plan' => null,
        ]);
    }

    public function createdAt(DateTimeInterface $createdAt): static
    {
        return $this->state(fn (array $attributes): array => [
            'created_at' => $createdAt,
        ]);
    }

    public function named(string $name): static
    {
        return $this->state(fn (array $attributes): array => [
            'name' => $name,
        ]);
    }

    public function keepingAccessLogFor(int $years): static
    {
        return $this->state(fn (array $attributes): array => [
            'access_log_retention_years' => $years,
        ]);
    }

    public function onPlan(BillingPlan $billingPlan): static
    {
        return $this->state(fn (array $attributes): array => [
            'current_billing_plan' => $billingPlan,
        ]);
    }

    /**
     * A company on its 30-day trial as signup creates it: trial status, no plan stored.
     */
    public function onTrial(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CompanyStatus::Trial,
            'current_billing_plan' => null,
        ]);
    }

    /**
     * A company mid-trial with a pinned expiry — gives trial_ends_at a real
     * value so its wire serialization has teeth (UC-1-032 exact contract).
     */
    public function onTrialUntil(DateTimeInterface $endsAt): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CompanyStatus::Trial,
            'trial_ends_at' => $endsAt,
        ]);
    }

    /**
     * A company with no plan stored. Its status stays trial, so the gates hold it to the
     * top plan — state onTrial() or trialExpired() when that matters.
     */
    public function withoutPlan(): static
    {
        return $this->state(fn (array $attributes): array => [
            'current_billing_plan' => null,
        ]);
    }

    public function withAddon(Addon $addon): static
    {
        return $this->afterCreating(function (Company $company) use ($addon): void {
            $company->addons()->create(['addon' => $addon]);
        });
    }

    /**
     * A company with its settings row — production's genesis invariant (every
     * company gets one, following its country, from CompanySettingsProjector).
     * Required by any fixture whose response renders the settings sub-object
     * (UC-1-032 CompanyResource).
     */
    public function withSettings(): static
    {
        return $this->afterCreating(function (Company $company): void {
            CompanySettings::factory()->create(['company_id' => $company->getKey()]);
        });
    }

    /**
     * A company whose editable settings are its own values, not its country's.
     */
    public function withOwnSettings(): static
    {
        return $this->afterCreating(function (Company $company): void {
            CompanySettings::factory()->ownValues()->create(['company_id' => $company->getKey()]);
        });
    }

    public function inCountry(Country $country): static
    {
        return $this->state(fn (array $attributes): array => [
            'country' => $country->code,
        ]);
    }

    public function ownedBy(User $owner): static
    {
        return $this->state(fn (array $attributes): array => [
            'owner_id' => $owner->getKey(),
        ]);
    }

    public function registeredAs(string $brNumber, string $epfNumber): static
    {
        return $this->state(fn (array $attributes): array => [
            'br_number' => $brNumber,
            'epf_number' => $epfNumber,
        ]);
    }
}
