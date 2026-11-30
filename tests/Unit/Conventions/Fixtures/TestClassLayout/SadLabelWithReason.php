<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class SadLabelWithReason extends TestCase
{
    // Sad
    #[Test]
    public function when_first_then_first(): void
    {
        $this->assertTrue(true);
    }

    // Sad — the request is refused before the lookup
    #[Test]
    public function when_second_then_second(): void
    {
        $this->assertTrue(true);
    }
}
