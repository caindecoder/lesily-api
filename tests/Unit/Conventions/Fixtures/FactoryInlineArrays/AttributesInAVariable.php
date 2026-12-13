<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class AttributesInAVariable
{
    /**
     * @param  array<string, string>  $attributes
     */
    public function build(array $attributes): void
    {
        User::factory()->create($attributes);
    }
}
