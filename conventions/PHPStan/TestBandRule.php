<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PHPStan\Rules\Rule;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PhpParser\Node\Identifier;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Rules\RuleErrorBuilder;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Rules\IdentifierRuleError;

/**
 * @implements Rule<InClassNode>
 */
class TestBandRule implements Rule
{
    protected const array REFUSED = [
        'assertNotFound', 'assertForbidden', 'assertUnauthorized', 'assertUnprocessable', 'assertConflict',
        'assertTooManyRequests', 'assertGone', 'assertMethodNotAllowed', 'assertInternalServerError',
        'assertServiceUnavailable', 'assertRefusedWith', 'assertValidationRejected', 'assertUnauthenticated',
        'assertRoleInsufficient', 'assertCompanyAccessDenied', 'assertResourceNotFound', 'assertFailedClosed',
        'assertThrottled',
    ];

    protected const array SERVED = ['assertOk', 'assertCreated', 'assertNoContent', 'assertAccepted', 'assertSuccessful'];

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

        $tests = TestBands::testsOf($classLike);
        $identifierRuleErrors = [];

        foreach (TestBands::bandsOf($tests) as $index => $band) {
            $checks = $this->checksOnTheWhensResponse($tests[$index]);
            $identifierRuleError = $this->contradiction($tests[$index], $band, $checks);

            if ($identifierRuleError !== null) {
                $identifierRuleErrors[] = $identifierRuleError;
            }
        }

        return $identifierRuleErrors;
    }

    /**
     * @return list<string>
     */
    protected function checksOnTheWhensResponse(ClassMethod $classMethod): array
    {
        $response = null;
        $inThen = false;
        $checks = [];

        foreach ($classMethod->stmts ?? [] as $stmt) {
            $markers = $this->markersOf($stmt);

            if (in_array('When', $markers, true)) {
                $response = $this->assignedVariable($stmt);
            }

            $inThen = $inThen || in_array('Then', $markers, true);

            if ($inThen && $response !== null) {
                $checks = [...$checks, ...$this->checksOn($stmt, $response)];
            }
        }

        return $checks;
    }

    /**
     * @return list<string>
     */
    protected function markersOf(Stmt $stmt): array
    {
        $markers = [];

        foreach ($stmt->getComments() as $comment) {
            $text = trim($comment->getText());

            if (preg_match('/^\/\/\s*When\b/', $text) === 1) {
                $markers[] = 'When';
            }

            if (preg_match('/^\/\/\s*(When\s*\/\s*)?Then\b/', $text) === 1) {
                $markers[] = 'Then';
            }
        }

        return $markers;
    }

    protected function assignedVariable(Stmt $stmt): ?string
    {
        if ($stmt instanceof Expression && $stmt->expr instanceof Assign && $stmt->expr->var instanceof Variable && is_string($stmt->expr->var->name)) {
            return $stmt->expr->var->name;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    protected function checksOn(Stmt $stmt, string $response): array
    {
        $checks = [];

        foreach ((new NodeFinder)->findInstanceOf($stmt, MethodCall::class) as $methodCall) {
            if ($methodCall->name instanceof Identifier && $this->isOn($methodCall, $response)) {
                $checks[] = $methodCall->name->toString();
            }
        }

        return $checks;
    }

    protected function isOn(MethodCall $methodCall, string $response): bool
    {
        if ($this->rootVariableOf($methodCall->var) === $response) {
            return true;
        }

        $firstArg = $methodCall->args[0] ?? null;

        return $this->rootVariableOf($methodCall->var) === 'this'
            && $firstArg instanceof Arg
            && $firstArg->value instanceof Variable
            && $firstArg->value->name === $response;
    }

    protected function rootVariableOf(Expr $expr): ?string
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Variable && is_string($expr->name) ? $expr->name : null;
    }

    /**
     * @param  list<string>  $checks
     */
    protected function contradiction(ClassMethod $classMethod, ?string $band, array $checks): ?IdentifierRuleError
    {
        $refused = array_values(array_intersect($checks, self::REFUSED));
        $served = array_values(array_intersect($checks, self::SERVED));
        $test = $classMethod->name->toString();

        if (in_array($band, ['Edge', 'Happy'], true) && $refused !== []) {
            return $this->error("`{$test}()` sits under `// {$band}` but its response is refused (`{$refused[0]}`); a refusal is Sad", $classMethod->getStartLine());
        }

        if ($band === 'Sad' && $refused === [] && $served !== []) {
            return $this->error("`{$test}()` sits under `// Sad` but its response is served (`{$served[0]}`) and never refused; a served response is Edge or Happy", $classMethod->getStartLine());
        }

        return null;
    }

    protected function error(string $message, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message("{$message} (coding-conventions §2.2 Rule 1).")
            ->identifier('lesily.testBand')
            ->line($line)
            ->build();
    }
}
