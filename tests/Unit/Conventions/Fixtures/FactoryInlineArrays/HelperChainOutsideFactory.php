<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;
use Database\Factories\UserFactory;

final class HelperChainOutsideFactory
{
    public function build(): void
    {
        $this->aUserFactory()->unverified()->create(['name' => 'Kamala Fernando']);
    }

    public function aUserFactory(): UserFactory
    {
        return User::factory();
    }
}
