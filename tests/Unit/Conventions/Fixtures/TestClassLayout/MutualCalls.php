<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class MutualCalls extends TestCase
{
    // Happy
    #[Test]
    public function when_pinged_then_ponged(): void
    {
        $this->ping(1);
    }

    protected function ping(int $times): void
    {
        if ($times > 0) {
            $this->pong($times - 1);
        }
        $this->assertTrue(true);
    }

    protected function pong(int $times): void
    {
        $this->ping($times);
    }
}
