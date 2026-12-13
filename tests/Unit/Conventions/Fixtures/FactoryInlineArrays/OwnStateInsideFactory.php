<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
final class OwnStateInsideFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [];
    }

    public function namedKamala(): static
    {
        return $this->state(['name' => 'Kamala Fernando']);
    }

    public function namedKamalaUnverified(): static
    {
        return $this->namedKamala()->state(['email_verified_at' => null]);
    }

    public function namedKamalaTwiceOver(): static
    {
        return $this->namedKamala()->namedKamalaUnverified()->state(['remember_token' => null]);
    }

    public function withNothingAfter(): static
    {
        return $this->afterCreating(function (): void {});
    }
}
