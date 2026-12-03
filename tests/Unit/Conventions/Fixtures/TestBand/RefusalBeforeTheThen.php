<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class RefusalBeforeTheThen extends TestCase
{
    // Happy
    #[Test]
    public function when_a_row_is_read_after_a_refused_probe_then_it_reads(): void
    {
        // Given (row 1)

        // When
        $response = $this->getJson('/api/rows/1');
        $response->assertNotFound();

        // Then
        $response->assertOk();
    }
}
