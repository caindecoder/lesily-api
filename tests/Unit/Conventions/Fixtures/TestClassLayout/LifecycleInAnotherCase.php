<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class LifecycleInAnotherCase extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
    }

    protected function setup(): void
    {
        parent::setUp();
    }

    protected function teardown(): void
    {
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
    }

    // Happy
    #[Test]
    public function when_checked_then_checked(): void
    {
        $this->assertTrue(true);
    }
}
