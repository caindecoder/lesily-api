<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class CamelCaseOutOfOrder extends TestCase
{
    // Happy
    #[Test]
    public function when_a_row_is_submitted_then_submitted(): void
    {
        $this->submitRow();
    }

    #[Test]
    public function when_a_row_is_refused_then_refused(): void
    {
        $this->assertRefused();
    }

    protected function assertRefused(): void
    {
        $this->assertTrue(true);
    }

    protected function submitRow(): void
    {
        $this->assertTrue(true);
    }
}
