<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class EdgeLabelWithQualifier extends TestCase
{
    // Sad
    #[Test]
    public function when_first_then_first(): void
    {
        $this->assertTrue(true);
    }

    // Edge (rate limit) — keyed per IP
    #[Test]
    public function when_second_then_second(): void
    {
        $this->assertTrue(true);
    }
}
