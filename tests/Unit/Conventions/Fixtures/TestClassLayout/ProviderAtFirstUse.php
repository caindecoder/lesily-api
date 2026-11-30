<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

class ProviderAtFirstUse extends TestCase
{
    // Sad
    #[Test, DataProvider('rows')]
    public function when_a_row_is_given_then_checked(string $row): void
    {
        $this->check($row);
    }

    public static function rows(): array
    {
        return ['one' => ['x']];
    }

    protected function check(string $row): void
    {
        $this->assertSame('x', $row);
    }
}
