<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class UnreachedLast extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->prepare();
    }

    // Happy
    #[Test]
    public function when_checked_then_checked(): void
    {
        $this->check();
    }

    protected function check(): void
    {
        $this->assertTrue(true);
    }

    protected function prepare(): void {}
}
