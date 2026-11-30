<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

abstract class AbstractBase extends TestCase
{
    protected function helperFirst(): void {}

    #[Test]
    public function when_inherited_then_runs(): void
    {
        $this->assertTrue(true);
    }
}
