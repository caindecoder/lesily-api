<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PHPStan\Type\Type;
use PHPStan\Rules\Rule;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ObjectType;
use PhpParser\Node\Identifier;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Rules\RuleErrorBuilder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Coding-conventions §2.13: a factory takes its attributes through state
 * methods. A factory setting its own state ($this->state([...]), or
 * $this->paid()->state([...])) is how a state method is written, so it passes.
 *
 * @implements Rule<MethodCall>
 */
final class FactoryInlineArrayRule implements Rule
{
    private const array ATTRIBUTE_TAKERS = [
        'create', 'createOne', 'createMany', 'createQuietly', 'createOneQuietly', 'createManyQuietly',
        'make', 'makeOne', 'makeMany', 'raw', 'lazy', 'insert',
        'state', 'prependState', 'sequence', 'forEachSequence', 'crossJoinSequence',
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $this->takesAttributes($node)
            || ! $this->hasInlineArray($node)
            || ! $this->isFactory($scope->getType($node->var))
            || $this->setsItsOwnState($node, $scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message('Pass factory attributes through a state method, not an inline array (coding-conventions §2.13).')
                ->identifier('lesily.factoryInlineArray')
                ->build(),
        ];
    }

    protected function takesAttributes(MethodCall $methodCall): bool
    {
        return $methodCall->name instanceof Identifier
            && in_array($methodCall->name->toString(), self::ATTRIBUTE_TAKERS, true);
    }

    protected function hasInlineArray(MethodCall $methodCall): bool
    {
        foreach ($methodCall->getArgs() as $arg) {
            if ($arg->value instanceof Array_) {
                return true;
            }
        }

        return false;
    }

    protected function isFactory(Type $type): bool
    {
        return (new ObjectType(Factory::class))->isSuperTypeOf($type)->yes();
    }

    protected function setsItsOwnState(MethodCall $methodCall, Scope $scope): bool
    {
        $rootExpr = $this->rootOf($methodCall);

        return $rootExpr instanceof Variable
            && $rootExpr->name === 'this'
            && $scope->getClassReflection()?->isSubclassOf(Factory::class) === true;
    }

    protected function rootOf(MethodCall $methodCall): Expr
    {
        $receiverExpr = $methodCall->var;
        while ($receiverExpr instanceof MethodCall) {
            $receiverExpr = $receiverExpr->var;
        }

        return $receiverExpr;
    }
}
