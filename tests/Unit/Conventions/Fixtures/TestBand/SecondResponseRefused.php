<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class SecondResponseRefused extends TestCase
{
    // Happy
    #[Test]
    public function when_a_row_is_deleted_then_it_is_gone(): void
    {
        // Given (row 1)

        // When
        $response = $this->deleteJson('/api/rows/1');

        // Then the delete is served and the row no longer reads
        $response->assertNoContent();
        $readResponse = $this->getJson('/api/rows/1');
        $readResponse->assertNotFound();
    }
}
