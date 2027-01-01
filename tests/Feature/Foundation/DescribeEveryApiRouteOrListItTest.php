<?php

namespace Tests\Feature\Foundation;

use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Auth\Middleware\Authenticate;
use App\Foundation\Http\OpenApi\CompanyContext;
use Illuminate\Routing\Middleware\ThrottleRequests;
use App\Foundation\Http\Middleware\AuthorizeCompany;
use App\Foundation\Http\Middleware\EnsureIdempotencyKey;

class DescribeEveryApiRouteOrListItTest extends FoundationTestCase
{
    protected const array HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    protected const array GATE_STATUSES = [
        Authenticate::class.':sanctum' => [Response::HTTP_UNAUTHORIZED],
        AuthorizeCompany::class => [Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND],
        EnsureIdempotencyKey::class.':required' => [Response::HTTP_CONFLICT, Response::HTTP_UNPROCESSABLE_ENTITY, Response::HTTP_SERVICE_UNAVAILABLE],
        ThrottleRequests::class => [Response::HTTP_TOO_MANY_REQUESTS],
    ];

    protected const array COMPANY_PARAMETER_NOT_YET_DESCRIBED = [
        'POST /api/v1/auth/2fa/enable',
        'POST /api/v1/auth/2fa/confirm',
    ];

    protected const array NOT_YET_DESCRIBED = [
        'GET|HEAD api/v1/audit-logs',
        'GET|HEAD api/v1/audit-logs/export',
        'GET|HEAD api/v1/audit-trail',
        'GET|HEAD api/v1/companies/{companyId}/breach-notices',
        'GET|HEAD api/v1/dsar-requests',
        'GET|HEAD api/v1/dsar-requests/{requestId}',
        'GET|HEAD api/v1/dsar-requests/{requestId}/download',
        'GET|HEAD api/v1/invoices',
        'GET|HEAD api/v1/invoices/{invoiceId}/receipt',
        'GET|HEAD api/v1/me/notification-preferences',
        'GET|HEAD api/v1/me/notifications',
        'GET|HEAD api/v1/plans',
        'GET|HEAD api/v1/privacy/notice',
        'GET|HEAD api/v1/privacy/processing-register',
        'GET|HEAD api/v1/subscription',
        'PATCH api/v1/dsar-requests/{requestId}/cancel',
        'POST api/v1/companies/{companyId}/breach-notices/{breachId}/filing-request',
        'POST api/v1/companies/{companyId}/consents',
        'POST api/v1/dsar-requests',
        'POST api/v1/me/notifications/read',
        'POST api/v1/me/notifications/{notificationId}/read',
        'PUT api/v1/me/notification-preferences',
    ];

    // Edge
    #[Test]
    public function when_a_route_is_listed_as_not_yet_described_then_it_exists_and_is_not_described(): void
    {
        // Given the routes the application registers and the committed API description

        // When the API routes are walked
        $walked = $this->walkApiRoutes();

        // Then every listed route is one of them, and none of them is described
        $this->assertListedRoutesExistUndescribed($walked);
    }

    // Happy
    #[Test]
    public function when_any_api_route_is_registered_then_it_is_described_unless_listed(): void
    {
        // Given the routes the application registers and the committed API description

        // When the API routes are walked
        $walked = $this->walkApiRoutes();

        // Then every one outside the list is described
        $this->assertEveryRouteIsDescribedOrListed($walked);
    }

    #[Test]
    public function when_a_path_is_described_then_a_route_answers_it(): void
    {
        // Given the committed API description

        // When its operations are read
        $operations = $this->describedOperations();

        // Then a registered route answers each one
        $this->assertEveryOperationHasARoute($operations);
    }

    #[Test]
    public function when_the_api_description_is_read_then_it_lets_no_check_through(): void
    {
        // Given the committed API description

        // When every part of it is read
        $parts = $this->partsOf(self::apiDescription(), '');

        // Then the walk reached the deepest schema, and no part of it is a form the check passes unread
        $this->assertLetsNoCheckThrough($parts);
    }

    #[Test]
    public function when_operations_are_described_then_each_has_its_own_name(): void
    {
        // Given the committed API description

        // When the name of each of its operations is read
        $operationIds = $this->operationIdsOf(self::apiDescription());

        // Then every operation is named, by hand, and no two share a name
        $this->assertOperationIdsAreNamedAndUnique($operationIds);
    }

    #[Test]
    public function when_a_path_names_a_parameter_then_its_description_declares_it(): void
    {
        // Given the committed API description

        // When each name in braces in its paths is looked up among its operation's path parameters
        $pathParameters = $this->pathParametersOf(self::apiDescription());

        // Then every one is declared
        $this->assertEveryPathParameterIsDeclared($pathParameters);
    }

    #[Test]
    public function when_a_route_needs_a_signed_in_member_then_its_description_asks_for_the_token(): void
    {
        // Given the routes the application registers and the committed API description

        // When each described operation's route is read for the sign-in it requires
        $tokenNeeds = $this->tokenNeedsOfDescribedOperations();

        // Then the operations that ask for the token are exactly those whose route requires a signed-in member
        $this->assertEveryProtectedRouteAsksForTheToken($tokenNeeds);
    }

    #[Test]
    public function when_a_route_passes_through_a_gate_then_its_description_lists_what_the_gate_can_answer(): void
    {
        // Given the routes the application registers and the committed API description

        // When each described operation's route is read for what its gates can answer
        $gateStatuses = $this->gateStatusesOfDescribedOperations();

        // Then every such status is listed, every gate is met on some operation, and the walk read them all
        $this->assertEveryGateStatusIsListed($gateStatuses);
    }

    #[Test]
    public function when_a_route_takes_only_digits_for_a_parameter_then_its_description_declares_an_integer(): void
    {
        // Given the routes the application registers and the committed API description

        // When each described operation's parameters that its route pins to digits are read for their type
        $digitParameters = $this->digitParametersOfDescribedOperations();

        // Then every one is described as an integer
        $this->assertEveryDigitParameterIsAnInteger($digitParameters);
    }

    #[Test]
    public function when_a_route_needs_a_company_its_path_does_not_name_then_its_description_asks_for_it(): void
    {
        // Given the routes the application registers and the committed API description

        // When each described operation's route is read for whether it takes its company from a header
        $companyNeeds = $this->companyNeedsOfDescribedOperations();

        // Then the operations that ask for the company parameter are exactly those whose route takes it from the header, and the parameter is the shared one
        $this->assertEveryCompanyNeedIsAsked($companyNeeds);
    }

    /**
     * Every route at or under api/ outside the test routes, keyed `METHODS uri`,
     * mapped to whether the description describes each of its methods.
     *
     * @return array<string, bool>
     */
    protected function walkApiRoutes(): array
    {
        return collect($this->app->make(Router::class)->getRoutes()->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri().'/', 'api/') && ! str_starts_with($route->uri(), 'api/_test/'))
            ->mapWithKeys(fn (Route $route) => [implode('|', $route->methods()).' '.$route->uri() => $this->describes($route)])
            ->all();
    }

    protected function describes(Route $route): bool
    {
        $operations = self::apiDescription()['paths']['/'.$route->uri()] ?? [];
        $methods = array_diff($route->methods(), ['HEAD']);

        return $methods !== [] && array_diff(array_map('strtolower', $methods), array_keys($operations)) === [];
    }

    /**
     * @param  array<string, bool>  $walked
     */
    protected function assertListedRoutesExistUndescribed(array $walked): void
    {
        $expected = array_fill_keys(self::NOT_YET_DESCRIBED, false);
        $listed = array_intersect_key($walked, $expected);
        ksort($expected);
        ksort($listed);

        $this->assertSame($expected, $listed);
    }

    /**
     * @param  array<string, bool>  $walked
     */
    protected function assertEveryRouteIsDescribedOrListed(array $walked): void
    {
        $this->assertTrue($walked['GET|HEAD api/health'] ?? false);
        $this->assertFalse($walked['GET|HEAD api/v1/plans'] ?? true);
        $this->assertGreaterThanOrEqual(60, count($walked));
        $this->assertSame([], array_keys(array_filter(
            $walked,
            fn (bool $described, string $route) => ! $described && ! in_array($route, self::NOT_YET_DESCRIBED, true),
            ARRAY_FILTER_USE_BOTH,
        )));
    }

    /**
     * Every operation of the description, written `METHOD /path`.
     *
     * @return list<string>
     */
    protected function describedOperations(): array
    {
        $operations = [];
        foreach (self::apiDescription()['paths'] ?? [] as $path => $pathItem) {
            foreach (array_keys($pathItem) as $method) {
                $operations[] = strtoupper("{$method}").' '.$path;
            }
        }

        return $operations;
    }

    /**
     * @param  list<string>  $operations
     */
    protected function assertEveryOperationHasARoute(array $operations): void
    {
        $routed = collect($this->app->make(Router::class)->getRoutes()->getRoutes())
            ->flatMap(fn (Route $route) => array_map(fn (string $method) => $method.' /'.$route->uri(), $route->methods()))
            ->all();

        $this->assertNotEmpty($operations);
        $this->assertSame([], array_values(array_diff($operations, $routed)));
    }

    /**
     * Every part of the description, read to its leaves, keyed by its JSON path.
     *
     * @param  array<array-key, mixed>  $part
     * @return array<string, mixed>
     */
    protected function partsOf(array $part, string $path): array
    {
        $parts = [];
        foreach ($part as $key => $value) {
            $keyPath = $path.'/'.$key;
            $parts[$keyPath] = $value;
            if (is_array($value)) {
                $parts += $this->partsOf($value, $keyPath);
            }
        }

        return $parts;
    }

    /**
     * byjg/swagger-test passes unread an allOf or anyOf, an object schema naming no
     * field, an additionalProperties that is not a typed map, a status answered by a
     * catch-all default response, and a null against a nullable list that leaves null out.
     *
     * @param  array<string, mixed>  $parts
     */
    protected function assertLetsNoCheckThrough(array $parts): void
    {
        $this->assertArrayHasKey('/components/schemas/HealthReport/properties/subsystems/properties/queue/enum', $parts);
        $this->assertArrayHasKey('/components/schemas/ErrorEnvelope/properties/errors/additionalProperties/items/type', $parts);
        $this->assertSame([], array_keys(array_filter(
            $parts,
            fn (mixed $value, string $path) => $this->letsTheCheckThrough($path, $value),
            ARRAY_FILTER_USE_BOTH,
        )));
    }

    protected function letsTheCheckThrough(string $path, mixed $value): bool
    {
        if (preg_match('~/(allOf|anyOf)$~', $path) === 1 || preg_match('~/responses/default$~', $path) === 1) {
            return true;
        }

        if (str_ends_with($path, '/additionalProperties')) {
            return ! is_array($value) || ! isset($value['type']);
        }

        if (is_array($value) && isset($value['enum']) && in_array('null', (array) ($value['type'] ?? []), true)) {
            return ! in_array(null, (array) $value['enum'], true);
        }

        return is_array($value)
            && in_array('object', (array) ($value['type'] ?? []), true)
            && ! isset($value['properties'])
            && ! isset($value['additionalProperties']);
    }

    /**
     * The operationId of every operation of the description, keyed `METHOD /path`.
     *
     * @param  array<string, mixed>  $apiDescription
     * @return array<string, string|null>
     */
    protected function operationIdsOf(array $apiDescription): array
    {
        $operationIds = [];
        foreach ($apiDescription['paths'] ?? [] as $path => $pathItem) {
            foreach (array_intersect_key($pathItem, array_flip(self::HTTP_METHODS)) as $method => $operation) {
                $operationIds[strtoupper($method).' '.$path] = $operation['operationId'] ?? null;
            }
        }

        return $operationIds;
    }

    /**
     * swagger-php writes a hash where an operationId is missing, and only warns on a repeat.
     *
     * @param  array<string, string|null>  $operationIds
     */
    protected function assertOperationIdsAreNamedAndUnique(array $operationIds): void
    {
        $this->assertGreaterThanOrEqual(45, count($operationIds));
        $this->assertSame([], array_keys($operationIds, null, true));
        $this->assertSame([], array_values(array_filter($operationIds, fn (?string $operationId) => preg_match('/^[0-9a-f]{32}$/', (string) $operationId) === 1)));
        $this->assertSame([], array_values(array_unique(array_diff_assoc($operationIds, array_unique($operationIds)))));
    }

    /**
     * Every name in braces in a described path, keyed `METHOD /path name`, mapped to
     * whether its operation, or its path, declares it as a path parameter.
     *
     * @param  array<string, mixed>  $apiDescription
     * @return array<string, bool>
     */
    protected function pathParametersOf(array $apiDescription): array
    {
        $pathParameters = [];
        foreach ($apiDescription['paths'] ?? [] as $path => $pathItem) {
            preg_match_all('/\{(\w+)\}/', $path, $matches);
            foreach (array_intersect_key($pathItem, array_flip(self::HTTP_METHODS)) as $method => $operation) {
                $declared = array_column(array_filter(
                    [...($pathItem['parameters'] ?? []), ...($operation['parameters'] ?? [])],
                    fn (array $parameter) => ($parameter['in'] ?? null) === 'path',
                ), 'name');
                foreach ($matches[1] as $name) {
                    $pathParameters[strtoupper($method).' '.$path.' '.$name] = in_array($name, $declared, true);
                }
            }
        }

        return $pathParameters;
    }

    /**
     * @param  array<string, bool>  $pathParameters
     */
    protected function assertEveryPathParameterIsDeclared(array $pathParameters): void
    {
        $this->assertArrayHasKey('DELETE /api/v1/me/sessions/{tokenId} tokenId', $pathParameters);
        $this->assertArrayHasKey('GET /api/v1/auth/email/verify/{id}/{hash} id', $pathParameters);
        $this->assertArrayHasKey('GET /api/v1/auth/email/verify/{id}/{hash} hash', $pathParameters);
        $this->assertSame([], array_keys($pathParameters, false, true));
    }

    /**
     * Every described operation, keyed `METHOD /path`, with whether its route requires
     * a signed-in member and whether its description asks for the token.
     *
     * @return array<string, array{requires: bool, asks: bool}>
     */
    protected function tokenNeedsOfDescribedOperations(): array
    {
        $router = $this->app->make(Router::class);
        $tokenNeeds = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $operation = self::apiDescription()['paths']['/'.$route->uri()][strtolower($method)] ?? null;
                if (is_array($operation)) {
                    $tokenNeeds[$method.' /'.$route->uri()] = [
                        'requires' => in_array(Authenticate::class.':sanctum', $router->gatherRouteMiddleware($route), true),
                        'asks' => ($operation['security'] ?? []) === [['sanctum' => []]],
                    ];
                }
            }
        }

        return $tokenNeeds;
    }

    /**
     * byjg never reads an operation's security, so nothing else checks it.
     *
     * @param  array<string, array{requires: bool, asks: bool}>  $tokenNeeds
     */
    protected function assertEveryProtectedRouteAsksForTheToken(array $tokenNeeds): void
    {
        $this->assertSame(['requires' => true, 'asks' => true], $tokenNeeds['GET /api/v1/me'] ?? null);
        $this->assertSame(['requires' => false, 'asks' => false], $tokenNeeds['POST /api/v1/auth/login'] ?? null);
        $this->assertSame([], array_keys(array_filter($tokenNeeds, fn (array $tokenNeed) => $tokenNeed['requires'] !== $tokenNeed['asks'])));
        $this->assertGreaterThanOrEqual(36, count(array_filter($tokenNeeds, fn (array $tokenNeed) => $tokenNeed['asks'])));
        $this->assertArrayNotHasKey('security', self::apiDescription());
        $this->assertSame(['http', 'bearer'], [
            self::apiDescription()['components']['securitySchemes']['sanctum']['type'] ?? null,
            self::apiDescription()['components']['securitySchemes']['sanctum']['scheme'] ?? null,
        ]);
    }

    /**
     * Every described operation, keyed `METHOD /path`, with the statuses its route's gates
     * can answer and 500, the ones its description leaves out, and the gates no operation meets.
     *
     * @return array{required: array<string, list<int>>, missing: array<string, list<int>>, unmet: list<string>}
     */
    protected function gateStatusesOfDescribedOperations(): array
    {
        $router = $this->app->make(Router::class);
        $gateStatuses = ['required' => [], 'missing' => [], 'unmet' => array_keys(self::GATE_STATUSES)];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $gates = array_values(array_filter(array_keys(self::GATE_STATUSES), fn (string $gate) => $this->passesThrough($router->gatherRouteMiddleware($route), $gate)));
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $operation = self::apiDescription()['paths']['/'.$route->uri()][strtolower($method)] ?? null;
                if (! is_array($operation)) {
                    continue;
                }
                $required = array_values(array_unique([Response::HTTP_INTERNAL_SERVER_ERROR, ...array_merge(...array_map(fn (string $gate) => self::GATE_STATUSES[$gate], $gates))]));
                sort($required);
                $missing = array_values(array_diff($required, array_map('intval', array_keys($operation['responses'] ?? []))));
                $gateStatuses['required'][$method.' /'.$route->uri()] = $required;
                $gateStatuses['missing'] += $missing === [] ? [] : [$method.' /'.$route->uri() => $missing];
                $gateStatuses['unmet'] = array_values(array_diff($gateStatuses['unmet'], $gates));
            }
        }

        return $gateStatuses;
    }

    /**
     * @param  array<mixed>  $middleware
     */
    protected function passesThrough(array $middleware, string $gate): bool
    {
        return collect($middleware)->contains(fn (mixed $name) => is_string($name) && ($name === $gate || str_starts_with($name, $gate.':')));
    }

    /**
     * byjg never reads a route's middleware, so nothing else checks the statuses its gates answer.
     *
     * @param  array{required: array<string, list<int>>, missing: array<string, list<int>>, unmet: list<string>}  $gateStatuses
     */
    protected function assertEveryGateStatusIsListed(array $gateStatuses): void
    {
        $this->assertSame([], $gateStatuses['unmet']);
        $this->assertSame([], $gateStatuses['missing']);
        $this->assertSame([
            'GET /api/v1/companies/{companyId}' => [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND, Response::HTTP_INTERNAL_SERVER_ERROR],
            'POST /api/v1/companies' => [Response::HTTP_UNAUTHORIZED, Response::HTTP_CONFLICT, Response::HTTP_UNPROCESSABLE_ENTITY, Response::HTTP_INTERNAL_SERVER_ERROR, Response::HTTP_SERVICE_UNAVAILABLE],
            'POST /api/v1/auth/login' => [Response::HTTP_TOO_MANY_REQUESTS, Response::HTTP_INTERNAL_SERVER_ERROR],
        ], [
            'GET /api/v1/companies/{companyId}' => $gateStatuses['required']['GET /api/v1/companies/{companyId}'] ?? null,
            'POST /api/v1/companies' => $gateStatuses['required']['POST /api/v1/companies'] ?? null,
            'POST /api/v1/auth/login' => $gateStatuses['required']['POST /api/v1/auth/login'] ?? null,
        ]);
        $this->assertGreaterThanOrEqual(45, count($gateStatuses['required']));
    }

    /**
     * Every parameter a described operation's route pins to digits (`whereNumber`), keyed
     * `METHOD /path name`, mapped to the type its description gives it.
     *
     * @return array<string, mixed>
     */
    protected function digitParametersOfDescribedOperations(): array
    {
        $digitParameters = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $pathItem = self::apiDescription()['paths']['/'.$route->uri()] ?? [];
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $operation = $pathItem[strtolower($method)] ?? null;
                if (! is_array($operation)) {
                    continue;
                }
                $parameters = [...($pathItem['parameters'] ?? []), ...($operation['parameters'] ?? [])];
                foreach (array_keys($route->wheres, '[0-9]+', true) as $name) {
                    $digitParameters[$method.' /'.$route->uri().' '.$name] = collect($parameters)->firstWhere('name', $name)['schema']['type'] ?? null;
                }
            }
        }

        return $digitParameters;
    }

    /**
     * byjg never reads a path parameter, so nothing else checks its type.
     *
     * @param  array<string, mixed>  $digitParameters
     */
    protected function assertEveryDigitParameterIsAnInteger(array $digitParameters): void
    {
        $this->assertArrayHasKey('DELETE /api/v1/me/sessions/{tokenId} tokenId', $digitParameters);
        $this->assertSame([], array_keys(array_filter($digitParameters, fn (mixed $type) => $type !== 'integer')));
    }

    /**
     * Every described operation, keyed `METHOD /path`, with whether its route takes its company
     * from the header (the company gate, no `{companyId}` in the path) and whether its description
     * asks for the shared company parameter.
     *
     * @return array<string, array{requires: bool, asks: bool}>
     */
    protected function companyNeedsOfDescribedOperations(): array
    {
        $router = $this->app->make(Router::class);
        $companyNeeds = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $operation = self::apiDescription()['paths']['/'.$route->uri()][strtolower($method)] ?? null;
                if (is_array($operation)) {
                    $companyNeeds[$method.' /'.$route->uri()] = [
                        'requires' => $this->passesThrough($router->gatherRouteMiddleware($route), AuthorizeCompany::class)
                            && ! in_array('companyId', $route->parameterNames(), true),
                        'asks' => in_array(['$ref' => CompanyContext::REF], $operation['parameters'] ?? [], true),
                    ];
                }
            }
        }

        return $companyNeeds;
    }

    /**
     * byjg never reads an operation's parameters, so nothing else checks them.
     *
     * @param  array<string, array{requires: bool, asks: bool}>  $companyNeeds
     */
    protected function assertEveryCompanyNeedIsAsked(array $companyNeeds): void
    {
        $this->assertSame([
            'GET /api/v1/roles' => ['requires' => true, 'asks' => true],
            'GET /api/v1/companies/{companyId}' => ['requires' => false, 'asks' => false],
        ], [
            'GET /api/v1/roles' => $companyNeeds['GET /api/v1/roles'] ?? null,
            'GET /api/v1/companies/{companyId}' => $companyNeeds['GET /api/v1/companies/{companyId}'] ?? null,
        ]);
        $this->assertSame(
            array_fill_keys(self::COMPANY_PARAMETER_NOT_YET_DESCRIBED, ['requires' => true, 'asks' => false]),
            array_intersect_key($companyNeeds, array_flip(self::COMPANY_PARAMETER_NOT_YET_DESCRIBED)),
        );
        $this->assertSame([], array_keys(array_filter(
            $companyNeeds,
            fn (array $companyNeed, string $operation) => $companyNeed['requires'] !== $companyNeed['asks'] && ! in_array($operation, self::COMPANY_PARAMETER_NOT_YET_DESCRIBED, true),
            ARRAY_FILTER_USE_BOTH,
        )));
        $this->assertGreaterThanOrEqual(8, count(array_filter($companyNeeds, fn (array $companyNeed) => $companyNeed['asks'])));
        $this->assertSame(['header', 'X-Company-Context', true], [
            self::apiDescription()['components']['parameters']['CompanyContext']['in'] ?? null,
            self::apiDescription()['components']['parameters']['CompanyContext']['name'] ?? null,
            self::apiDescription()['components']['parameters']['CompanyContext']['required'] ?? null,
        ]);
    }
}
