<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

abstract class AbstractBaseWithRefusal extends TestCase
{
    // Happy
    #[Test]
    public function when_a_missing_row_is_read_then_not_found(): void
    {
        // Given (no row 1)

        // When
        $response = $this->getJson('/api/rows/1');

        // Then
        $response->assertNotFound();
    }
}
