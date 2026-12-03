<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class LaterRequestRefused extends TestCase
{
    // Happy
    #[Test]
    public function when_a_reset_is_asked_for_then_it_is_sent_once(): void
    {
        // Given (one allowance left)

        // When
        $response = $this->postJson('/api/password-reset', ['email' => 'a@b.lk']);

        // Then the reset is sent and the next ask is throttled
        $response->assertNoContent();
        $this->assertThrottled($this->postJson('/api/password-reset', ['email' => 'a@b.lk']));
    }
}
