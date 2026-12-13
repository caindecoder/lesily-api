<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class ArrayOnOtherCreators
{
    public function build(): void
    {
        User::factory()->createOne(['name' => 'Kamala Fernando']);
        User::factory()->createMany([['name' => 'Kamala Fernando']]);
        User::factory()->createQuietly(['name' => 'Kamala Fernando']);
        User::factory()->make(['name' => 'Kamala Fernando']);
        User::factory()->makeOne(['name' => 'Kamala Fernando']);
    }
}
