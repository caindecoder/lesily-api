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
}
