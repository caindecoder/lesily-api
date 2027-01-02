<?php

namespace Tests;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Sleep;
use ByJG\ApiTools\Base\Schema;
use App\Companies\Entities\Company;
use App\Consent\Aggregates\Consent;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Database\Seeders\CountriesSeeder;
use Illuminate\Support\Facades\Context;
use ByJG\ApiTools\Exception\BaseException;
use Database\Seeders\RolesPermissionsSeeder;
use ByJG\ApiTools\OpenApi\OpenApiResponseBody;
use Illuminate\Validation\ValidationException;
use App\Foundation\Http\Responses\ApiErrorCode;
use App\Foundation\RolesPermissions\Entities\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Consent\UseCases\Commands\RecordConsentCommand;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * @var array<string, mixed>|null
     */
    protected static ?array $apiDescription = null;

    protected static ?Schema $schema = null;

    /**
     * @var list<TestResponse>
     */
    protected array $testResponses = [];

    /**
     * Every test runs with the supported countries a company is created in and
     * follows (slice-country-settings CS5); a test needing none removes them.
     * Sleep is faked, so a time box never really waits; a wait is read with
     * Sleep::assert*.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        CountriesSeeder::fromDefaultPath()->run();
    }

    /**
     * Every request a test makes starts with an empty Context, as each does in
     * its own PHP process; nothing one request noted reaches the next.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null): TestResponse
    {
        Context::flush();

        return $this->testResponses[] = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    /**
     * Every response a test received is checked against the committed API
     * description once the test has run (conventions plan section 2.32).
     */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        while ($this->testResponses !== []) {
            $this->assertMatchesTheApiDescription(array_shift($this->testResponses));
        }
    }

    protected function assertMatchesTheApiDescription(TestResponse $response): void
    {
        $request = $response->baseRequest;
        $path = $this->describedPathOf($response);
        if (! $request instanceof Request || $path === null) {
            return;
        }

        $method = $request->getMethod();
        if (! isset(self::apiDescription()['paths'][$path][strtolower($method)]['responses'][$response->getStatusCode()])) {
            $this->fail(sprintf(
                '%s %s answered %d in a way the API description does not allow: its operation lists no such status',
                $method,
                $path,
                $response->getStatusCode(),
            ));
        }

        [$body, $contentType] = $this->bodyAndMediaTypeOf($response);

        try {
            $responseBody = self::schema()->getResponseParameters($path, $method, $response->getStatusCode());
            $this->assertInstanceOf(OpenApiResponseBody::class, $responseBody);
            $responseBody->match($body, $contentType);
        } catch (BaseException $baseException) {
            $this->fail(sprintf(
                '%s %s answered %d in a way the API description does not allow: %s',
                $method,
                $path,
                $response->getStatusCode(),
                $baseException->getMessage(),
            ));
        }

        $this->addToAssertionCount(1);
    }

    /**
     * A JSON answer read as JSON, any other as its text, each with its media type;
     * nothing for an empty answer.
     *
     * @return array{0: array<mixed>|string|null, 1: ?string}
     */
    protected function bodyAndMediaTypeOf(TestResponse $response): array
    {
        $content = $response->getContent();
        $this->assertIsString($content);
        if ($content === '') {
            return [null, null];
        }

        $contentType = $response->headers->get('Content-Type');
        $this->assertIsString($contentType);
        if ($contentType !== 'application/json') {
            return [$content, $contentType];
        }

        $body = $response->json();
        $this->assertIsArray($body);

        return [$body, $contentType];
    }

    protected function isDescribed(TestResponse $response): bool
    {
        return $this->describedPathOf($response) !== null;
    }

    /**
     * The route template the response answered, when the API description
     * describes that route and method; null otherwise.
     */
    protected function describedPathOf(TestResponse $response): ?string
    {
        $request = $response->baseRequest;
        if (! $request instanceof Request || ! $request->route() instanceof Route) {
            return null;
        }

        $path = '/'.$request->route()->uri();

        return isset(self::apiDescription()['paths'][$path][strtolower($request->getMethod())]) ? $path : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function apiDescription(): array
    {
        return self::$apiDescription ??= File::json(base_path('storage/api-docs/api-docs.json'), JSON_THROW_ON_ERROR);
    }

    protected static function schema(): Schema
    {
        return self::$schema ??= Schema::fromArray(self::apiDescription());
    }

    /**
     * Infection mutant processes carry INFECTION=1 (never Infection's initial run)
     * and reuse whatever schema their database already holds: an incremental
     * migrate builds an empty token database once and is a no-op after that.
     * Every other runner migrates fresh per process. Rule: conventions plan
     * section 2.1 (database test-trait placement).
     */
    protected function migrateDatabases(): void
    {
        if (getenv('INFECTION') === false) {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());

            return;
        }

        $this->artisan('migrate');
    }

    /**
     * Seed the UC-1-136 RBAC catalog. Every event-sourced company genesis enrolls
     * its owner against the seeded 'owner' role (CompanyProjector), so any test
     * arranging a company through the aggregate needs the catalog in place —
     * production runs the seeder at deploy. Idempotent (firstOrCreate).
     */
    protected function seedRbacCatalog(): void
    {
        RolesPermissionsSeeder::fromDefaultPaths()->run();
    }

    protected function seededRole(string $code): Role
    {
        return Role::query()->where('code', $code)->sole();
    }

    /**
     * $user's consent to the live policy versions in $company, recorded the
     * event-sourced way from one IP.
     */
    protected function aConsentRecordedBy(User $user, Company $company): void
    {
        Consent::retrieve(Str::uuid7()->toString())
            ->record(RecordConsentCommand::from([
                'user' => $user,
                'company' => $company,
                'policyVersions' => config('lesily.policies'),
                'ip' => '198.51.100.4',
            ]))
            ->persist();
    }

    protected function withSpacesAround(string $text): string
    {
        return '  '.$text.'  ';
    }

    /**
     * The company-scope claim was rejected by AuthorizeCompany — 403 envelope
     * with COMPANY_ACCESS_DENIED per api-1-infrastructure §4.2.
     */
    protected function assertCompanyAccessDenied(TestResponse $response): void
    {
        $response->assertForbidden();
        $response->assertJsonPath('error_code', 'COMPANY_ACCESS_DENIED');
        $response->assertJsonPath('message', 'You do not have access to this company.');
        $response->assertJsonPath('errors', []);
        $response->assertJsonStructure(['status', 'message', 'error_code', 'errors', 'correlation_id']);
    }

    protected function assertRoleInsufficient(TestResponse $response, string $permission): void
    {
        $response->assertForbidden();
        $response->assertJsonPath('error_code', 'ROLE_INSUFFICIENT');
        $response->assertJsonPath('message', 'You do not have permission to perform this action.');
        $response->assertJsonPath('required_permission', $permission);
        $response->assertJsonStructure(['status', 'message', 'error_code', 'errors', 'correlation_id']);
    }

    /**
     * The request was refused with the §S21 envelope for $apiErrorCode — the caller
     * states the status (a Response::HTTP_* constant), never the enum the
     * code under test renders from (§2.2 Rule 11). Shared by every module base.
     */
    protected function assertRefusedWith(TestResponse $response, int $expectedStatus, ApiErrorCode $apiErrorCode): void
    {
        $response->assertStatus($expectedStatus);
        $response->assertJsonPath('error_code', $apiErrorCode->value);
    }

    /**
     * The input was refused as invalid on $invalidField — 422 VALIDATION_FAILED
     * whose field-level errors contain $expectedMessage (§2.2 Rule 10).
     */
    protected function assertValidationRejected(TestResponse $response, string $invalidField, string $expectedMessage): void
    {
        $response->assertUnprocessable();
        $response->assertJsonPath('error_code', 'VALIDATION_FAILED');
        $response->assertJsonValidationErrors([$invalidField => $expectedMessage]);
    }

    protected function assertFieldRefused(ValidationException $validationException, string $field, string $message): void
    {
        $this->assertContains($message, $validationException->errors()[$field] ?? []);
    }

    protected function assertUnauthenticated(TestResponse $response): void
    {
        $response->assertUnauthorized();
        $response->assertJsonPath('error_code', 'UNAUTHENTICATED');
        $response->assertJsonPath('message', 'Unauthenticated.');
        $response->assertJsonPath('errors', []);
        $response->assertJsonStructure(['status', 'message', 'error_code', 'errors', 'correlation_id']);
        $response->assertJsonMissingPath('data');
    }

    protected function assertResourceNotFound(TestResponse $response): void
    {
        $response->assertNotFound();
        $response->assertJsonPath('error_code', 'RESOURCE_NOT_FOUND');
        $response->assertJsonPath('message', 'The requested resource was not found.');
        $response->assertJsonStructure(['status', 'message', 'error_code', 'errors', 'correlation_id']);
    }

    /**
     * The action failed closed — 500 INTERNAL_ERROR and no data in the body.
     */
    protected function assertFailedClosed(TestResponse $response): void
    {
        $response->assertInternalServerError();
        $response->assertJsonPath('error_code', 'INTERNAL_ERROR');
        $response->assertJsonMissingPath('data');
    }

    protected function assertThrottled(TestResponse $response): void
    {
        $response->assertTooManyRequests();
        $response->assertJsonPath('error_code', 'RATE_LIMIT_EXCEEDED');
        $retryAfter = $response->json('retry_after');
        $this->assertIsInt($retryAfter);
        $this->assertGreaterThan(0, $retryAfter, 'A throttled response must carry retry guidance.');
        $this->assertEqualsWithDelta(now()->getTimestamp() + $retryAfter, (int) $response->headers->get('X-RateLimit-Reset'), 5, 'X-RateLimit-Reset must be the epoch when the window resets.');
    }

    protected function assertNothingListed(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertJsonPath('data', []);
        $response->assertJsonPath('meta.pagination.total', 0);
    }
}
