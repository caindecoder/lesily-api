<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class ArrayAfterState
{
    public function build(): void
    {
        User::factory()->unverified()->create(['name' => 'Kamala Fernando']);
    }
}
