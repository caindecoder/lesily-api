<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class HelperBetweenTests extends TestCase
{
    // Sad
    #[Test]
    public function when_refused_then_refused(): void
    {
        $this->assertRefused();
    }

    protected function assertRefused(): void
    {
        $this->assertTrue(true);
    }

    // Happy
    #[Test]
    public function when_accepted_then_accepted(): void
    {
        $this->assertTrue(true);
    }
}
