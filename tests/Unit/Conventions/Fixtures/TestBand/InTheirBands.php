<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class InTheirBands extends TestCase
{
    // Sad
    #[Test]
    public function when_a_missing_row_is_read_then_not_found(): void
    {
        // Given (no row 1)

        // When
        $response = $this->getJson('/api/rows/1');

        // Then
        $response->assertNotFound();
    }

    // Edge
    #[Test]
    public function when_no_rows_exist_then_the_list_is_empty(): void
    {
        // Given (no rows)

        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertOk()->assertJsonPath('data', []);
    }

    // Happy
    #[Test]
    public function when_a_row_is_sent_then_it_is_created(): void
    {
        // Given (no rows)

        // When
        $response = $this->postJson('/api/rows', ['name' => 'one']);

        // Then
        $response->assertCreated();
    }
}
