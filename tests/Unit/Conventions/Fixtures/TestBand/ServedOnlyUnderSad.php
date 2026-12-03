<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ServedOnlyUnderSad extends TestCase
{
    // Sad
    #[Test]
    public function when_rows_are_listed_then_they_are_listed(): void
    {
        // Given (two rows)

        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertOk();
    }
}
