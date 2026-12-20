<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PHPStan\Type\Type;
use PHPStan\Rules\Rule;
use Illuminate\Support\Str;
use PHPStan\Analyser\Scope;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Node\InClassNode;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use PHPStan\Type\IntegerRangeType;
use PHPStan\PhpDoc\Tag\PropertyTag;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\IdentifierRuleError;
use Illuminate\Database\Eloquent\Model;
use PHPStan\Reflection\ClassReflection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Larastan\Larastan\Properties\ModelPropertyHelper;

/**
 * Coding-conventions §2.5: a model's block names every column and relation, each
 * with the type Larastan reads from the migrations, the casts and the relation method.
 *
 * @implements Rule<InClassNode>
 */
class ModelPropertyBlockRule implements Rule
{
    protected const string AGGREGATE = '/^(?<relation>.+?)_(?<aggregate>count|exists|(sum|avg|min|max)_.+)$/';

    public function __construct(protected ModelPropertyHelper $modelPropertyHelper) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $classReflection = $node->getClassReflection();
        if (! $classReflection->is(Model::class) || $classReflection->isAbstract()) {
            return [];
        }

        /** @var Model $model */
        $model = $classReflection->getNativeReflection()->newInstanceWithoutConstructor();
        $columns = $this->modelPropertyHelper->getDatabasePropertyNames($classReflection);
        if ($columns === []) {
            return [$this->finding($classReflection, ": its table {$model->getTable()} is not in the migrations.")];
        }

        $relationTypes = $this->relationTypesOf($classReflection);

        return [
            ...$this->missingLines($classReflection, $columns, $relationTypes),
            ...$this->untrueLines($classReflection, $model, $relationTypes),
        ];
    }

    /**
     * @return array<string, Type>
     */
    protected function relationTypesOf(ClassReflection $classReflection): array
    {
        $relationTypes = [];
        foreach ($classReflection->getNativeReflection()->getMethods() as $reflectionMethod) {
            if ($reflectionMethod->getNumberOfRequiredParameters() > 0 || $reflectionMethod->getDeclaringClass()->getName() === Model::class) {
                continue;
            }
            $returnType = $classReflection->getNativeMethod($reflectionMethod->getName())->getVariants()[0]->getReturnType();
            if ((new ObjectType(Relation::class))->isSuperTypeOf($returnType)->yes()) {
                $relationTypes[$reflectionMethod->getName()] = $returnType;
            }
        }

        return $relationTypes;
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, Type>  $relationTypes
     * @return list<IdentifierRuleError>
     */
    protected function missingLines(ClassReflection $classReflection, array $columns, array $relationTypes): array
    {
        $ruleErrors = [];
        foreach ($columns as $column) {
            if (! $this->hasLine($classReflection, $column)) {
                $ruleErrors[] = $this->finding($classReflection, " has no @property line for column \${$column}.");
            }
        }
        foreach (array_keys($relationTypes) as $relationName) {
            if (! $this->hasLine($classReflection, $relationName)) {
                $ruleErrors[] = $this->finding($classReflection, " has no @property-read line for relation \${$relationName}.");
            }
        }

        return $ruleErrors;
    }

    protected function hasLine(ClassReflection $classReflection, string $name): bool
    {
        foreach ([$classReflection, ...$classReflection->getAncestors()] as $declaringClassReflection) {
            if (array_key_exists($name, $declaringClassReflection->getPropertyTags())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, Type>  $relationTypes
     * @return list<IdentifierRuleError>
     */
    protected function untrueLines(ClassReflection $classReflection, Model $model, array $relationTypes): array
    {
        $ruleErrors = [];
        foreach ($classReflection->getPropertyTags() as $name => $propertyTag) {
            $finding = match (true) {
                $this->modelPropertyHelper->hasDatabaseProperty($model->getTable(), $name) => $this->columnFinding($classReflection, $model, $name),
                array_key_exists($name, $relationTypes) => $this->relationFinding($classReflection, $model, $name),
                $this->isAggregate($name, $propertyTag, $relationTypes) => $this->aggregateFinding($classReflection, $name),
                default => ": @property \${$name} names no column or relation.",
            };
            if ($finding !== null) {
                $ruleErrors[] = $this->finding($classReflection, $finding);
            }
        }

        return $ruleErrors;
    }

    protected function columnFinding(ClassReflection $classReflection, Model $model, string $column): ?string
    {
        $writtenType = $this->writtenType($classReflection, $column);
        $inferredType = $this->modelPropertyHelper->getDatabaseProperty($classReflection, $column)->getReadableType();
        $mayLeaveOutNull = $model->usesTimestamps() && in_array($column, [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()], true);

        return $this->typeFinding("@property \${$column}", [$writtenType, $inferredType], 'column')
            ?? $this->nullFinding("@property \${$column}", [$writtenType, $inferredType], $mayLeaveOutNull ? null : 'its column can be null');
    }

    protected function relationFinding(ClassReflection $classReflection, Model $model, string $relationName): ?string
    {
        $writtenType = $this->writtenType($classReflection, $relationName);
        $returnType = $classReflection->getNativeMethod($relationName)->getVariants()[0]->getReturnType();
        $inferredType = $returnType->getTemplateType(Relation::class, 'TResult');

        $relation = $model->{$relationName}();
        if ($relation instanceof BelongsTo && ! $this->modelPropertyHelper->hasDatabaseProperty($model->getTable(), $relation->getForeignKeyName())) {
            return ": @property-read \${$relationName} names a foreign key {$relation->getForeignKeyName()} that its table {$model->getTable()} does not have.";
        }

        return $this->typeFinding("@property-read \${$relationName}", [$writtenType, $inferredType], 'relation')
            ?? $this->nullFinding("@property-read \${$relationName}", [$writtenType, $inferredType], $this->nullReasonOf($classReflection, $relation));
    }

    protected function aggregateFinding(ClassReflection $classReflection, string $name): ?string
    {
        preg_match(self::AGGREGATE, $name, $matches);
        if (($matches['aggregate'] ?? null) !== 'count') {
            return null;
        }

        return $this->typeFinding("@property-read \${$name}", [$this->writtenType($classReflection, $name), IntegerRangeType::createAllGreaterThanOrEqualTo(0)], 'count');
    }

    /**
     * @param  Relation<Model, Model, mixed>  $relation
     */
    protected function nullReasonOf(ClassReflection $classReflection, Relation $relation): ?string
    {
        if (! $relation instanceof BelongsTo) {
            return 'its relation can be null';
        }
        $foreignKey = $relation->getForeignKeyName();
        $keyType = $this->modelPropertyHelper->getDatabaseProperty($classReflection, $foreignKey)->getReadableType();

        return TypeCombinator::containsNull($keyType) ? "its foreign key {$foreignKey} can be null" : null;
    }

    /**
     * @param  array{Type, Type}  $types  the written type, then the one Larastan reads
     */
    protected function typeFinding(string $line, array $types, string $source): ?string
    {
        [$writtenType, $inferredType] = $types;
        if (TypeCombinator::removeNull($inferredType)->isSuperTypeOf(TypeCombinator::removeNull($writtenType))->yes()) {
            return null;
        }

        return ": {$line} is {$writtenType->describe(VerbosityLevel::precise())}, but its {$source} reads as {$inferredType->describe(VerbosityLevel::precise())}.";
    }

    /**
     * @param  array{Type, Type}  $types  the written type, then the one Larastan reads
     */
    protected function nullFinding(string $line, array $types, ?string $nullReason): ?string
    {
        [$writtenType, $inferredType] = $types;
        $writtenHasNull = TypeCombinator::containsNull($writtenType);
        $inferredHasNull = TypeCombinator::containsNull($inferredType);
        if ($inferredHasNull && ! $writtenHasNull && $nullReason !== null) {
            return ": {$line} leaves out null, but {$nullReason}.";
        }
        if ($writtenHasNull && ! $inferredHasNull) {
            return ': '.$line.' adds null, but its '.(str_starts_with($line, '@property-read') ? 'relation' : 'column').' cannot be null.';
        }

        return null;
    }

    /**
     * @param  array<string, Type>  $relationTypes
     */
    protected function isAggregate(string $name, PropertyTag $propertyTag, array $relationTypes): bool
    {
        if ($propertyTag->isWritable() || preg_match(self::AGGREGATE, $name, $matches) !== 1) {
            return false;
        }

        return array_key_exists(Str::camel($matches['relation']), $relationTypes);
    }

    protected function writtenType(ClassReflection $classReflection, string $name): Type
    {
        $propertyTag = $classReflection->getPropertyTags()[$name];

        return $propertyTag->getReadableType() ?? $propertyTag->getWritableType() ?? new MixedType;
    }

    protected function finding(ClassReflection $classReflection, string $finding): IdentifierRuleError
    {
        return RuleErrorBuilder::message('Model '.$classReflection->getName().$finding)
            ->identifier('lesily.modelPropertyBlock')
            ->build();
    }
}
