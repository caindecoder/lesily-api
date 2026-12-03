<?php

namespace Tests\Unit\Conventions;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Conventions\PHPStan\TestBandRule;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @extends RuleTestCase<TestBandRule>
 */
class TestsSitInTheBandTheirResponseShowsTest extends RuleTestCase
{
    // Sad
    #[Test]
    #[DataProvider('refusalsOutsideSad')]
    public function when_a_refused_response_sits_outside_sad_then_it_is_flagged(string $fixture, int $line, string $method, string $band, string $assert): void
    {
        // Given a test whose When's response is refused, under a band other than Sad
        // When the rule analyses it
        // Then the test is reported at its line
        $this->assertFlags($fixture, [$line => $this->refusedOutsideSad($method, $band, $assert)]);
    }

    #[Test]
    public function when_a_sad_test_is_only_served_then_it_is_flagged(): void
    {
        // Given a test under Sad whose When's response is served and never refused
        // When the rule analyses it
        // Then the test is reported at its line
        $this->assertFlags('ServedOnlyUnderSad.php', [
            11 => $this->servedUnderSad('when_rows_are_listed_then_they_are_listed', 'assertOk'),
        ]);
    }

    // Edge
    #[Test]
    #[DataProvider('refusalsOffTheWhensResponse')]
    public function when_a_refusal_is_not_on_the_whens_response_then_nothing_is_flagged(string $fixture): void
    {
        // Given a test under Happy whose refusal is checked on something other than the When's response
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses($fixture);
    }

    #[Test]
    public function when_a_helper_off_the_list_checks_a_served_response_then_nothing_is_flagged(): void
    {
        // Given a test under Happy whose response goes to a helper named "Rejected" that checks a served response
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('HelperOffTheListUnderHappy.php');
    }

    #[Test]
    public function when_a_sad_test_is_both_served_and_refused_then_nothing_is_flagged(): void
    {
        // Given a test under Sad whose response is checked both served and refused
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('ServedAndRefusedUnderSad.php');
    }

    #[Test]
    public function when_an_abstract_base_holds_a_refusal_under_happy_then_nothing_is_flagged(): void
    {
        // Given an abstract class whose test under Happy has a refused response
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('AbstractBaseWithRefusal.php');
    }

    // Happy
    #[Test]
    public function when_every_test_sits_in_the_band_its_response_shows_then_nothing_is_flagged(): void
    {
        // Given a class with a refused test under Sad, a served one under Edge and one under Happy
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('InTheirBands.php');
    }

    public static function refusalsOutsideSad(): array
    {
        return [
            'a not-found under Edge' => ['RefusalUnderEdge.php', 11, 'when_a_missing_row_is_read_then_not_found', 'Edge', 'assertNotFound'],
            'a forbidden under Happy' => ['ForbiddenUnderHappy.php', 11, 'when_a_stranger_reads_a_row_then_forbidden', 'Happy', 'assertForbidden'],
            'a shared refusal helper under Happy' => ['HelperRefusalUnderHappy.php', 13, 'when_a_duplicate_row_is_sent_then_refused', 'Happy', 'assertRefusedWith'],
            'a combined When / Then comment' => ['CombinedWhenThen.php', 11, 'when_a_stale_row_is_saved_then_conflict', 'Happy', 'assertConflict'],
        ];
    }

    protected function assertFlags(string $fixture, array $expected): void
    {
        $this->analyse(
            [$this->fixturePath($fixture)],
            array_map(fn (int $line, string $message): array => [$message, $line], array_keys($expected), $expected),
        );
    }

    protected function fixturePath(string $fixture): string
    {
        return __DIR__.'/Fixtures/TestBand/'.$fixture;
    }

    protected function refusedOutsideSad(string $method, string $band, string $assert): string
    {
        return "`{$method}()` sits under `// {$band}` but its response is refused (`{$assert}`); a refusal is Sad (coding-conventions §2.2 Rule 1).";
    }

    protected function servedUnderSad(string $method, string $assert): string
    {
        return "`{$method}()` sits under `// Sad` but its response is served (`{$assert}`) and never refused; a served response is Edge or Happy (coding-conventions §2.2 Rule 1).";
    }

    public static function refusalsOffTheWhensResponse(): array
    {
        return [
            'a later request refused inline' => ['LaterRequestRefused.php'],
            'a second response refused' => ['SecondResponseRefused.php'],
            'a refusal in the Given' => ['RefusalInTheGiven.php'],
            'a When that assigns nothing' => ['WhenAssignsNothing.php'],
        ];
    }

    protected function assertPasses(string ...$fixtures): void
    {
        $this->analyse(array_map($this->fixturePath(...), $fixtures), []);
    }

    protected function getRule(): Rule
    {
        return new TestBandRule;
    }
}
