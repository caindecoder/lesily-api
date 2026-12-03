<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class RefusalInTheGiven extends TestCase
{
    // Happy
    #[Test]
    public function when_a_role_is_granted_then_the_row_reads(): void
    {
        // Given the caller was refused before the grant
        $response = $this->getJson('/api/rows/1');
        $response->assertForbidden();

        // When
        $response = $this->getJson('/api/rows/1');

        // Then
        $response->assertOk();
    }
}
