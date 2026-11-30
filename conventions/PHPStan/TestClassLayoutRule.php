<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PhpParser\Comment;
use PHPStan\Rules\Rule;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Rules\RuleErrorBuilder;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Rules\IdentifierRuleError;

/**
 * @implements Rule<InClassNode>
 */
final class TestClassLayoutRule implements Rule
{
    protected const string TEST_ATTRIBUTE = 'PHPUnit\Framework\Attributes\Test';

    protected const string DATA_PROVIDER_ATTRIBUTE = 'PHPUnit\Framework\Attributes\DataProvider';

    protected const array BANDS = ['Sad', 'Edge', 'Happy'];

    protected const array LIFECYCLE_METHODS = ['setup', 'teardown', 'setupbeforeclass', 'teardownafterclass'];

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $classLike = $node->getOriginalNode();

        if (! $classLike instanceof Class_ || $classLike->isAbstract()) {
            return [];
        }

        $methods = $classLike->getMethods();
        $tests = array_values(array_filter($methods, $this->isTest(...)));

        if ($tests === []) {
            return [];
        }

        return [
            ...$this->lifecycleAfterTheFirstTest($methods, $tests[0]->getStartLine()),
            ...$this->membersBeforeTheLastTest($methods, $tests[array_key_last($tests)]->getStartLine()),
            ...$this->outOfStepDownOrder($methods, $tests),
            ...$this->misplacedBandHeadings($tests),
            ...$this->bandLabelsAndBanners($methods),
        ];
    }

    protected function isTest(ClassMethod $classMethod): bool
    {
        foreach ($classMethod->attrGroups as $attributeGroup) {
            foreach ($attributeGroup->attrs as $attribute) {
                if ($attribute->name->toString() === self::TEST_ATTRIBUTE) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<ClassMethod>  $methods
     * @return list<IdentifierRuleError>
     */
    protected function membersBeforeTheLastTest(array $methods, int $lastTestStartLine): array
    {
        $errors = [];

        foreach ($methods as $classMethod) {
            if ($classMethod->getStartLine() >= $lastTestStartLine) {
                break;
            }

            if ($this->isTest($classMethod) || $this->isLifecycle($classMethod)) {
                continue;
            }

            $errors[] = $this->error(
                "`{$classMethod->name->toString()}()` sits before the last test; helpers and data providers go after every test",
                $classMethod->getStartLine(),
            );
        }

        return $errors;
    }

    protected function isLifecycle(ClassMethod $classMethod): bool
    {
        return in_array($classMethod->name->toLowerString(), self::LIFECYCLE_METHODS, true);
    }

    /**
     * @param  list<ClassMethod>  $methods
     * @return list<IdentifierRuleError>
     */
    protected function lifecycleAfterTheFirstTest(array $methods, int $firstTestStartLine): array
    {
        $errors = [];

        foreach ($methods as $classMethod) {
            if ($classMethod->getStartLine() > $firstTestStartLine && $this->isLifecycle($classMethod)) {
                $errors[] = $this->error(
                    "`{$classMethod->name->toString()}()` sits after a test; setUp and tearDown go before every test",
                    $classMethod->getStartLine(),
                );
            }
        }

        return $errors;
    }

    /**
     * @param  list<ClassMethod>  $methods
     * @param  list<ClassMethod>  $tests
     * @return list<IdentifierRuleError>
     */
    protected function outOfStepDownOrder(array $methods, array $tests): array
    {
        $helpers = [];

        foreach ($methods as $classMethod) {
            if (! $this->isTest($classMethod) && ! $this->isLifecycle($classMethod)) {
                $helpers[$classMethod->name->toLowerString()] = $classMethod;
            }
        }

        $expected = [];

        foreach ($tests as $classMethod) {
            foreach ([...$this->providersNamedBy($classMethod), ...$this->callsIn($classMethod)] as $name) {
                $this->visit($name, $helpers, $expected);
            }
        }

        $actual = array_keys($helpers);

        foreach ($expected as $index => $name) {
            if ($actual[$index] !== $name) {
                $after = $index === 0 ? 'the last test' : "`{$helpers[$expected[$index - 1]]->name->toString()}()`";

                return [$this->error(
                    "`{$helpers[$name]->name->toString()}()` is out of step-down order; it goes right after {$after}",
                    $helpers[$name]->getStartLine(),
                )];
            }
        }

        return [];
    }

    /**
     * @return list<string>
     */
    protected function providersNamedBy(ClassMethod $classMethod): array
    {
        $names = [];

        foreach ($classMethod->attrGroups as $attributeGroup) {
            foreach ($attributeGroup->attrs as $attribute) {
                $expr = $attribute->args[0]->value ?? null;

                if ($attribute->name->toString() === self::DATA_PROVIDER_ATTRIBUTE && $expr instanceof String_) {
                    $names[] = strtolower($expr->value);
                }
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    protected function callsIn(ClassMethod $classMethod): array
    {
        $names = [];
        $nodeFinder = new NodeFinder;
        $stmts = $classMethod->stmts ?? [];
        $callsInAnonymousClasses = [];

        foreach ($nodeFinder->findInstanceOf($stmts, Class_::class) as $class_) {
            foreach ($nodeFinder->find($class_->stmts, $this->isCallOnThisClass(...)) as $node) {
                $callsInAnonymousClasses[spl_object_id($node)] = true;
            }
        }

        foreach ($nodeFinder->find($stmts, $this->isCallOnThisClass(...)) as $node) {
            if (isset($callsInAnonymousClasses[spl_object_id($node)])) {
                continue;
            }

            if (($node instanceof MethodCall || $node instanceof StaticCall) && $node->name instanceof Identifier) {
                $names[] = $node->name->toLowerString();
            }
        }

        return $names;
    }

    protected function isCallOnThisClass(Node $node): bool
    {
        if ($node instanceof MethodCall) {
            return $node->var instanceof Variable && $node->var->name === 'this';
        }

        return $node instanceof StaticCall
            && $node->class instanceof Name
            && in_array($node->class->toLowerString(), ['self', 'static'], true);
    }

    /**
     * @param  array<string, ClassMethod>  $helpers
     * @param  list<string>  $expected
     */
    protected function visit(string $name, array $helpers, array &$expected): void
    {
        if (! isset($helpers[$name]) || in_array($name, $expected, true)) {
            return;
        }

        $expected[] = $name;

        foreach ($this->callsIn($helpers[$name]) as $calledName) {
            $this->visit($calledName, $helpers, $expected);
        }
    }

    /**
     * @param  list<ClassMethod>  $tests
     * @return list<IdentifierRuleError>
     */
    protected function misplacedBandHeadings(array $tests): array
    {
        $errors = [];
        $seenBands = [];
        $currentBand = null;

        foreach ($tests as $classMethod) {
            foreach ($classMethod->getComments() as $comment) {
                $band = $this->headingBand($comment);

                if ($band === null) {
                    continue;
                }

                if (in_array($band, $seenBands, true)) {
                    $errors[] = $this->error("The `// {$band}` heading appears twice; one heading per band", $comment->getStartLine());
                } elseif ($currentBand !== null && array_search($band, self::BANDS, true) < array_search($currentBand, self::BANDS, true)) {
                    $errors[] = $this->error("The `// {$band}` heading comes after `// {$currentBand}`; band headings run Sad, Edge, Happy", $comment->getStartLine());
                }

                $seenBands[] = $band;
                $currentBand = $band;
            }

            if ($currentBand === null) {
                $errors[] = $this->error(
                    "`{$classMethod->name->toString()}()` sits under no band heading; each test goes under `// Sad`, `// Edge` or `// Happy`",
                    $classMethod->getStartLine(),
                );
            }
        }

        return $errors;
    }

    protected function headingBand(Comment $comment): ?string
    {
        $text = rtrim($comment->getText());

        foreach (self::BANDS as $band) {
            if ($text === "// {$band}") {
                return $band;
            }
        }

        return null;
    }

    /**
     * @param  list<ClassMethod>  $methods
     * @return list<IdentifierRuleError>
     */
    protected function bandLabelsAndBanners(array $methods): array
    {
        $errors = [];

        foreach ($methods as $classMethod) {
            foreach ($classMethod->getComments() as $comment) {
                $text = rtrim($comment->getText());

                if ($this->headingBand($comment) === null && preg_match('/^\/\/\W*(Sad|Edge|Happy)\b/i', $text) === 1) {
                    $errors[] = $this->error("`{$text}` is a band label or banner; a band has one bare heading", $comment->getStartLine());
                }
            }
        }

        return $errors;
    }

    protected function error(string $message, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message("{$message} (coding-conventions §2.2 Rule 13).")
            ->identifier('lesily.testClassLayout')
            ->line($line)
            ->build();
    }
}
