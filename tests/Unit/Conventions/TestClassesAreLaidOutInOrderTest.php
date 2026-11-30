<?php

namespace Tests\Unit\Conventions;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;
use Conventions\PHPStan\TestClassLayoutRule;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Conv-plan §2.2 Rule 13: setUp, then the tests under their band headings, then the helpers in step-down order.
 *
 * @extends RuleTestCase<TestClassLayoutRule>
 */
class TestClassesAreLaidOutInOrderTest extends RuleTestCase
{
    // Sad
    #[Test]
    public function when_a_helper_sits_between_tests_then_it_is_flagged(): void
    {
        // Given a class whose assert helper sits between its Sad and its Happy test
        // When the rule analyses it
        // Then the helper is reported at its line
        $this->assertFlags('HelperBetweenTests.php', [
            17 => $this->beforeTheLastTest('assertRefused'),
        ]);
    }

    #[Test]
    public function when_a_data_provider_sits_between_tests_then_it_is_flagged(): void
    {
        // Given a class whose data provider sits right under the test it feeds, above the next test
        // When the rule analyses it
        // Then the provider is reported at its line
        $this->assertFlags('ProviderBetweenTests.php', [
            18 => $this->beforeTheLastTest('invalidRows'),
        ]);
    }

    #[Test]
    public function when_a_helper_sits_before_the_first_test_then_it_is_flagged(): void
    {
        // Given a class whose helper sits between setUp and its first test
        // When the rule analyses it
        // Then the helper is reported at its line
        $this->assertFlags('HelperBeforeFirstTest.php', [
            15 => $this->beforeTheLastTest('assertAccepted'),
        ]);
    }

    #[Test]
    public function when_helpers_are_out_of_step_down_order_then_the_first_misplaced_one_is_flagged(): void
    {
        // Given the first test calls first() and the second calls second(), declared second() then first()
        // When the rule analyses it
        // Then first() is reported: it belongs right after the last test
        $this->assertFlags('StepDownOutOfOrder.php', [
            28 => $this->outOfStepDown('first', 'the last test'),
        ]);
    }

    #[Test]
    public function when_a_helpers_own_helper_is_not_right_below_it_then_it_is_flagged(): void
    {
        // Given outer() calls inner(), and other() sits between them
        // When the rule analyses it
        // Then inner() is reported: it belongs right after outer()
        $this->assertFlags('HelperOfHelperNotBelow.php', [
            33 => $this->outOfStepDown('inner', '`outer()`'),
        ]);
    }

    #[Test]
    public function when_band_headings_are_out_of_order_then_it_is_flagged(): void
    {
        // Given a class whose // Sad heading comes after its // Happy heading
        // When the rule analyses it
        // Then the // Sad heading is reported at its line
        $this->assertFlags('HeadingsOutOfOrder.php', [
            17 => $this->headingOutOfOrder('Sad', 'Happy'),
        ]);
    }

    #[Test]
    public function when_a_band_heading_appears_twice_then_it_is_flagged(): void
    {
        // Given a class with two // Sad headings
        // When the rule analyses it
        // Then the second is reported at its line
        $this->assertFlags('HeadingTwice.php', [
            17 => $this->headingTwice('Sad'),
        ]);
    }

    #[Test]
    public function when_a_test_sits_under_no_band_heading_then_it_is_flagged(): void
    {
        // Given a class whose first test comes before its only heading, // Happy
        // When the rule analyses it
        // Then the first test is reported and the second, under // Happy, is not
        $this->assertFlags('NoHeading.php', [
            10 => $this->underNoHeading('when_first_then_first'),
        ]);
    }

    #[Test, DataProvider('bandLabels')]
    public function when_a_band_label_or_banner_is_present_then_it_is_flagged(string $fixture, string $comment): void
    {
        // Given a class whose second test carries a band label or a banner under the class's // Sad heading
        // When the rule analyses it
        // Then the label is reported at its line
        $this->assertFlags($fixture, [
            17 => $this->labelOrBanner($comment),
        ]);
    }

    // Edge
    #[Test]
    public function when_a_class_is_abstract_then_it_is_not_checked(): void
    {
        // Given an abstract base whose helper sits before its test
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('AbstractBase.php');
    }

    #[Test]
    public function when_a_class_has_no_tests_then_it_is_not_checked(): void
    {
        // Given a class with helpers and no test method
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('NoTests.php');
    }

    #[Test]
    public function when_a_method_no_test_reaches_sits_last_then_it_is_not_flagged(): void
    {
        // Given a helper only setUp calls, declared after the test's own helper
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('UnreachedLast.php');
    }

    #[Test]
    public function when_a_provider_sits_at_its_tests_first_use_then_it_is_not_flagged(): void
    {
        // Given a test's data provider declared before the helper the test calls
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('ProviderAtFirstUse.php');
    }

    #[Test]
    public function when_a_provider_lives_in_the_base_then_it_takes_no_place(): void
    {
        // Given a test whose data provider is declared on its parent class
        // When the rule analyses the class
        // Then nothing is reported
        $this->assertPasses('ProviderInBase.php');
    }

    #[Test]
    public function when_helpers_call_each_other_then_each_is_placed_once(): void
    {
        // Given ping() calls pong() and pong() calls ping()
        // When the rule analyses it
        // Then nothing is reported and the walk ends
        $this->assertPasses('MutualCalls.php');
    }

    #[Test]
    public function when_a_band_has_no_tests_then_it_needs_no_heading(): void
    {
        // Given a class with a // Sad and a // Happy heading and no Edge tests
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('SadAndHappyOnly.php');
    }

    #[Test]
    public function when_a_constraint_comment_sits_above_a_test_then_it_is_not_flagged(): void
    {
        // Given a test under // Happy whose heading is followed by a one-line constraint comment
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('ConstraintAboveTest.php');
    }

    // Happy
    #[Test]
    public function when_a_class_follows_the_layout_then_nothing_is_flagged(): void
    {
        // Given a class with setUp, its tests under their headings, then its provider and helpers in step-down order
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('LaidOut.php');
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
        return __DIR__.'/Fixtures/TestClassLayout/'.$fixture;
    }

    protected function beforeTheLastTest(string $method): string
    {
        return "`{$method}()` sits before the last test; helpers and data providers go after every test (coding-conventions §2.2 Rule 13).";
    }

    protected function outOfStepDown(string $method, string $after): string
    {
        return "`{$method}()` is out of step-down order; it goes right after {$after} (coding-conventions §2.2 Rule 13).";
    }

    protected function headingOutOfOrder(string $band, string $laterBand): string
    {
        return "The `// {$band}` heading comes after `// {$laterBand}`; band headings run Sad, Edge, Happy (coding-conventions §2.2 Rule 13).";
    }

    protected function headingTwice(string $band): string
    {
        return "The `// {$band}` heading appears twice; one heading per band (coding-conventions §2.2 Rule 13).";
    }

    protected function underNoHeading(string $test): string
    {
        return "`{$test}()` sits under no band heading; each test goes under `// Sad`, `// Edge` or `// Happy` (coding-conventions §2.2 Rule 13).";
    }

    public static function bandLabels(): array
    {
        return [
            'a label with a reason' => ['SadLabelWithReason.php', '// Sad — the request is refused before the lookup'],
            'a label with a qualifier' => ['EdgeLabelWithQualifier.php', '// Edge (rate limit) — keyed per IP'],
            'a banner' => ['HappyBanner.php', '// --- Happy ---'],
        ];
    }

    protected function labelOrBanner(string $comment): string
    {
        return "`{$comment}` is a band label or banner; a band has one bare heading (coding-conventions §2.2 Rule 13).";
    }

    protected function assertPasses(string ...$fixtures): void
    {
        $this->analyse(array_map($this->fixturePath(...), $fixtures), []);
    }

    protected function getRule(): Rule
    {
        return new TestClassLayoutRule;
    }
}
