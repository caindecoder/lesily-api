<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;

class StaticCallsOutOfOrder extends TestCase
{
    // Happy
    #[Test]
    public function when_a_row_is_built_then_built(): void
    {
        $this->assertSame('x', self::buildRow());
    }

    #[Test]
    public function when_a_row_is_checked_then_checked(): void
    {
        $this->assertTrue(static::checkRow());
    }

    protected static function checkRow(): bool
    {
        return true;
    }

    protected static function buildRow(): string
    {
        return 'x';
    }
}
