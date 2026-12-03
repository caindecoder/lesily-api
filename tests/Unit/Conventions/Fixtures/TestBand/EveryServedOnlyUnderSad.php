<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\Test;

class EveryServedOnlyUnderSad extends TestCase
{
    // Sad
    #[Test]
    public function when_assert_ok_then_served(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then the response is served and a later request is refused
        $response->assertOk();
        $this->getJson('/api/rows/2')->assertForbidden();
    }

    #[Test]
    public function when_assert_created_then_served(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertCreated();
    }

    #[Test]
    public function when_assert_no_content_then_served(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertNoContent();
    }

    #[Test]
    public function when_assert_accepted_then_served(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertAccepted();
    }

    #[Test]
    public function when_assert_successful_then_served(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertSuccessful();
    }
}
