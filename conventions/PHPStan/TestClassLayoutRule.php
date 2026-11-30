<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PHPStan\Rules\Rule;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Rules\RuleErrorBuilder;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Rules\IdentifierRuleError;

/**
 * @implements Rule<InClassNode>
 */
final class TestClassLayoutRule implements Rule
{
    protected const string TEST_ATTRIBUTE = 'PHPUnit\Framework\Attributes\Test';

    protected const array LIFECYCLE_METHODS = ['setUp', 'tearDown', 'setUpBeforeClass', 'tearDownAfterClass'];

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

        return $this->membersBeforeTheLastTest($methods, $tests[array_key_last($tests)]->getStartLine());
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

            if ($this->isTest($classMethod) || in_array($classMethod->name->toString(), self::LIFECYCLE_METHODS, true)) {
                continue;
            }

            $errors[] = $this->error(
                "`{$classMethod->name->toString()}()` sits before the last test; helpers and data providers go after every test",
                $classMethod->getStartLine(),
            );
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
