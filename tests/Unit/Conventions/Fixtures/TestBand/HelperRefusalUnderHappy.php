<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Http\Responses\ApiErrorCode;

class HelperRefusalUnderHappy extends TestCase
{
    // Happy
    #[Test]
    public function when_a_duplicate_row_is_sent_then_refused(): void
    {
        // Given (row 1 exists)

        // When
        $response = $this->postJson('/api/rows', ['id' => 1]);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::ValidationFailed);
    }
}
