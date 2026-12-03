<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ForbiddenUnderHappy extends TestCase
{
    // Happy
    #[Test]
    public function when_a_stranger_reads_a_row_then_forbidden(): void
    {
        // Given (the caller is not a member)

        // When
        $response = $this->getJson('/api/rows/1');

        // Then
        $response->assertForbidden();
    }
}
