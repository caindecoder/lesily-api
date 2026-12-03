<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class CombinedWhenThen extends TestCase
{
    // Happy
    #[Test]
    public function when_a_stale_row_is_saved_then_conflict(): void
    {
        // Given (someone else changed row 1)

        // When / Then the save is refused
        $response = $this->putJson('/api/rows/1', []);
        $response->assertConflict();
    }
}
