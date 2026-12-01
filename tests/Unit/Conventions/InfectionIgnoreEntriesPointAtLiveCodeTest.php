<?php

namespace Tests\Unit\Conventions;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Conventions\Infection\DeadIgnoreEntries;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\Conventions\Fixtures\InfectionIgnores\IgnoreTargets;

/**
 * Conv-plan §2.7: an infection.json5 ignore entry names live code. Infection
 * never reports an entry that matches nothing, so a renamed method or a moved
 * line would silently stop ignoring its mutant; a line key must land on a
 * construct of its mutator's kind, the same start-line match Infection makes,
 * and that line must still hold the code its `// at:` pin names.
 */
class InfectionIgnoreEntriesPointAtLiveCodeTest extends TestCase
{
    private const string TARGETS = IgnoreTargets::class;

    private DeadIgnoreEntries $deadIgnoreEntries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deadIgnoreEntries = new DeadIgnoreEntries;
    }

    // Sad
    #[Test]
    public function when_an_entry_names_a_missing_class_then_it_is_reported(): void
    {
        // Given an entry for a class that does not exist
        // When the ledger is checked
        // Then the entry is reported
        $this->assertReported(
            ['CastInt' => ['App\\NoSuchClass']],
            [],
            'CastInt App\\NoSuchClass: class not found',
        );
    }

    #[Test]
    public function when_an_entry_names_a_missing_method_then_it_is_reported(): void
    {
        // Given an entry for a method the class does not declare
        // When the ledger is checked
        // Then the entry is reported
        $this->assertReported(
            ['CastInt' => [self::TARGETS.'::noSuchMethod']],
            [],
            'CastInt '.self::TARGETS.'::noSuchMethod: method not found',
        );
    }

    #[Test]
    public function when_a_line_key_lands_on_a_line_without_a_construct_then_it_is_reported(): void
    {
        // Given a CastInt key on the comment line above the cast it meant
        // When the ledger is checked
        // Then the entry is reported
        $this->assertReported(
            ['CastInt' => [self::TARGETS.'::constructs::14']],
            [],
            'CastInt '.self::TARGETS.'::constructs::14: no CastInt construct starts on that line',
        );
    }

    #[Test]
    public function when_a_line_key_lands_on_another_mutators_construct_then_it_is_reported(): void
    {
        // Given a CastInt key on the line of a string cast
        // When the ledger is checked
        // Then the entry is reported
        $this->assertReported(
            ['CastInt' => [self::TARGETS.'::constructs::21']],
            [],
            'CastInt '.self::TARGETS.'::constructs::21: no CastInt construct starts on that line',
        );
    }

    #[Test]
    public function when_a_line_key_names_a_mutator_the_check_does_not_know_then_it_is_reported(): void
    {
        // Given a line key for a mutator with no construct mapped
        // When the ledger is checked
        // Then the entry is reported, so the mapping is added before the key ships
        $this->assertReported(
            ['PublicVisibility' => [self::TARGETS.'::constructs::12']],
            [],
            'PublicVisibility '.self::TARGETS.'::constructs::12: no line check for this mutator',
        );
    }

    #[Test]
    public function when_a_line_key_carries_no_pin_then_it_is_reported(): void
    {
        // Given a line key on its construct with no pin naming the code there
        // When the ledger is checked
        // Then the entry is reported
        $this->assertReported(
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19']],
            [],
            'ArrayItemRemoval '.self::TARGETS.'::constructs::19: no "// at:" pin',
        );
    }

    #[Test]
    public function when_a_line_keys_pin_is_not_on_its_line_then_it_is_reported(): void
    {
        // Given a line key on an array whose pin names the code two lines below
        // When the ledger is checked
        // Then the entry is reported, though an array starts on its line
        $this->assertReported(
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19']],
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19' => "'string' =>"]],
            'ArrayItemRemoval '.self::TARGETS.'::constructs::19: line 19 does not hold "\'string\' =>"',
        );
    }

    #[Test]
    public function when_a_pin_is_on_an_entry_without_a_line_then_it_is_reported(): void
    {
        // Given a method-level entry carrying a pin
        // When the ledger is checked
        // Then the entry is reported - with no line there is nothing to hold the pin
        $this->assertReported(
            ['PublicVisibility' => [self::TARGETS.'::reset']],
            ['PublicVisibility' => [self::TARGETS.'::reset' => '$this->memo = [];']],
            'PublicVisibility '.self::TARGETS.'::reset: a pin needs a line key',
        );
    }

    #[Test]
    public function when_a_pin_is_on_a_class_level_entry_then_it_is_reported(): void
    {
        // Given a class-level entry carrying a pin
        // When the ledger is checked
        // Then the entry is reported
        $this->assertReported(
            ['PublicVisibility' => [self::TARGETS]],
            ['PublicVisibility' => [self::TARGETS => 'final class IgnoreTargets']],
            'PublicVisibility '.self::TARGETS.': a pin needs a line key',
        );
    }

    #[Test]
    public function when_a_pin_is_blank_then_it_is_reported_as_missing(): void
    {
        // Given a line key whose pin is only spaces
        // When the ledger is checked
        // Then the entry is reported as unpinned - every line holds an empty string
        $this->assertReported(
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19']],
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19' => '   ']],
            'ArrayItemRemoval '.self::TARGETS.'::constructs::19: no "// at:" pin',
        );
    }

    #[Test]
    public function when_a_pin_sits_on_the_line_below_its_entry_then_the_entry_is_reported_unpinned(): void
    {
        // Given a ledger whose CastString entry is followed by a "// at:" comment on its own line
        // When the ledger file is checked
        // Then that entry is reported unpinned, while the entry pinned on its own line passes
        $this->assertLedgerReports(
            'pin-on-the-line-below.json5',
            'CastString '.self::TARGETS.'::constructs::21: no "// at:" pin',
        );
    }

    #[Test]
    public function when_a_key_ignored_under_two_mutators_is_pinned_under_one_then_the_other_is_reported(): void
    {
        // Given one line key ignored under IncrementInteger with a pin and under DecrementInteger without
        // When the ledger file is checked
        // Then the DecrementInteger entry is reported unpinned
        $this->assertLedgerReports(
            'key-pinned-under-one-mutator.json5',
            'DecrementInteger '.self::TARGETS.'::constructs::15: no "// at:" pin',
        );
    }

    // Edge
    #[Test]
    public function when_a_pin_has_spaces_around_it_then_it_still_matches(): void
    {
        // Given a pin padded with spaces on both sides
        // When the ledger is checked
        // Then nothing is reported
        $this->assertReported(
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19']],
            ['ArrayItemRemoval' => [self::TARGETS.'::constructs::19' => '  return [  ']],
        );
    }

    // Happy
    #[Test]
    public function when_entries_name_a_live_class_and_method_without_a_line_then_nothing_is_reported(): void
    {
        // Given a class-level and a method-level entry for live code
        // When the ledger is checked
        // Then nothing is reported - no line to match
        $this->assertReported(
            ['PublicVisibility' => [self::TARGETS, self::TARGETS.'::reset']],
            [],
        );
    }

    #[Test]
    #[DataProvider('constructLines')]
    public function when_a_line_key_lands_on_its_mutators_construct_then_nothing_is_reported(string $mutator, int $line, string $pin): void
    {
        // Given a line key on a construct of its mutator's kind, pinned to the code there
        // When the ledger is checked
        // Then nothing is reported
        $this->assertReported(
            [$mutator => [self::TARGETS.'::constructs::'.$line]],
            [$mutator => [self::TARGETS.'::constructs::'.$line => $pin]],
        );
    }

    #[Test]
    public function when_the_project_ledger_is_checked_then_every_entry_points_at_live_code(): void
    {
        // Given infection.json5
        // When its ignore entries are checked
        // Then none is dead
        $this->assertSame([], $this->deadIgnoreEntries->in(dirname(__DIR__, 3).'/infection.json5'));
    }

    /**
     * @param  array<string, list<string>>  $ignoresByMutator
     * @param  array<string, array<string, string>>  $pinsByMutator
     */
    protected function assertReported(array $ignoresByMutator, array $pinsByMutator, string ...$expected): void
    {
        $this->assertSame(array_values($expected), $this->deadIgnoreEntries->among($ignoresByMutator, $pinsByMutator));
    }

    protected function assertLedgerReports(string $fixture, string ...$expected): void
    {
        $this->assertSame(array_values($expected), $this->deadIgnoreEntries->in(__DIR__.'/Fixtures/InfectionIgnores/'.$fixture));
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function constructLines(): array
    {
        return [
            'an array' => ['ArrayItemRemoval', 19, 'return ['],
            'a coalescing assignment' => ['AssignCoalesce', 15, '??= 1'],
            'an int cast' => ['CastInt', 20, '(int) $value'],
            'a string cast' => ['CastString', 21, '(string) $value'],
            'an integer to decrement' => ['DecrementInteger', 15, '??= 1'],
            'an integer to increment' => ['IncrementInteger', 15, '??= 1'],
            'a method-call statement' => ['MethodCallRemoval', 17, '$this->reset();'],
            'a nullsafe method call' => ['NullSafeMethodCall', 16, '?->reset()'],
        ];
    }
}
