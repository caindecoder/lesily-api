<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class HelperBeforeFirstTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function assertAccepted(): void
    {
        $this->assertTrue(true);
    }

    // Happy
    #[Test]
    public function when_accepted_then_accepted(): void
    {
        $this->assertAccepted();
    }
}
