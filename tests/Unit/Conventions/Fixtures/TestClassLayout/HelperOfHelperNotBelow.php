<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class HelperOfHelperNotBelow extends TestCase
{
    // Happy
    #[Test]
    public function when_outer_then_outer(): void
    {
        $this->outer();
    }

    #[Test]
    public function when_other_then_other(): void
    {
        $this->other();
    }

    protected function outer(): void
    {
        $this->inner();
    }

    protected function other(): void
    {
        $this->assertTrue(true);
    }

    protected function inner(): void
    {
        $this->assertTrue(true);
    }
}
