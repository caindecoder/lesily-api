<?php

namespace Tests\Unit\Conventions;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use Conventions\PHPStan\FactoryInlineArrayRule;

/**
 * Conv-plan §2.13: a factory takes its attributes through state methods. The
 * rule reads the receiver's type, so a factory held in a variable is seen and
 * a model query or a relation is not; a factory setting its own state passes.
 *
 * @extends RuleTestCase<FactoryInlineArrayRule>
 */
class FactoryAttributesComeFromStateMethodsTest extends RuleTestCase
{
    private const string MESSAGE = 'Pass factory attributes through a state method, not an inline array (coding-conventions §2.13).';

    // Sad
    #[Test]
    #[DataProvider('provideInlineArrayFixtures')]
    public function when_a_factory_call_takes_an_inline_array_then_it_is_flagged(string $fixture, array $lines): void
    {
        // Given a factory call handed an inline attribute array
        // When the rule analyses it
        // Then each call's line is reported
        $this->assertFlagsLines($fixture, ...$lines);
    }

    // Edge
    #[Test]
    public function when_a_factory_sets_its_own_state_then_it_passes(): void
    {
        // Given a factory whose state methods call $this->state([...]) and $this->afterCreating(...)
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('OwnStateInsideFactory.php');
    }

    #[Test]
    public function when_an_array_goes_to_a_model_query_or_a_relation_then_it_passes(): void
    {
        // Given an array handed to a model query and to a relation
        // When the rule analyses them
        // Then nothing is reported
        $this->assertPasses('QueryAndRelationCreates.php');
    }

    #[Test]
    public function when_a_factory_takes_its_attributes_as_a_variable_then_it_passes(): void
    {
        // Given a factory handed an array held in a variable
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('AttributesInAVariable.php');
    }

    #[Test]
    public function when_the_receiver_is_not_known_to_be_a_factory_then_it_passes(): void
    {
        // Given an array handed to a receiver PHPStan types as mixed
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('UntypedReceiver.php');
    }

    #[Test]
    public function when_larastan_loads_its_rules_then_the_factory_rule_is_among_them(): void
    {
        // Given (the project's Larastan configuration)

        // When phpstan.neon is read
        $neon = (string) file_get_contents(__DIR__.'/../../../phpstan.neon');

        // Then it registers the factory rule
        $this->assertStringContainsString('- '.FactoryInlineArrayRule::class, $neon);
    }

    // Happy
    #[Test]
    public function when_a_factory_chain_uses_only_state_methods_then_it_passes(): void
    {
        // Given a factory chain of state methods alone
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('StateMethodsOnly.php');
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function provideInlineArrayFixtures(): array
    {
        return [
            'straight after factory()' => ['ArrayAfterFactory.php', [11]],
            'after a state call' => ['ArrayAfterState.php', [11]],
            'on a factory held in a variable' => ['ArrayOnHeldFactory.php', [12]],
            'the other creators' => ['ArrayOnOtherCreators.php', [11, 12, 13, 14, 15]],
            'the rest of the factory' => ['ArrayOnTheRestOfTheFactory.php', [11, 12, 13, 14, 15, 16, 17, 18, 19]],
            'state and sequence from outside a factory' => ['StateArrayOutsideFactory.php', [11, 12]],
            'another factory inside a factory' => ['OtherFactoryInsideFactory.php', [23, 31]],
            'a helper chain on a class that is not a factory' => ['HelperChainOutsideFactory.php', [12]],
            'a chain across lines' => ['ArrayAcrossLines.php', [11]],
        ];
    }

    protected function assertFlagsLines(string $fixture, int ...$lines): void
    {
        $this->analyse(
            [$this->fixturePath($fixture)],
            array_map(fn (int $line): array => [self::MESSAGE, $line], array_values($lines)),
        );
    }

    protected function fixturePath(string $fixture): string
    {
        return __DIR__.'/Fixtures/FactoryInlineArrays/'.$fixture;
    }

    protected function assertPasses(string $fixture): void
    {
        $this->analyse([$this->fixturePath($fixture)], []);
    }

    protected function getRule(): Rule
    {
        return new FactoryInlineArrayRule;
    }
}
