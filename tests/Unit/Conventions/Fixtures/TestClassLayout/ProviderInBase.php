<?php

namespace Tests\Unit\Conventions\Fixtures\TestClassLayout;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

class ProviderInBase extends BaseWithProvider
{
    // Sad
    #[Test, DataProvider('baseRows')]
    public function when_a_base_row_is_given_then_checked(string $row): void
    {
        $this->check($row);
    }

    protected function check(string $row): void
    {
        $this->assertSame('x', $row);
    }
}
