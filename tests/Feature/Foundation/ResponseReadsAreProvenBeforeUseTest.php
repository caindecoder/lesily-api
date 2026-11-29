<?php

namespace Tests\Feature\Foundation;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Identifier;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use Illuminate\Support\Facades\File;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\PropertyFetch;
use PHPUnit\Framework\Attributes\Test;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\NodeVisitor\ParentConnectingVisitor;

/**
 * A header or json() value read back from a response into a variable is proven
 * present before anything uses it, and is never written straight into a lookup.
 */
class ResponseReadsAreProvenBeforeUseTest extends FoundationTestCase
{
    protected const int RESPONSE_READS_AT_LEAST = 80;

    protected const int TEST_FILES_AT_LEAST = 180;

    protected const string TESTS_ROOT = 'tests';

    protected const string FIXTURES = 'tests/Unit/Conventions/Fixtures/';

    protected const array PROOFS = [
        'assertIsString', 'assertIsInt', 'assertIsArray', 'assertIsBool', 'assertIsFloat',
        'assertIsNumeric', 'assertIsIterable', 'assertIsList', 'assertNotNull', 'assertNotEmpty', 'assertInstanceOf',
    ];

    protected const array LOOKUPS = ['find', 'findOrFail', 'firstWhere', 'whereKey'];

    protected const array DATABASE_ASSERTS = ['assertDatabaseHas', 'assertDatabaseMissing'];

    protected const array COMPARISONS = ['assertSame', 'assertEquals'];

    /** @var array<string, list<Node>>|null */
    protected static ?array $parsedTestFiles = null;

    #[Test]
    public function when_the_test_files_are_walked_then_every_response_read_is_proven_before_its_first_use(): void
    {
        // Given every test file, parsed
        $files = $this->parsedTestFiles();

        // When each response read into a variable is followed to its first use
        $reads = $this->responseReadsIn($files);

        // Then the walk found the reads and none is used unproven
        $this->assertWalkedAndEveryReadProven($files, $reads);
    }

    #[Test]
    public function when_the_test_files_are_walked_then_no_response_read_is_written_straight_into_a_lookup(): void
    {
        // Given every test file, parsed
        $files = $this->parsedTestFiles();

        // When each lookup, database assert and comparison is read for a response value written into it
        $offenders = $this->readsWrittenIntoALookup($files);

        // Then the walk read the files and found none
        $this->assertGreaterThanOrEqual(self::TEST_FILES_AT_LEAST, count($files));
        $this->assertSame([], $offenders);
    }

    /**
     * @param  array<string, list<Node>>  $files
     * @param  array<string, bool>  $reads
     */
    protected function assertWalkedAndEveryReadProven(array $files, array $reads): void
    {
        $found = count($reads);
        $this->assertGreaterThanOrEqual(self::TEST_FILES_AT_LEAST, count($files));
        $this->assertGreaterThanOrEqual(self::RESPONSE_READS_AT_LEAST, $found, "found {$found} response reads, expected at least ".self::RESPONSE_READS_AT_LEAST);
        $this->assertSame([], array_keys(array_filter($reads, fn (bool $proven): bool => ! $proven)));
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
     * Each read into a plain variable, as "path:line $name" => whether it is proven before its first use.
     *
     * @param  array<string, list<Node>>  $files
     * @return array<string, bool>
     */
    protected function responseReadsIn(array $files): array
    {
        $reads = [];

        foreach ($files as $path => $nodes) {
            foreach ($this->functionsIn($nodes) as $functionLike) {
                $ownNodes = $this->ownNodesOf($functionLike);

                foreach ($ownNodes as $node) {
                    $name = $node instanceof Assign ? $this->variableReadInto($node) : null;

                    if ($node instanceof Assign && $name !== null) {
                        $reads["{$path}:{$node->getStartLine()} \${$name}"] = $this->isProvenBeforeFirstUse($node, $name, $ownNodes);
                    }
                }
            }
        }

        return $reads;
    }

    /**
     * Each lookup, database assert or both-sided comparison holding a response read, as "path:line name(".
     *
     * @param  array<string, list<Node>>  $files
     * @return list<string>
     */
    protected function readsWrittenIntoALookup(array $files): array
    {
        $offenders = [];

        foreach ($files as $path => $nodes) {
            foreach ((new NodeFinder)->find($nodes, fn (Node $node): bool => $node instanceof MethodCall || $node instanceof StaticCall) as $node) {
                if (($node instanceof MethodCall || $node instanceof StaticCall) && $this->holdsAReadItMustNot($node)) {
                    $offenders[] = "{$path}:{$node->getStartLine()} {$this->nameOf($node)}(";
                }
            }
        }

        return $offenders;
    }

    protected function holdsAReadItMustNot(MethodCall|StaticCall $call): bool
    {
        $name = $this->nameOf($call);
        $isAComparison = in_array($name, self::COMPARISONS, true);
        $refusesAnyRead = in_array($name, self::LOOKUPS, true) || in_array($name, self::DATABASE_ASSERTS, true) || str_starts_with($name, 'where');

        if ($call->isFirstClassCallable() || ! ($isAComparison || $refusesAnyRead)) {
            return false;
        }

        $readsPerArgument = array_map(fn (Arg $arg): bool => $this->responseReadIn($arg) !== null, $call->getArgs());

        return $isAComparison
            ? ($readsPerArgument[0] ?? false) && ($readsPerArgument[1] ?? false)
            : in_array(true, $readsPerArgument, true);
    }

    /**
     * The name of the plain variable this assignment reads a response value into, or null.
     */
    protected function variableReadInto(Assign $assign): ?string
    {
        if (! $assign->var instanceof Variable || ! is_string($assign->var->name)) {
            return null;
        }

        return $this->readAssignedBy($assign) === null ? null : $assign->var->name;
    }

    /**
     * The read whose value the assignment stores: one inside a nested closure or arrow function is not it —
     * that variable holds a function.
     */
    protected function readAssignedBy(Assign $assign): ?MethodCall
    {
        $nodes = (new NodeFinder)->find([$assign->expr], fn (Node $node): bool => $node instanceof MethodCall && $this->isAResponseRead($node));

        foreach ($nodes as $node) {
            if ($node instanceof MethodCall && ! $this->sitsUnder($node, $assign, [Closure::class, ArrowFunction::class])) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @param  list<Node>  $ownNodes
     */
    protected function isProvenBeforeFirstUse(Assign $assign, string $name, array $ownNodes): bool
    {
        $methodCall = $this->readAssignedBy($assign);

        if ($methodCall === null || $this->sitsUnder($methodCall, $assign, [Cast::class, Coalesce::class])) {
            return false;
        }

        foreach ($ownNodes as $node) {
            if ($node instanceof Variable && $node->name === $name && $node->getStartFilePos() > $assign->getEndFilePos()) {
                return $this->isTheArgumentOfAProof($node);
            }
        }

        return true;
    }

    /**
     * Whether a node of one of these kinds stands between the read and the assignment that holds it.
     *
     * @param  list<class-string<Node>>  $kinds
     */
    protected function sitsUnder(MethodCall $methodCall, Assign $assign, array $kinds): bool
    {
        for ($node = $methodCall->getAttribute('parent'); $node instanceof Node && $node !== $assign; $node = $node->getAttribute('parent')) {
            if (array_filter($kinds, fn (string $kind): bool => $node instanceof $kind) !== []) {
                return true;
            }
        }

        return false;
    }

    protected function isTheArgumentOfAProof(Variable $variable): bool
    {
        $arg = $variable->getAttribute('parent');
        $call = $arg instanceof Arg ? $arg->getAttribute('parent') : null;

        return ($call instanceof MethodCall || $call instanceof StaticCall) && in_array($this->nameOf($call), self::PROOFS, true);
    }

    /**
     * The first header or json() read under this node: json() on anything but $this, or headers->get().
     */
    protected function responseReadIn(Node $node): ?MethodCall
    {
        $node = (new NodeFinder)->findFirst([$node], fn (Node $node): bool => $node instanceof MethodCall && $this->isAResponseRead($node));

        return $node instanceof MethodCall ? $node : null;
    }

    protected function isAResponseRead(MethodCall $methodCall): bool
    {
        $name = $this->nameOf($methodCall);
        $expr = $methodCall->var;

        if ($name === 'json') {
            return ! ($expr instanceof Variable && $expr->name === 'this');
        }

        return $name === 'get' && $expr instanceof PropertyFetch && $expr->name instanceof Identifier && $expr->name->name === 'headers';
    }

    protected function nameOf(MethodCall|StaticCall $call): string
    {
        return $call->name instanceof Identifier ? $call->name->name : '';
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
}
