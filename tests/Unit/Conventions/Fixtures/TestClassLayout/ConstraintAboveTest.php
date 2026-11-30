<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ConstraintAboveTest extends TestCase
{
    // Sad
    #[Test]
    public function when_first_then_first(): void
    {
        $this->assertTrue(true);
    }

    // Happy
    // The limiter is excluded from mutation testing: this test is the only guard on its key.
    #[Test]
    public function when_second_then_second(): void
    {
        $this->assertTrue(true);
    }
}
