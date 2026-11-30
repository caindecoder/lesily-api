<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

class ProviderBetweenTests extends TestCase
{
    // Sad
    #[Test, DataProvider('invalidRows')]
    public function when_a_row_is_invalid_then_refused(string $row): void
    {
        $this->assertNotSame('', $row);
    }

    public static function invalidRows(): array
    {
        return ['empty' => ['x']];
    }

    // Happy
    #[Test]
    public function when_accepted_then_accepted(): void
    {
        $this->assertTrue(true);
    }
}
