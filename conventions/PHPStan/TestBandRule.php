<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PHPStan\Rules\Rule;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;

/**
 * @implements Rule<InClassNode>
 */
class TestBandRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return [];
    }
}
