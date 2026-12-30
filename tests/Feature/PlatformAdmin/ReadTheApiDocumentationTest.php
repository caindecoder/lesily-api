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
}
