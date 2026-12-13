<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
final class OtherFactoryInsideFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return [];
    }

    public function withAnotherUser(): static
    {
        return $this->afterCreating(function (): void {
            User::factory()->create(['name' => 'Kamala Fernando']);
        });
    }

    public function withAHeldUser(): static
    {
        return $this->afterCreating(function (): void {
            $userFactory = User::factory();
            $userFactory->create(['name' => 'Kamala Fernando']);
        });
    }
}
