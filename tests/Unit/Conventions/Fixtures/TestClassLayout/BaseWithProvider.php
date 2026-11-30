<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;

abstract class BaseWithProvider extends TestCase
{
    public static function baseRows(): array
    {
        return ['one' => ['x']];
    }
}
