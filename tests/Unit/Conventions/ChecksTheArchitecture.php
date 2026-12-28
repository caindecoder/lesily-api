<?php

namespace Tests\Unit\Conventions;

use Arkitect\CLI\Config;
use Arkitect\CLI\Runner;
use Arkitect\Rules\Rule;
use Arkitect\ClassSetRules;
use Arkitect\Rules\Violation;
use Arkitect\Rules\Violations;
use Arkitect\CLI\TargetPhpVersion;
use Arkitect\Expression\Expression;
use Arkitect\Analyzer\ParsingErrors;
use Arkitect\CLI\Progress\VoidProgress;
use Arkitect\Analyzer\FileParserFactory;
use Conventions\Arkitect\LesilyArchitecture;
use Arkitect\Expression\ForClasses\HaveNameMatching;

trait ChecksTheArchitecture
{
    protected const FIXTURES = 'Tests\Unit\Conventions\Fixtures\Architecture';

    protected const PARSE_ERROR = 'parse error';

    protected const APP = 'App';

    protected const FIXTURE_MODULES = ['Billing', 'Foundation', 'Foundation\Notifications'];

    protected const DEPENDS_ON = 'depends on ';

    protected const RESIDES_IN = 'should reside in one of these namespaces: ';

    protected int $classFilesRead = 0;

    protected function breachesIn(string $fixtureFolder): Violations
    {
        return $this->violationsFrom(ClassSetRules::create(
            LesilyArchitecture::classSet(__DIR__.'/Fixtures/Architecture/'.$fixtureFolder),
            ...LesilyArchitecture::rules(self::FIXTURES.'\\'.$fixtureFolder, self::FIXTURE_MODULES),
        ));
    }

    protected function breachesOfTheApp(): Violations
    {
        return $this->violationsFrom($this->configuredClassSetRules());
    }

    protected function selectedBy(Expression $expression, Expression ...$expressions): int
    {
        $andThatShouldParser = Rule::allClasses()->that($expression);
        foreach ($expressions as $andExpression) {
            $andThatShouldParser = $andThatShouldParser->andThat($andExpression);
        }

        $violations = $this->violationsFrom(ClassSetRules::create(
            $this->configuredClassSetRules()->getClassSet(),
            $andThatShouldParser->should(new HaveNameMatching('NoClassIsNamedThis'))->because('every selected class is counted'),
        ));

        return count(array_filter($violations->toArray(), fn (Violation $violation): bool => $violation->getFqcn() !== self::PARSE_ERROR));
    }

    protected function violationsFrom(ClassSetRules $classSetRules): Violations
    {
        $violations = new Violations;
        $parsingErrors = new ParsingErrors;

        (new Runner)->check(
            $classSetRules,
            new VoidProgress,
            FileParserFactory::createFileParser(TargetPhpVersion::latest()),
            $violations,
            $parsingErrors,
            false,
        );
        $this->classFilesRead = iterator_count($classSetRules->getClassSet());

        foreach ($parsingErrors as $parsingError) {
            $violations->add(new Violation(self::PARSE_ERROR, (string) $parsingError));
        }

        return $violations;
    }

    protected function configuredClassSetRules(): ClassSetRules
    {
        $config = new Config;
        (require dirname(__DIR__, 3).'/phparkitect.php')($config);

        return $config->getClassSetRules()[0];
    }

    protected function assertBreaksTheLaw(Violations $violations, string $class, string $breach): void
    {
        $errors = [];
        foreach ($violations as $violation) {
            if ($violation->getFqcn() === $class) {
                $errors[] = $violation->getError();
            }
        }

        $this->assertNotEmpty($errors, "{$class} was not reported");
        $this->assertStringContainsString($breach, implode("\n", $errors));
    }

    protected function assertNothingBreaks(Violations $violations): void
    {
        $this->assertGreaterThan(0, $this->classFilesRead, 'no class file was read');
        $this->assertCount(0, $violations, implode("\n", array_map(fn (Violation $violation): string => $violation->getFqcn().' '.$violation->getError(), $violations->toArray())));
    }
}
