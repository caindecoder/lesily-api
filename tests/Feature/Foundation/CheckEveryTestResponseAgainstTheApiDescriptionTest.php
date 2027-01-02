<?php

namespace Tests\Feature\Foundation;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\Http\Responses\EnvelopeBuilder;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CheckEveryTestResponseAgainstTheApiDescriptionTest extends FoundationTestCase
{
    protected const array HEALTHY_BODY = [
        'status' => 'healthy',
        'checked_at' => '2026-12-30T10:00:00Z',
        'subsystems' => ['app' => 'up', 'database' => 'up', 'redis' => 'up', 'queue' => 'up'],
    ];

    protected const string LEFT_OUT = 'left out';

    // Sad
    #[Test, DataProvider('provideDepartures')]
    public function when_a_response_departs_from_the_api_description_then_the_check_refuses_it(array $body, int $status): void
    {
        // Given a health answer that departs from its description
        $response = $this->aResponseTo('GET', '/api/health', new JsonResponse($body, $status));

        // When the response is checked against the API description
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertMatchesTheApiDescription($response);

        // Then the check refuses it
    }

    #[Test]
    public function when_a_kept_response_departs_from_the_api_description_then_the_checks_after_the_test_refuse_it(): void
    {
        // Given a response the test kept that departs from its description
        $this->testResponses[] = $this->aResponseTo('GET', '/api/health', new JsonResponse(['status' => 'ok'] + self::HEALTHY_BODY, Response::HTTP_OK));

        // When the checks after the test run
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertPostConditions();

        // Then they refuse it
    }

    #[Test, DataProvider('provideRefusalDepartures')]
    public function when_a_refusal_departs_from_its_description_then_the_check_refuses_it(string $request, ApiErrorCode $apiErrorCode, array $departure): void
    {
        // Given a refusal as the API builds it, changed so that it departs from its description
        $response = $this->aRefusalTo($request, $apiErrorCode, $departure);

        // When the response is checked against the API description
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertMatchesTheApiDescription($response);

        // Then the check refuses it
    }

    #[Test]
    public function when_an_answer_comes_with_a_status_its_operation_does_not_list_then_the_check_refuses_it(): void
    {
        // Given a request for a reset link answered with a status its description never lists
        $response = $this->aResponseTo('POST', '/api/v1/auth/forgot-password', new Response('', Response::HTTP_OK));

        // When the response is checked against the API description
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertMatchesTheApiDescription($response);

        // Then the check refuses it
    }

    #[Test]
    public function when_a_no_content_answer_carries_a_body_then_the_check_refuses_it(): void
    {
        // Given a revoked session answered with a body where its description has none
        $response = $this->aResponseTo('DELETE', '/api/v1/me/sessions/7', new JsonResponse(['revoked' => true], Response::HTTP_NO_CONTENT));

        // When the response is checked against the API description
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertMatchesTheApiDescription($response);

        // Then the check refuses it
    }

    #[Test, DataProvider('provideEmptyBodies')]
    public function when_an_answer_that_should_carry_content_is_empty_then_the_check_refuses_it(string $content): void
    {
        // Given a profile answered with an empty body where its description sets out the profile
        $response = $this->aResponseTo('GET', '/api/v1/me', new Response($content, Response::HTTP_OK, ['Content-Type' => 'application/json']));

        // When the response is checked against the API description
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertMatchesTheApiDescription($response);

        // Then the check refuses it
    }

    #[Test]
    public function when_an_answer_comes_in_a_type_its_operation_does_not_describe_then_the_check_refuses_it(): void
    {
        // Given a health answer as text where its description sets out JSON
        $response = $this->aResponseTo('GET', '/api/health', new Response('healthy', Response::HTTP_OK, ['Content-Type' => 'text/plain']));

        // When the response is checked against the API description
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertMatchesTheApiDescription($response);

        // Then the check refuses it
    }

    // Edge
    #[Test]
    public function when_a_response_comes_from_a_route_not_yet_described_then_it_is_not_checked(): void
    {
        // Given a body the description would refuse, answered by a route not yet described
        $response = $this->aResponseTo('GET', '/api/v1/audit-trail', new JsonResponse(['plans' => 'none'], Response::HTTP_OK));

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it is left unchecked
        $this->assertFalse($this->isDescribed($response));
    }

    #[Test]
    public function when_a_response_comes_from_no_route_then_it_is_not_checked(): void
    {
        // Given a response to an address no route answers
        $response = $this->aResponseTo('GET', '/api/not-a-route', new JsonResponse(['anything' => 1], Response::HTTP_NOT_FOUND));

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it is left unchecked
        $this->assertFalse($this->isDescribed($response));
    }

    #[Test]
    public function when_a_no_content_answer_on_a_templated_route_is_empty_then_the_check_passes_it(): void
    {
        // Given a revoked session, answered on a route whose address names the session
        $response = $this->aResponseTo('DELETE', '/api/v1/me/sessions/7', new Response('', Response::HTTP_NO_CONTENT));

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it was checked by its route's template, and it passed
        $this->assertTrue($this->isDescribed($response));
    }

    #[Test]
    public function when_an_answer_comes_in_the_type_its_operation_describes_then_the_check_passes_it(): void
    {
        // Given a receipt answered as a PDF, the type its description sets out
        $response = $this->aResponseTo('GET', '/api/v1/invoices/an-invoice/receipt', new Response('%PDF-1.7', Response::HTTP_OK, ['Content-Type' => 'application/pdf']));

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it was checked by its route's template, and it passed
        $this->assertTrue($this->isDescribed($response));
    }

    #[Test]
    public function when_a_refusal_comes_from_the_signed_verify_link_then_its_template_is_checked(): void
    {
        // Given a verify link whose signature is refused, on a route whose address names the user and the email's hash
        $response = $this->aRefusalTo('GET /api/v1/auth/email/verify/1/abc', ApiErrorCode::InvalidSignature, []);

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it was checked by its route's template, and it passed
        $this->assertTrue($this->isDescribed($response));
    }

    // Happy
    #[Test, DataProvider('provideHealthAnswers')]
    public function when_a_health_answer_matches_the_api_description_then_the_check_passes_it(array $body, int $status): void
    {
        // Given a health answer as the description sets it out
        $response = $this->aResponseTo('GET', '/api/health', new JsonResponse($body, $status));

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it was checked, and it passed
        $this->assertTrue($this->isDescribed($response));
    }

    #[Test]
    public function when_a_test_receives_a_response_then_it_is_checked_after_the_test(): void
    {
        // Given the health check, a described route

        // When a test asks for it
        $this->getJson('/api/health');

        // Then the response is kept, and the checks after the test take it
        $this->assertCount(1, $this->testResponses);
        $this->assertPostConditions();
        $this->assertCount(0, $this->testResponses);
    }

    #[Test, DataProvider('provideRefusals')]
    public function when_a_refusal_matches_its_description_then_the_check_passes_it(string $request, ApiErrorCode $apiErrorCode, array $additional): void
    {
        // Given a refusal as the API builds it, with the fields its code adds
        $response = $this->aRefusalTo($request, $apiErrorCode, $additional);

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it was checked, and it passed
        $this->assertTrue($this->isDescribed($response));
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function provideDepartures(): array
    {
        $healthy = self::HEALTHY_BODY;

        return [
            'a time that is not text' => [['checked_at' => 1767088800] + $healthy, Response::HTTP_OK],
            'a field the description does not name' => [$healthy + ['uptime' => 'ten days'], Response::HTTP_OK],
            'a required field missing' => [array_diff_key($healthy, ['checked_at' => true]), Response::HTTP_OK],
            'a status word the description does not list' => [['status' => 'ok'] + $healthy, Response::HTTP_OK],
            'a subsystem word the description does not list' => [['subsystems' => ['app' => 'sick'] + $healthy['subsystems']] + $healthy, Response::HTTP_OK],
            'a subsystem that is not text' => [['subsystems' => ['app' => 1] + $healthy['subsystems']] + $healthy, Response::HTTP_OK],
            'a status code the description does not list' => [$healthy, Response::HTTP_INTERNAL_SERVER_ERROR],
        ];
    }

    protected function aResponseTo(string $method, string $uri, SymfonyResponse $response): TestResponse
    {
        $request = Request::create($uri, $method);
        $route = collect($this->app->make(Router::class)->getRoutes()->getRoutes())
            ->first(fn (Route $route) => $route->matches($request));
        if ($route instanceof Route) {
            $request->setRouteResolver(fn () => $route);
        }

        return TestResponse::fromBaseResponse($response, $request);
    }

    /**
     * @return array<string, array{string, ApiErrorCode, array<string, mixed>}>
     */
    public static function provideRefusalDepartures(): array
    {
        return [
            'a refusal with no error code' => ['POST /api/v1/auth/login', ApiErrorCode::Unauthenticated, ['error_code' => self::LEFT_OUT]],
            'a field message that is not text' => ['POST /api/v1/auth/register', ApiErrorCode::ValidationFailed, ['errors' => ['name' => [422]]]],
            'a field the description does not name' => ['POST /api/v1/auth/login', ApiErrorCode::Unauthenticated, ['hint' => 'try again']],
            'a wait that is text' => ['POST /api/v1/auth/login', ApiErrorCode::RateLimitExceeded, ['retry_after' => 'soon']],
            'a plan to upgrade to that is null' => ['POST /api/v1/auth/google', ApiErrorCode::FeatureNotAvailable, ['upgrade_url' => 'https://lesily.com/pricing', 'upgrade_to' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  the fields to set on the refusal; self::LEFT_OUT leaves its field out
     */
    protected function aRefusalTo(string $request, ApiErrorCode $apiErrorCode, array $changes): TestResponse
    {
        [$method, $uri] = explode(' ', $request, 2);
        $jsonResponse = EnvelopeBuilder::build($apiErrorCode, 'The request was refused.');
        $body = array_diff_key(
            [...$jsonResponse->getData(true), ...$changes],
            array_filter($changes, fn (mixed $value) => $value === self::LEFT_OUT),
        );

        return $this->aResponseTo($method, $uri, new JsonResponse($body, $jsonResponse->getStatusCode()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideEmptyBodies(): array
    {
        return [
            'an empty object' => ['{}'],
            'an empty list' => ['[]'],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function provideHealthAnswers(): array
    {
        $healthy = self::HEALTHY_BODY;

        return [
            'everything up' => [$healthy, Response::HTTP_OK],
            'the database down' => [['status' => 'unhealthy', 'subsystems' => ['database' => 'down'] + $healthy['subsystems']] + $healthy, Response::HTTP_SERVICE_UNAVAILABLE],
        ];
    }

    /**
     * @return array<string, array{string, ApiErrorCode, array<string, mixed>}>
     */
    public static function provideRefusals(): array
    {
        return [
            'not signed in' => ['POST /api/v1/auth/login', ApiErrorCode::Unauthenticated, []],
            'fields refused' => ['POST /api/v1/auth/register', ApiErrorCode::ValidationFailed, ['errors' => [
                'name' => ['The name field is required.'],
                'email' => ['The email field is required.', 'The email field must be a valid email address.'],
            ]]],
            'too many requests' => ['POST /api/v1/auth/login', ApiErrorCode::RateLimitExceeded, ['retry_after' => 30]],
            'a feature the plan lacks' => ['POST /api/v1/auth/google', ApiErrorCode::FeatureNotAvailable, ['upgrade_url' => 'https://lesily.com/pricing', 'upgrade_to' => 'Starter']],
            'a server failure' => ['POST /api/v1/auth/login', ApiErrorCode::InternalError, []],
        ];
    }
}
