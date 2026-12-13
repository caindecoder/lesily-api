<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class ArrayAfterFactory
{
    public function build(): void
    {
        User::factory()->create(['name' => 'Kamala Fernando']);
    }
}
