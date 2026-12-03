<?php

namespace Conventions\PHPStan;

use PhpParser\Comment;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;

class TestBands
{
    public const string TEST_ATTRIBUTE = 'PHPUnit\Framework\Attributes\Test';

    public const array BANDS = ['Sad', 'Edge', 'Happy'];

    /**
     * @return list<ClassMethod>
     */
    public static function testsOf(Class_ $class_): array
    {
        return array_values(array_filter($class_->getMethods(), self::isTest(...)));
    }

    public static function isTest(ClassMethod $classMethod): bool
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
     * @param  list<ClassMethod>  $tests
     * @return list<?string>
     */
    public static function bandsOf(array $tests): array
    {
        $bands = [];
        $currentBand = null;

        foreach ($tests as $classMethod) {
            foreach ($classMethod->getComments() as $comment) {
                $currentBand = self::headingOf($comment) ?? $currentBand;
            }

            $bands[] = $currentBand;
        }

        return $bands;
    }

    public static function headingOf(Comment $comment): ?string
    {
        $text = rtrim($comment->getText());

        foreach (self::BANDS as $band) {
            if ($text === "// {$band}") {
                return $band;
            }
        }

        return null;
    }
}
