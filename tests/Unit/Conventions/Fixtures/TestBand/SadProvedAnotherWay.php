<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class SadProvedAnotherWay extends TestCase
{
    // Sad
    #[Test]
    public function when_a_blank_row_is_sent_then_nothing_is_stored(): void
    {
        // Given (no rows)

        // When
        $response = $this->postJson('/api/rows', []);

        // Then
        $this->assertDatabaseMissing('rows', ['name' => '']);
    }
}
