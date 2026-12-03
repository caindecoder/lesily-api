<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Http\Responses\ApiErrorCode;

class ServedAndRefusedUnderSad extends TestCase
{
    // Sad
    #[Test]
    public function when_a_blank_row_is_sent_then_refused(): void
    {
        // Given (no rows)

        // When
        $response = $this->postJson('/api/rows', []);

        // Then
        $response->assertSuccessful();
        $this->assertRefusedWith($response, Response::HTTP_UNPROCESSABLE_ENTITY, ApiErrorCode::ValidationFailed);
    }
}
