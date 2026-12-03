<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class WhenAssignsNothing extends TestCase
{
    // Happy
    #[Test]
    public function when_a_missing_row_is_read_then_not_found(): void
    {
        // Given (no row 1)

        // When / Then
        $this->getJson('/api/rows/1')->assertNotFound();
    }
}
