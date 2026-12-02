<?php

namespace Tests\Feature\Foundation;

use Illuminate\Support\Str;
use Illuminate\Http\Response;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;

class AssignCorrelationIdTest extends FoundationTestCase
{
    protected string $suppliedId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->suppliedId = '01HZ9P0R7Y4WJT2NS5G8A1KCED';
    }

    // Sad
    #[Test]
    public function when_response_is_an_error_then_correlation_id_is_still_present(): void
    {
        // Given (a route that returns a non-2xx response)

        // When
        $response = $this->getCorrelationErrorProbe();

        // Then
        $this->assertErrorResponseCarriesCorrelationId($response);
    }

    #[Test]
    public function when_a_request_without_a_token_is_refused_then_the_refusal_carries_a_correlation_id(): void
    {
        // Given (no token is sent to an authenticated route)

        // When
        $response = $this->getJson('/api/_test/authenticated-probe');

        // Then
        $response->assertUnauthorized();
        $this->assertRefusalCorrelated($response);
    }

    #[Test]
    public function when_a_request_is_refused_by_the_rate_limit_then_the_refusal_carries_its_own_correlation_id(): void
    {
        // Given the one request a minute this route allows has been used
        $allowedId = $this->getJson('/api/_test/rate-limit-general-probe')->headers->get('Correlation-Id');

        // When another request follows
        $response = $this->getJson('/api/_test/rate-limit-general-probe');

        // Then the refusal carries an id of its own, not the earlier request's
        $response->assertTooManyRequests();
        $this->assertIsString($allowedId);
        $this->assertNotSame($allowedId, $this->assertRefusalCorrelated($response));
    }

    #[Test]
    #[DataProvider('provideRequestsNoRouteMatches')]
    public function when_a_request_matches_no_route_then_the_refusal_carries_a_correlation_id(string $method, string $uri, int $status, ApiErrorCode $apiErrorCode): void
    {
        // Given (no route answers this method and address)

        // When
        $response = $this->json($method, $uri);

        // Then
        $this->assertRefusedWith($response, $status, $apiErrorCode);
        $this->assertIsUuid7($this->assertRefusalCorrelated($response));
    }

    #[Test]
    public function when_a_body_is_larger_than_the_server_accepts_then_the_refusal_carries_a_correlation_id(): void
    {
        // Given (a body declared larger than PHP's post_max_size, refused before any route runs)

        // When
        $response = $this->call('POST', '/api/_test/correlation-probe', server: ['CONTENT_LENGTH' => (string) PHP_INT_MAX]);

        // Then
        $this->assertRefusedWith($response, Response::HTTP_REQUEST_ENTITY_TOO_LARGE, ApiErrorCode::HttpError);
        $this->assertRefusalCorrelated($response);
    }

    #[Test]
    public function when_a_client_supplies_a_correlation_id_to_a_url_no_route_matches_then_the_refusal_echoes_it(): void
    {
        // Given (the client sends its own Correlation-Id)

        // When
        $response = $this->getJson('/api/v1/no-route-matches-this', ['Correlation-Id' => $this->suppliedId]);

        // Then
        $response->assertNotFound();
        $this->assertSame($this->suppliedId, $this->assertRefusalCorrelated($response));
    }

    // Edge
    #[Test]
    public function when_client_supplies_correlation_id_then_it_is_propagated_unchanged(): void
    {
        // Given (the client sends its own Correlation-Id)

        // When
        $response = $this->getCorrelationProbe(['Correlation-Id' => $this->suppliedId]);

        // Then
        $this->assertCorrelationPropagated($response, $this->suppliedId);
    }

    #[Test]
    public function when_health_endpoint_polled_then_correlation_id_is_not_assigned(): void
    {
        // Given (Betterstack polling the health endpoint, which opts out)

        // When
        $response = $this->getHealth();

        // Then
        $this->assertNoCorrelationIdAssigned($response);
    }

    // Happy
    #[Test]
    public function when_no_correlation_id_supplied_then_a_uuid7_is_minted(): void
    {
        // Given (no Correlation-Id header is sent)

        // When
        $response = $this->getCorrelationProbe();

        // Then
        $this->assertCorrelationMinted($response);
    }

    protected function getCorrelationErrorProbe(): TestResponse
    {
        return $this->getJson('/api/_test/correlation-error-probe');
    }

    protected function assertErrorResponseCarriesCorrelationId(TestResponse $response): void
    {
        $response->assertNotFound();
        $this->assertNotEmpty($response->headers->get('Correlation-Id'));
    }

    protected function assertRefusalCorrelated(TestResponse $response): string
    {
        $correlationId = $response->headers->get('Correlation-Id');
        $this->assertIsString($correlationId);
        $response->assertJsonPath('correlation_id', $correlationId);

        return $correlationId;
    }

    /**
     * @return array<string, array{string, string, int, ApiErrorCode}>
     */
    public static function provideRequestsNoRouteMatches(): array
    {
        return [
            'an address no route matches' => ['GET', '/api/v1/no-route-matches-this', Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound],
            'a verb the matched address does not take' => ['POST', '/api/_test/correlation-probe', Response::HTTP_METHOD_NOT_ALLOWED, ApiErrorCode::HttpError],
        ];
    }

    protected function assertIsUuid7(string $correlationId): void
    {
        $this->assertTrue(Str::isUuid($correlationId), 'Correlation-Id is not a valid UUID.');
        $this->assertSame('7', $correlationId[14], 'Correlation-Id is not a UUIDv7.');
    }

    protected function getCorrelationProbe(array $headers = []): TestResponse
    {
        return $this->getJson('/api/_test/correlation-probe', $headers);
    }

    protected function assertCorrelationPropagated(TestResponse $response, string $expectedId): void
    {
        $response->assertOk();
        $response->assertHeader('Correlation-Id', $expectedId);
        $response->assertJsonPath('downstream_correlation_id', $expectedId);
    }

    protected function getHealth(): TestResponse
    {
        return $this->getJson('/api/health');
    }

    protected function assertNoCorrelationIdAssigned(TestResponse $response): void
    {
        $this->assertFalse($response->headers->has('Correlation-Id'));
    }

    protected function assertCorrelationMinted(TestResponse $response): void
    {
        $response->assertOk();

        $mintedId = $response->headers->get('Correlation-Id');
        $this->assertIsString($mintedId);
        $this->assertIsUuid7($mintedId);
        $response->assertJsonPath('downstream_correlation_id', $mintedId);
    }
}
