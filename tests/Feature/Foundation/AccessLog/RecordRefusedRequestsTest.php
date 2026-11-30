<?php

namespace Tests\Feature\Foundation\AccessLog;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Http\Response;
use App\Companies\Entities\Company;
use Tests\Concerns\FreeTierCompany;
use PHPUnit\Framework\Attributes\Test;
use App\Foundation\Billing\Enums\BillingPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Foundation\AccessLog\Enums\AccessEvent;
use App\Foundation\Http\Responses\ApiErrorCode;
use Tests\Feature\Foundation\FoundationTestCase;
use App\Foundation\AccessLog\Entities\AccessLogEntry;
use App\Foundation\AccessLog\Enums\AccessEventReason;

class RecordRefusedRequestsTest extends FoundationTestCase
{
    use FreeTierCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
    }

    // Sad
    #[Test]
    public function when_the_refusal_cannot_be_logged_then_it_still_answers_and_the_failure_is_reported(): void
    {
        // Given Contoso on the Free plan and the access log refusing writes
        $this->putOnPlan($this->company, BillingPlan::Free);
        $this->failAccessLogWrites();
        $loggedArrayObject = $this->collectLogRecords();

        // When the member asks for a feature the company's plan lacks
        $response = $this->attemptGatedAction('two-gate/pro-feature', $this->member, $this->company);

        // Then the refusal still answers, nothing is stored, and the lost row is reported
        $response->assertForbidden();
        $this->assertDatabaseCount('access_log', 0);
        $this->assertWriteFailureReported($loggedArrayObject, [
            'event' => 'forbidden',
            'reason' => null,
            'user_id' => $this->member->getKey(),
            'company_id' => $this->company->getKey(),
        ]);
    }

    #[Test]
    public function when_a_use_case_noted_the_outcome_then_no_refusal_is_logged_beside_it(): void
    {
        // Given a registered user
        $user = User::factory()->withEmail('alice@contoso.lk')->withPassword('Str0ng-Pass!')->create();

        // When they sign in with the wrong password
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'alice@contoso.lk', 'password' => 'not-my-password']);

        // Then the refusal is the sign-in's own row, and no other
        $response->assertUnauthorized();
        $this->assertAccessLogged(AccessEvent::LoginFailed, AccessEventReason::WrongPassword, $user);
    }

    #[Test]
    public function when_access_to_the_company_is_denied_then_the_refusal_is_a_platform_row(): void
    {
        // Given a company Contoso's employee does not belong to
        $otherCompany = Company::factory()->onPlan(BillingPlan::Free)->create();

        // When the member asks for it
        $response = $this->attemptGatedAction('company-context-probe', $this->member, $otherCompany);

        // Then it is refused, and the row names the member but no company
        $response->assertForbidden();
        $accessLogEntry = $this->assertRefusalLogged(AccessEvent::Forbidden, $this->member, null);
        $this->assertAnsweredAs($accessLogEntry, Response::HTTP_FORBIDDEN, ApiErrorCode::CompanyAccessDenied);
    }

    #[Test]
    public function when_the_company_is_unknown_then_the_refusal_is_a_platform_row(): void
    {
        // Given Contoso's employee is signed in
        Sanctum::actingAs($this->member);

        // When the member asks for it
        $response = $this->getJson('/api/_test/company-context-probe', ['X-Company-Context' => (string) Str::uuid7()]);

        // Then it is refused, and the row names the member but no company
        $response->assertNotFound();
        $this->assertRefusalLogged(AccessEvent::NotFound, $this->member, null);
    }

    #[Test]
    public function when_a_record_is_hidden_inside_the_company_then_the_refusal_names_the_company(): void
    {
        // Given (Contoso's employee)

        // When the member asks for a record the company keeps out of sight
        $response = $this->attemptGatedAction('company-hidden-record-probe', $this->member, $this->company);

        // Then it is refused, and the row names the member and the company
        $response->assertNotFound();
        $this->assertRefusalLogged(AccessEvent::NotFound, $this->member, $this->company);
    }

    #[Test]
    public function when_a_request_carries_no_valid_token_then_an_unauthenticated_refusal_is_logged(): void
    {
        // Given the clock stands still
        $this->freezeTime();

        // When a request reaches an authenticated route without a token
        $response = $this->getJson('/api/_test/authenticated-probe');

        // Then it is refused, and one unauthenticated row records the request
        $response->assertUnauthorized();
        $accessLogEntry = $this->assertRefusalLogged(AccessEvent::Unauthenticated, null, null);
        $this->assertAnsweredAs($accessLogEntry, Response::HTTP_UNAUTHORIZED, ApiErrorCode::Unauthenticated);
        $this->assertLoggedRequest($response, $accessLogEntry, 'GET api/_test/authenticated-probe');
        $this->assertSeenOnceAsAPlatformRow($accessLogEntry);
    }

    #[Test]
    public function when_a_member_lacks_the_feature_then_a_forbidden_refusal_names_the_member_and_the_company(): void
    {
        // Given Contoso's employee, Contoso on the Free plan
        $this->putOnPlan($this->company, BillingPlan::Free);

        // When the member asks for a Pro feature in that company
        $response = $this->attemptGatedAction('two-gate/pro-feature', $this->member, $this->company);

        // Then it is refused, and the row names the member and the company
        $response->assertForbidden();
        $accessLogEntry = $this->assertRefusalLogged(AccessEvent::Forbidden, $this->member, $this->company);
        $this->assertAnsweredAs($accessLogEntry, Response::HTTP_FORBIDDEN, ApiErrorCode::FeatureNotAvailable);
    }

    #[Test]
    public function when_a_route_finds_nothing_then_a_not_found_refusal_is_logged(): void
    {
        // Given (an anonymous client)

        // When it asks a route for a record that does not exist
        $response = $this->getJson('/api/_test/error-http-not-found');

        // Then it is refused, and one not-found row records it
        $response->assertNotFound();
        $accessLogEntry = $this->assertRefusalLogged(AccessEvent::NotFound, null, null);
        $this->assertAnsweredAs($accessLogEntry, Response::HTTP_NOT_FOUND, ApiErrorCode::ResourceNotFound);
    }

    #[Test]
    public function when_the_rate_limit_is_hit_then_a_rate_limited_refusal_is_logged(): void
    {
        // Given the one request a minute this route allows has been used
        $allowedId = $this->getJson('/api/_test/rate-limit-general-probe')->headers->get('Correlation-Id');

        // When another request follows
        $response = $this->getJson('/api/_test/rate-limit-general-probe');

        // Then it is refused, and one rate-limited row records it under its own request id
        $response->assertTooManyRequests();
        $accessLogEntry = $this->assertRefusalLogged(AccessEvent::RateLimited, null, null);
        $this->assertAnsweredAs($accessLogEntry, Response::HTTP_TOO_MANY_REQUESTS, ApiErrorCode::RateLimitExceeded);
        $this->assertLoggedRequest($response, $accessLogEntry, 'GET api/_test/rate-limit-general-probe');
        $this->assertIsString($allowedId);
        $this->assertNotSame($allowedId, $accessLogEntry->request_id);
    }

    // Edge
    #[Test]
    #[DataProvider('provideAnswersThatAreNotRefusals')]
    public function when_the_request_is_not_refused_then_nothing_is_logged(string $route, int $answeredWith): void
    {
        // Given errors render as production renders them
        config(['app.debug' => false]);

        // When a request is answered with something other than a refusal
        $response = $this->getJson("/api/_test/{$route}");

        // Then no access-log row is written
        $response->assertStatus($answeredWith);
        $this->assertDatabaseCount('access_log', 0);
    }

    protected function assertRefusalLogged(AccessEvent $accessEvent, ?User $actor, ?Company $company): AccessLogEntry
    {
        $accessLogEntry = AccessLogEntry::query()->sole();

        $this->assertSame($accessEvent, $accessLogEntry->event);
        $this->assertNull($accessLogEntry->reason);
        $this->assertSame($actor?->getKey(), $accessLogEntry->user_id);
        $this->assertSame($company?->getKey(), $accessLogEntry->company_id);

        return $accessLogEntry;
    }

    /** @return array<string, array{string, int}> */
    public static function provideAnswersThatAreNotRefusals(): array
    {
        return [
            'served' => ['correlation-probe', Response::HTTP_OK],
            'rejected as invalid' => ['error-validation', Response::HTTP_UNPROCESSABLE_ENTITY],
            'failed on the server' => ['error-internal', Response::HTTP_INTERNAL_SERVER_ERROR],
        ];
    }
}
