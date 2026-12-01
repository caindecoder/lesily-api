<?php

namespace Conventions\Infection;

use PhpParser\Node;
use ReflectionClass;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ColinODell\Json5\Json5Decoder;

/**
 * Finds the infection.json5 ignore entries that name no live code: a missing
 * class or method, or a `Class::method::line` key whose line starts no
 * construct of its mutator's kind or no longer holds the code its `// at:` pin
 * names - Infection matches a line key against the mutated node's start line
 * and never reports a key that matched nothing, so a construct of the same
 * kind moving onto that line would silently take the ignore.
 */
final class DeadIgnoreEntries
{
    /**
     * The node each line-keyed mutator mutates, as its canMutate() first tests.
     */
    private const array LINE_CONSTRUCTS = [
        'ArrayItemRemoval' => Node\Expr\Array_::class,
        'AssignCoalesce' => Node\Expr\AssignOp\Coalesce::class,
        'CastInt' => Node\Expr\Cast\Int_::class,
        'CastString' => Node\Expr\Cast\String_::class,
        'DecrementInteger' => Node\Scalar\Int_::class,
        'IncrementInteger' => Node\Scalar\Int_::class,
        'MethodCallRemoval' => Node\Stmt\Expression::class,
        'NullSafeMethodCall' => Node\Expr\NullsafeMethodCall::class,
    ];

    /**
     * @return list<string>
     */
    public function in(string $configPath): array
    {
        $json5 = (string) file_get_contents($configPath);

        /** @var array{mutators: array<string, mixed>} $config */
        $config = Json5Decoder::decode($json5, true);

        $ignoresByMutator = [];

        foreach ($config['mutators'] as $mutator => $settings) {
            if (is_array($settings) && isset($settings['ignore'])) {
                $ignoresByMutator[$mutator] = $settings['ignore'];
            }
        }

        return $this->among($ignoresByMutator, $this->pinsIn($json5));
    }

    /**
     * The JSON5 decoder drops comments, so each entry's `// at:` pin is read
     * from the raw text: only from the entry's own line, and under the
     * `"Mutator": {` block it sits in - one key may be ignored under two
     * mutators, each copy pinned on its own.
     *
     * @return array<string, array<string, string>>
     */
    protected function pinsIn(string $json5): array
    {
        $pinsByMutator = [];
        $mutator = null;

        foreach (preg_split('/\R/', $json5) ?: [] as $line) {
            if (preg_match('/^\s*"(\w+)":\s*\{/', $line, $block) === 1) {
                $mutator = $block[1];
            } elseif ($mutator !== null && preg_match('#^\s*"([^"]+)",?[ \t]*// at: (.*)$#', $line, $pinned) === 1) {
                $pinsByMutator[$mutator][str_replace('\\\\', '\\', $pinned[1])] = trim($pinned[2]);
            }
        }

        return $pinsByMutator;
    }

    /**
     * @param  array<string, list<string>>  $ignoresByMutator
     * @param  array<string, array<string, string>>  $pinsByMutator
     * @return list<string>
     */
    public function among(array $ignoresByMutator, array $pinsByMutator): array
    {
        $dead = [];

        foreach ($ignoresByMutator as $mutator => $entries) {
            foreach ($entries as $entry) {
                $reason = $this->whyDead($mutator, $entry, $pinsByMutator[$mutator][$entry] ?? null);

                if ($reason !== null) {
                    $dead[] = "{$mutator} {$entry}: {$reason}";
                }
            }
        }

        return $dead;
    }

    protected function whyDead(string $mutator, string $entry, ?string $pin): ?string
    {
        $parts = explode('::', $entry);
        $class = $parts[0];
        $method = $parts[1] ?? null;
        $line = $parts[2] ?? null;

        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            return 'class not found';
        }

        if ($method === null) {
            return $this->unlinedPin($pin);
        }

        $reflectionClass = new ReflectionClass($class);

        if (! $reflectionClass->hasMethod($method) || $reflectionClass->getMethod($method)->class !== $class) {
            return 'method not found';
        }

        if ($line === null) {
            return $this->unlinedPin($pin);
        }

        if (! isset(self::LINE_CONSTRUCTS[$mutator])) {
            return 'no line check for this mutator';
        }

        if (! $this->constructStartsOn($reflectionClass, $method, self::LINE_CONSTRUCTS[$mutator], (int) $line)) {
            return "no {$mutator} construct starts on that line";
        }

        if ($pin === null || trim($pin) === '') {
            return 'no "// at:" pin';
        }

        return $this->pinIsOnLine($reflectionClass, (int) $line, $pin)
            ? null
            : "line {$line} does not hold \"{$pin}\"";
    }

    protected function unlinedPin(?string $pin): ?string
    {
        return $pin === null ? null : 'a pin needs a line key';
    }

    /**
     * @param  ReflectionClass<object>  $reflectionClass
     */
    protected function pinIsOnLine(ReflectionClass $reflectionClass, int $line, string $pin): bool
    {
        $lines = file((string) $reflectionClass->getFileName()) ?: [];

        return str_contains($lines[$line - 1] ?? '', trim($pin));
    }

    /**
     * @param  ReflectionClass<object>  $reflectionClass
     * @param  class-string<Node>  $construct
     */
    protected function constructStartsOn(ReflectionClass $reflectionClass, string $method, string $construct, int $line): bool
    {
        $nodes = (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents((string) $reflectionClass->getFileName())) ?? [];
        $nodeFinder = new NodeFinder;

        $methodNode = $nodeFinder->findFirst(
            $nodes,
            fn (Node $node): bool => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === $method,
        );

        return $nodeFinder->findFirst(
            $methodNode instanceof Node\Stmt\ClassMethod ? [$methodNode] : [],
            fn (Node $node): bool => $node instanceof $construct
                && $node->getStartLine() === $line
                && ! ($node instanceof Node\Stmt\Expression && ! $this->isCallStatement($node)),
        ) !== null;
    }

    protected function isCallStatement(Node\Stmt\Expression $expression): bool
    {
        return $expression->expr instanceof Node\Expr\MethodCall
            || $expression->expr instanceof Node\Expr\NullsafeMethodCall
            || $expression->expr instanceof Node\Expr\StaticCall;
    }
}
