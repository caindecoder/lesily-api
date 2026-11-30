<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class AnonymousClassInTest extends TestCase
{
    // Happy
    #[Test]
    public function when_a_double_runs_then_its_calls_stay_its_own(): void
    {
        $double = new class
        {
            public function run(): void
            {
                $this->zed();
            }

            public function zed(): void {}
        };
        $double->run();
        $this->alpha();
    }

    protected function alpha(): void
    {
        $this->assertTrue(true);
    }

    protected function zed(): void {}
}
