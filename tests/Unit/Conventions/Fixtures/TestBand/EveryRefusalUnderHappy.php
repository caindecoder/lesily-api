<?php

namespace Tests\Unit\Conventions\Fixtures\TestBand;

use Tests\TestCase;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Http\Responses\ApiErrorCode;

class EveryRefusalUnderHappy extends TestCase
{
    // Happy
    #[Test]
    public function when_assert_not_found_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertNotFound();
    }

    #[Test]
    public function when_assert_forbidden_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertForbidden();
    }

    #[Test]
    public function when_assert_unauthorized_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertUnauthorized();
    }

    #[Test]
    public function when_assert_unprocessable_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertUnprocessable();
    }

    #[Test]
    public function when_assert_conflict_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertConflict();
    }

    #[Test]
    public function when_assert_too_many_requests_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertTooManyRequests();
    }

    #[Test]
    public function when_assert_gone_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertGone();
    }

    #[Test]
    public function when_assert_method_not_allowed_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertMethodNotAllowed();
    }

    #[Test]
    public function when_assert_internal_server_error_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertInternalServerError();
    }

    #[Test]
    public function when_assert_service_unavailable_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $response->assertServiceUnavailable();
    }

    #[Test]
    public function when_assert_refused_with_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertRefusedWith($response, Response::HTTP_CONFLICT, ApiErrorCode::ValidationFailed);
    }

    #[Test]
    public function when_assert_validation_rejected_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertValidationRejected($response, 'name', 'The name field is required.');
    }

    #[Test]
    public function when_assert_role_insufficient_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertRoleInsufficient($response, 'users.view');
    }

    #[Test]
    public function when_assert_unauthenticated_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertUnauthenticated($response);
    }

    #[Test]
    public function when_assert_company_access_denied_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertCompanyAccessDenied($response);
    }

    #[Test]
    public function when_assert_resource_not_found_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertResourceNotFound($response);
    }

    #[Test]
    public function when_assert_failed_closed_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertFailedClosed($response);
    }

    // The limit is keyed per address, so one request is enough.
    #[Test]
    public function when_assert_throttled_then_refused(): void
    {
        // When
        $response = $this->getJson('/api/rows');

        // Then
        $this->assertThrottled($response);
    }
}
