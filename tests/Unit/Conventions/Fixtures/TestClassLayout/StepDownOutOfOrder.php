<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class StepDownOutOfOrder extends TestCase
{
    // Happy
    #[Test]
    public function when_first_then_first(): void
    {
        $this->first();
    }

    #[Test]
    public function when_second_then_second(): void
    {
        $this->second();
    }

    protected function second(): void
    {
        $this->assertTrue(true);
    }

    protected function first(): void
    {
        $this->assertTrue(true);
    }
}
