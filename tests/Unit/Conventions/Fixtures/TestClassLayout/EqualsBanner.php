<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class EqualsBanner extends TestCase
{
    // Sad
    #[Test]
    public function when_first_then_first(): void
    {
        $this->assertTrue(true);
    }

    // === Edge ===
    #[Test]
    public function when_second_then_second(): void
    {
        $this->assertTrue(true);
    }
}
