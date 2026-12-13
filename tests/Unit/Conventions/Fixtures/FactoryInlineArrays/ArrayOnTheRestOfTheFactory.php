<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class ArrayOnTheRestOfTheFactory
{
    public function build(): void
    {
        User::factory()->raw(['name' => 'Kamala Fernando']);
        User::factory()->createOneQuietly(['name' => 'Kamala Fernando']);
        User::factory()->createManyQuietly([['name' => 'Kamala Fernando']]);
        User::factory()->lazy(['name' => 'Kamala Fernando']);
        User::factory()->makeMany([['name' => 'Kamala Fernando']]);
        User::factory()->insert(['name' => 'Kamala Fernando']);
        User::factory()->prependState(['name' => 'Kamala Fernando'])->create();
        User::factory()->forEachSequence(['name' => 'Kamala Fernando'])->create();
        User::factory()->crossJoinSequence([['name' => 'Kamala Fernando']])->create();
    }
}
