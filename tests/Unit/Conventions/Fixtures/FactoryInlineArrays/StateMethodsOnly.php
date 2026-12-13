<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class StateMethodsOnly
{
    public function build(): void
    {
        User::factory()->unverified()->named('Kamala Fernando')->create();
    }
}
