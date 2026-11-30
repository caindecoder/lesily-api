<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class LowercaseHeading extends TestCase
{
    // Sad
    #[Test]
    public function when_first_then_first(): void
    {
        $this->assertTrue(true);
    }

    // sad
    #[Test]
    public function when_second_then_second(): void
    {
        $this->assertTrue(true);
    }
}
