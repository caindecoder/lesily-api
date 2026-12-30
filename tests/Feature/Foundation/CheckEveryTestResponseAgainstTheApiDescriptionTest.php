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

class CheckEveryTestResponseAgainstTheApiDescriptionTest extends FoundationTestCase
{
    protected const array HEALTHY_BODY = [
        'status' => 'healthy',
        'checked_at' => '2026-12-30T10:00:00Z',
        'subsystems' => ['app' => 'up', 'database' => 'up', 'redis' => 'up', 'queue' => 'up'],
    ];

    // Sad
    #[Test, DataProvider('provideDepartures')]
    public function when_a_response_departs_from_the_api_description_then_the_check_refuses_it(array $body, int $status): void
    {
        // Given a health answer that departs from its description
        $response = $this->aResponseFrom('/api/health', $body, $status);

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
        $this->testResponses[] = $this->aResponseFrom('/api/health', ['status' => 'ok'] + self::HEALTHY_BODY, Response::HTTP_OK);

        // When the checks after the test run
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('in a way the API description does not allow');
        $this->assertPostConditions();

        // Then they refuse it
    }

    // Edge
    #[Test]
    public function when_a_response_comes_from_a_route_not_yet_described_then_it_is_not_checked(): void
    {
        // Given a body the description would refuse, answered by a route not yet described
        $response = $this->aResponseFrom('/api/v1/plans', ['plans' => 'none'], Response::HTTP_OK);

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it is left unchecked
        $this->assertFalse($this->isDescribed($response));
    }

    #[Test]
    public function when_a_response_comes_from_no_route_then_it_is_not_checked(): void
    {
        // Given a response to an address no route answers
        $response = $this->aResponseFrom('/api/not-a-route', ['anything' => 1], Response::HTTP_NOT_FOUND);

        // When the response is checked against the API description
        $this->assertMatchesTheApiDescription($response);

        // Then it is left unchecked
        $this->assertFalse($this->isDescribed($response));
    }

    // Happy
    #[Test, DataProvider('provideHealthAnswers')]
    public function when_a_health_answer_matches_the_api_description_then_the_check_passes_it(array $body, int $status): void
    {
        // Given a health answer as the description sets it out
        $response = $this->aResponseFrom('/api/health', $body, $status);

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

    protected function aResponseFrom(string $uri, array $body, int $status): TestResponse
    {
        $request = Request::create($uri);
        $route = collect($this->app->make(Router::class)->getRoutes()->getRoutes())
            ->first(fn (Route $route) => $route->matches($request));
        if ($route instanceof Route) {
            $request->setRouteResolver(fn () => $route);
        }

        return TestResponse::fromBaseResponse(new JsonResponse($body, $status), $request);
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
}
