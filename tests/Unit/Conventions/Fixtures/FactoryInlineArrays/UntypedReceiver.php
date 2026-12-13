<?php

namespace Tests\Unit\Conventions\Fixtures\FactoryInlineArrays;

final class UntypedReceiver
{
    public function build(mixed $anything): void
    {
        $anything->create(['name' => 'Kamala Fernando']);
    }
}
