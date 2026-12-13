<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class ArrayOnHeldFactory
{
    public function build(): void
    {
        $userFactory = User::factory()->unverified();
        $userFactory->createOne(['name' => 'Kamala Fernando']);
    }
}
