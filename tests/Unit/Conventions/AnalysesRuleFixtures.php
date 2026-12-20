<?php

namespace Tests\Unit\Conventions;

use PHPStan\Testing\RuleTestCase;

/**
 * @phpstan-require-extends RuleTestCase
 */
trait AnalysesRuleFixtures
{
    abstract protected function fixtureFolder(): string;

    protected function fixturePath(string $fixture): string
    {
        return __DIR__.'/Fixtures/'.$this->fixtureFolder().'/'.$fixture;
    }

    protected function assertPasses(string ...$fixtures): void
    {
        $this->analyse(array_map($this->fixturePath(...), $fixtures), []);
    }

    /**
     * @param  array<int, string>  $expected  line => message
     */
    protected function assertFlags(string $fixture, array $expected): void
    {
        $this->analyse(
            [$this->fixturePath($fixture)],
            array_map(fn (int $line, string $message): array => [$message, $line], array_keys($expected), $expected),
        );
    }

    protected function assertFlagsLines(string $fixture, string $message, int ...$lines): void
    {
        $this->analyse(
            [$this->fixturePath($fixture)],
            array_map(fn (int $line): array => [$message, $line], array_values($lines)),
        );
    }
}
