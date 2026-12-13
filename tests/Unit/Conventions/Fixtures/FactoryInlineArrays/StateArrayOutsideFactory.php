<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

use App\Models\User;

final class StateArrayOutsideFactory
{
    public function build(): void
    {
        User::factory()->state(['name' => 'Kamala Fernando'])->create();
        User::factory()->count(2)->sequence(['name' => 'Kamala Fernando'], ['name' => 'Nimal Silva'])->create();
    }
}
