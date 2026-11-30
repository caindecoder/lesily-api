<?php

namespace Tests\Feature\Foundation;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PhpParser\Node\Identifier;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use Illuminate\Support\Facades\File;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\PropertyFetch;
use PHPUnit\Framework\Attributes\Test;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\NodeVisitor\ParentConnectingVisitor;

/**
 * A header or json() value read back from a response into a variable is proven
 * present before anything uses it, and is never written straight into a lookup.
 */
class ResponseReadsAreProvenBeforeUseTest extends FoundationTestCase
{
    protected const int RESPONSE_READS_AT_LEAST = 80;

    protected const int PROVEN_READS_AT_LEAST = 70;

    protected const int INSPECTED_CALLS_AT_LEAST = 1000;

    protected const int TEST_FILES_AT_LEAST = 180;

    protected const string TESTS_ROOT = 'tests';

    protected const string FIXTURES = 'tests/Unit/Conventions/Fixtures/';

    protected const string PROVEN = 'proven';

    protected const string UNUSED = 'unused';

    protected const array PROOFS = [
        'assertIsString', 'assertIsInt', 'assertIsArray', 'assertIsBool', 'assertIsFloat',
        'assertIsNumeric', 'assertIsIterable', 'assertIsList', 'assertNotNull', 'assertNotEmpty', 'assertInstanceOf',
    ];

    protected const array LOOKUPS = ['find', 'findOrFail', 'firstWhere', 'whereKey'];

    protected const array DATABASE_ASSERTS = ['assertDatabaseHas', 'assertDatabaseMissing'];

    protected const array COMPARISONS = ['assertSame', 'assertEquals'];

    protected const array RESPONSE_ASSERTS = ['assertJsonPath', 'assertHeader'];

    /** @var array<string, list<Node>>|null */
    protected static ?array $parsedTestFiles = null;

    // Happy
    #[Test]
    public function when_the_test_files_are_walked_then_every_response_read_is_proven_before_its_first_use(): void
    {
        // Given every test file, parsed
        $files = $this->parsedTestFiles();

        // When each response read into a variable is followed to its first use
        $reads = $this->responseReadsIn($files);

        // Then the walk found the reads and their proofs, and none is used unproven
        $this->assertWalkedAndEveryReadProven($files, $reads);
    }

    #[Test]
    public function when_the_test_files_are_walked_then_no_response_read_is_written_straight_into_a_lookup(): void
    {
        // Given every test file, parsed
        $files = $this->parsedTestFiles();

        // When each lookup, database assert and comparison is read for a response value written into it
        $calls = $this->lookupsAndComparisonsIn($files);

        // Then the walk read the files and those calls, and none holds a response read
        $this->assertGreaterThanOrEqual(self::TEST_FILES_AT_LEAST, count($files));
        $this->assertGreaterThanOrEqual(self::INSPECTED_CALLS_AT_LEAST, count($calls), 'inspected '.count($calls).' lookups and comparisons');
        $this->assertSame([], array_keys(array_filter($calls)));
    }

    /**
     * Every PHP file under tests/ outside the rule fixtures, parsed, keyed by its path.
     *
     * @return array<string, list<Node>>
     */
    protected function parsedTestFiles(): array
    {
        return self::$parsedTestFiles ??= $this->parseTestFiles();
    }

    /**
     * @return array<string, list<Node>>
     */
    protected function parseTestFiles(): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $files = [];

        foreach (File::allFiles(base_path(self::TESTS_ROOT)) as $splFileInfo) {
            $path = self::TESTS_ROOT.'/'.str_replace('\\', '/', $splFileInfo->getRelativePathname());

            if (str_ends_with($path, '.php') && ! str_starts_with($path, self::FIXTURES)) {
                $nodeTraverser = new NodeTraverser(new ParentConnectingVisitor);
                $files[$path] = array_values($nodeTraverser->traverse($parser->parse($splFileInfo->getContents()) ?? []));
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * Each read into a plain variable, as "path:line $name" => proven, unused, or why it is refused.
     *
     * @param  array<string, list<Node>>  $files
     * @return array<string, string>
     */
    protected function responseReadsIn(array $files): array
    {
        $reads = [];

        foreach ($files as $path => $nodes) {
            foreach ($this->functionsIn($nodes) as $functionLike) {
                $ownNodes = $this->ownNodesOf($functionLike);

                foreach ($ownNodes as $node) {
                    $name = $node instanceof Assign || $node instanceof AssignOp ? $this->variableReadInto($node) : null;

                    if (($node instanceof Assign || $node instanceof AssignOp) && $name !== null) {
                        $reads["{$path}:{$node->getStartLine()} \${$name}"] = $this->verdictOn($node, $name, $ownNodes);
                    }
                }
            }
        }

        return $reads;
    }

    /**
     * Every method and closure in the file: each is walked as its own unit.
     *
     * @param  list<Node>  $nodes
     * @return list<FunctionLike>
     */
    protected function functionsIn(array $nodes): array
    {
        $functionLikes = [];

        foreach ((new NodeFinder)->find($nodes, fn (Node $node): bool => $node instanceof ClassMethod || $node instanceof Closure) as $node) {
            if ($node instanceof ClassMethod || $node instanceof Closure) {
                $functionLikes[] = $node;
            }
        }

        return $functionLikes;
    }

    /**
     * The nodes of a method or closure in source order, without the bodies of the closures inside it;
     * a variable a nested closure takes in through `use` counts as used here.
     *
     * @return list<Node>
     */
    protected function ownNodesOf(FunctionLike $functionLike): array
    {
        $nodeVisitor = new class extends NodeVisitorAbstract
        {
            /** @var list<Node> */
            public array $nodes = [];

            public function enterNode(Node $node): ?int
            {
                $this->nodes[] = $node;

                if (! $node instanceof Closure) {
                    return null;
                }

                foreach ($node->uses as $closureUse) {
                    $this->nodes[] = $closureUse->var;
                }

                return NodeVisitor::DONT_TRAVERSE_CHILDREN;
            }
        };

        (new NodeTraverser($nodeVisitor))->traverse($functionLike->getStmts() ?? []);

        return $nodeVisitor->nodes;
    }

    /**
     * The name of the plain variable this assignment reads a response value into, or null.
     */
    protected function variableReadInto(Assign|AssignOp $assignment): ?string
    {
        if (! $assignment->var instanceof Variable || ! is_string($assignment->var->name)) {
            return null;
        }

        return $this->readHeldBy($assignment) === null ? null : $assignment->var->name;
    }

    /**
     * The read whose value the assignment stores: one inside a nested closure or arrow function is not it —
     * that variable holds a function.
     */
    protected function readHeldBy(Assign|AssignOp $assignment): MethodCall|NullsafeMethodCall|null
    {
        foreach ($this->responseReadsUnder($assignment->expr) as $read) {
            if (! $this->sitsInANestedFunction($read, $assignment)) {
                return $read;
            }
        }

        return null;
    }

    /**
     * Every header or json() read under this node.
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    protected function responseReadsUnder(Node $node): array
    {
        $reads = [];

        foreach ((new NodeFinder)->find([$node], fn (Node $node): bool => $this->isAResponseRead($node)) as $node) {
            if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
                $reads[] = $node;
            }
        }

        return $reads;
    }

    /**
     * json() with at most one argument is a read of a response body — with a verb and a URL it is a request;
     * get() on a headers bag is a read of a header.
     */
    protected function isAResponseRead(Node $node): bool
    {
        if (! ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) || $node->isFirstClassCallable()) {
            return false;
        }

        if ($this->nameOf($node) === 'json') {
            return count($node->getArgs()) <= 1;
        }

        $expr = $node->var;

        return $this->nameOf($node) === 'get'
            && ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch)
            && $expr->name instanceof Identifier
            && $expr->name->name === 'headers';
    }

    protected function nameOf(MethodCall|NullsafeMethodCall|StaticCall $call): string
    {
        return $call->name instanceof Identifier ? $call->name->name : '';
    }

    protected function sitsInANestedFunction(Node $node, Assign|AssignOp $assignment): bool
    {
        for ($node = $node->getAttribute('parent'); $node instanceof Node && $node !== $assignment; $node = $node->getAttribute('parent')) {
            if ($node instanceof Closure || $node instanceof ArrowFunction) {
                return true;
            }
        }

        return false;
    }

    /**
     * Proven when the value is read on its own and first used as the proving argument of a typed assert;
     * unused when nothing uses it; otherwise the reason it is refused.
     *
     * @param  list<Node>  $ownNodes
     */
    protected function verdictOn(Assign|AssignOp $assignment, string $name, array $ownNodes): string
    {
        $read = $this->readHeldBy($assignment);

        if ($assignment instanceof AssignOp || $read === null || ! $this->isReadOnItsOwn($assignment->expr, $read)) {
            return 'not read on its own: a cast, a fallback, an operator or a wrapping call can hide a missing value';
        }

        if ($this->nameOf($read) === 'get' && count($read->getArgs()) > 1) {
            return 'a header read with a default hides a missing header';
        }

        foreach ($ownNodes as $node) {
            if ($node instanceof Variable && $node->name === $name && $node->getStartFilePos() > $assignment->getEndFilePos()) {
                return $this->isTheProvingArgument($node) ? self::PROVEN : 'first used before a typed assert proves it';
            }
        }

        return self::UNUSED;
    }

    /**
     * The read is the whole right-hand side, or the right-hand side indexes into it.
     */
    protected function isReadOnItsOwn(Expr $expr, MethodCall|NullsafeMethodCall $read): bool
    {
        while ($expr instanceof ArrayDimFetch) {
            $expr = $expr->var;
        }

        return $expr === $read;
    }

    /**
     * The variable is the value a typed assert checks — its first argument, or the second of assertInstanceOf —
     * and the assert is not inside an arrow function that may never be called.
     */
    protected function isTheProvingArgument(Variable $variable): bool
    {
        $arg = $variable->getAttribute('parent');
        $call = $arg instanceof Arg ? $arg->getAttribute('parent') : null;

        if (! ($call instanceof MethodCall || $call instanceof StaticCall) || ! in_array($this->nameOf($call), self::PROOFS, true)) {
            return false;
        }

        $provingPosition = $this->nameOf($call) === 'assertInstanceOf' ? 1 : 0;

        return ($call->getArgs()[$provingPosition] ?? null) === $arg && ! $this->sitsInAnArrowFunction($variable);
    }

    protected function sitsInAnArrowFunction(Variable $variable): bool
    {
        for ($node = $variable->getAttribute('parent'); $node instanceof Node; $node = $node->getAttribute('parent')) {
            if ($node instanceof FunctionLike) {
                return $node instanceof ArrowFunction;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<Node>>  $files
     * @param  array<string, string>  $reads
     */
    protected function assertWalkedAndEveryReadProven(array $files, array $reads): void
    {
        $found = count($reads);
        $proven = count(array_keys($reads, self::PROVEN, true));
        $this->assertGreaterThanOrEqual(self::TEST_FILES_AT_LEAST, count($files));
        $this->assertGreaterThanOrEqual(self::RESPONSE_READS_AT_LEAST, $found, "found {$found} response reads, expected at least ".self::RESPONSE_READS_AT_LEAST);
        $this->assertGreaterThanOrEqual(self::PROVEN_READS_AT_LEAST, $proven, "found {$proven} reads proven by a typed assert, expected at least ".self::PROVEN_READS_AT_LEAST);
        $this->assertSame([], array_filter($reads, fn (string $verdict): bool => ! in_array($verdict, [self::PROVEN, self::UNUSED], true)));
    }

    /**
     * Each lookup, database assert, comparison and response assert, as "path:line name(" => whether it holds a
     * response read where it must not.
     *
     * @param  array<string, list<Node>>  $files
     * @return array<string, bool>
     */
    protected function lookupsAndComparisonsIn(array $files): array
    {
        $calls = [];

        foreach ($files as $path => $nodes) {
            foreach ((new NodeFinder)->find($nodes, fn (Node $node): bool => $node instanceof MethodCall || $node instanceof StaticCall) as $node) {
                if (($node instanceof MethodCall || $node instanceof StaticCall) && ! $node->isFirstClassCallable() && $this->isInspected($this->nameOf($node))) {
                    $key = "{$path}:{$node->getStartLine()} {$this->nameOf($node)}(";
                    $calls[$key] = ($calls[$key] ?? false) || $this->holdsAReadItMustNot($node);
                }
            }
        }

        return $calls;
    }

    protected function isInspected(string $name): bool
    {
        return in_array($name, [...self::LOOKUPS, ...self::DATABASE_ASSERTS, ...self::COMPARISONS, ...self::RESPONSE_ASSERTS], true)
            || str_starts_with($name, 'where');
    }

    /**
     * A comparison holds one when both sides are reads; a response assert when its expected value is one;
     * a lookup or a database assert when any argument holds one.
     */
    protected function holdsAReadItMustNot(MethodCall|StaticCall $call): bool
    {
        $name = $this->nameOf($call);
        $readsPerArgument = array_map(fn (Arg $arg): bool => $this->responseReadsUnder($arg) !== [], $call->getArgs());

        if (in_array($name, self::COMPARISONS, true)) {
            return ($readsPerArgument[0] ?? false) && ($readsPerArgument[1] ?? false);
        }

        return in_array($name, self::RESPONSE_ASSERTS, true)
            ? $readsPerArgument[1] ?? false
            : in_array(true, $readsPerArgument, true);
    }
}
