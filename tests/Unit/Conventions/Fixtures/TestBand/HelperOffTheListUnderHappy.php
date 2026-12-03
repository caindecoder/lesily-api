<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

class HelperOffTheListUnderHappy extends TestCase
{
    // Happy
    #[Test]
    public function when_a_case_is_rejected_then_it_reads_as_rejected(): void
    {
        // Given (an open case)

        // When
        $response = $this->postJson('/api/cases/1/reject');

        // Then
        $this->assertRejectedCase($response);
    }

    protected function assertRejectedCase(TestResponse $response): void
    {
        $response->assertOk();
    }
}
