<?php

namespace Tests\Feature\PlatformAdmin;

use App\Models\User;
use Tests\Concerns\FreeTierCompany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

class ReadTheApiDocumentationTest extends PlatformAdminTestCase
{
    use FreeTierCompany;

    protected const string DOCS_PAGE = '/api-docs';

    protected const string DOCS_SPEC = '/api-docs/spec';

    protected const string DOCS_ASSET = '/api-docs/spec/asset/swagger-ui.css';

    protected const string DOCS_CALLBACK = '/api-docs/oauth2-callback';

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeFreeTierCompany();
        config(['app.debug' => false]);
    }

    // Sad
    #[Test, DataProvider('provideDocsAddresses')]
    public function when_a_visitor_who_is_not_signed_in_asks_for_the_api_documentation_then_they_are_sent_to_the_sign_in_page(string $address): void
    {
        // Given nobody is signed in

        // When they ask for the API documentation at this address
        $response = $this->openTheApiDocumentationAs(null, $address);

        // Then they are sent to the console's sign-in page, still signed out
        $this->assertSentToSignIn($response);
    }

    #[Test, DataProvider('provideDocsAddresses')]
    public function when_a_signed_in_person_not_on_the_staff_list_asks_for_the_api_documentation_then_nothing_is_found_and_the_refusal_is_recorded(string $address): void
    {
        // Given Contoso's owner is signed in, and the staff list names a staff member, not them
        $this->aPlatformAdmin();

        // When the owner asks for the API documentation at this address
        $response = $this->openTheApiDocumentationAs($this->owner, $address);

        // Then nothing is found, and one refusal is recorded for them with no company
        $this->assertConsoleNotRevealed($response);
        $this->assertOneRefusalCounting($this->owner, 1);
    }

    #[Test, DataProvider('provideDocsAddresses')]
    public function when_staff_without_two_step_ask_for_the_api_documentation_then_they_are_sent_to_set_it_up(string $address): void
    {
        // Given a staff member signed in who has not set up two-step sign-in
        $platformAdmin = $this->aPlatformAdmin();

        // When they ask for the API documentation at this address
        $response = $this->openTheApiDocumentationAs($platformAdmin, $address);

        // Then they are sent to the two-step set-up page, still signed in
        $this->assertSentToSetUp($response, $platformAdmin);
    }

    #[Test, DataProvider('provideApiHostAddresses')]
    public function when_the_api_documentation_is_asked_for_on_the_api_host_then_nothing_is_found(string $address): void
    {
        // Given the API's own host, not the console's

        // When the API documentation is asked for there, at its address or at an old one
        $response = $this->askTheApiHostFor($address);

        // Then the API answers that nothing is found
        $this->assertResourceNotFound($response);
    }

    // Edge
    #[Test]
    public function when_staff_read_the_api_description_then_it_names_no_company_or_person(): void
    {
        // Given a staff member with two-step sign-in, and Contoso with its people beside them
        $platformAdmin = $this->aPlatformAdminWithTwoStep();

        // When they ask for the API description
        $response = $this->openTheApiDocumentationAs($platformAdmin, self::DOCS_SPEC);

        // Then it is served, and it names neither Contoso nor any of its people
        $this->assertNamesNoCompany($response);
    }

    // Happy
    #[Test]
    public function when_staff_open_the_api_documentation_then_they_see_the_api_described(): void
    {
        // Given a staff member with two-step sign-in
        $platformAdmin = $this->aPlatformAdminWithTwoStep();

        // When they open the API documentation page
        $response = $this->openTheApiDocumentationAs($platformAdmin, self::DOCS_PAGE);

        // Then they see the page for the Lesily API, reading its description from the console
        $this->assertDocsPageShown($response);
    }

    #[Test]
    public function when_staff_ask_for_the_api_description_then_they_get_the_openapi_3_1_description_of_health(): void
    {
        // Given a staff member with two-step sign-in
        $platformAdmin = $this->aPlatformAdminWithTwoStep();

        // When they ask for the API description
        $response = $this->openTheApiDocumentationAs($platformAdmin, self::DOCS_SPEC);

        // Then they get the OpenAPI 3.1 description, the health check among it
        $this->assertHealthDescribed($response);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideDocsAddresses(): array
    {
        return [
            'the page' => [self::DOCS_PAGE],
            'the description' => [self::DOCS_SPEC],
            'an asset of the page' => [self::DOCS_ASSET],
            'the sign-in callback' => [self::DOCS_CALLBACK],
        ];
    }

    protected function openTheApiDocumentationAs(?User $user, string $address): TestResponse
    {
        if ($user !== null) {
            $this->actingAs($user);
        }

        return $this->get($this->consoleUrl($address));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideApiHostAddresses(): array
    {
        return [
            'the page' => [self::DOCS_PAGE],
            'the description' => [self::DOCS_SPEC],
            'the old page' => ['/api/documentation'],
            'the old description' => ['/docs'],
        ];
    }

    protected function askTheApiHostFor(string $address): TestResponse
    {
        return $this->get(config('app.url').$address);
    }

    protected function assertNamesNoCompany(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertDontSee($this->company->name);
        $response->assertDontSee($this->owner->email);
        $response->assertDontSee($this->company->getKey());
    }

    protected function assertDocsPageShown(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertSee('Lesily HRMS API');
        $response->assertSee($this->consoleUrl(self::DOCS_SPEC));
    }

    protected function assertHealthDescribed(TestResponse $response): void
    {
        $response->assertOk();
        $response->assertJsonPath('openapi', '3.1.0');
        $response->assertJsonPath('paths./api/health.get.operationId', 'getHealth');
    }
}
