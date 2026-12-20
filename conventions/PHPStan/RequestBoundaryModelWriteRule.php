<?php

namespace Conventions\PHPStan;

use PhpParser\Node;
use PHPStan\Type\Type;
use PHPStan\Rules\Rule;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use Filament\Schemas\Schema;
use PHPStan\Type\ObjectType;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Class_;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use PHPStan\Type\TypeCombinator;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RestoreAction;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Rules\RuleErrorBuilder;
use Filament\Actions\AssociateAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use PHPStan\Rules\IdentifierRuleError;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreBulkAction;
use Illuminate\Database\Eloquent\Model;
use Filament\Resources\Pages\EditRecord;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\ToggleColumn;
use Illuminate\Database\Eloquent\Builder;
use Filament\Actions\DissociateBulkAction;
use Filament\Resources\Pages\CreateRecord;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Resources\Pages\ManageRelatedRecords;
use Illuminate\Support\HigherOrderCollectionProxy;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Filament\Resources\RelationManagers\RelationManager;

/**
 * @implements Rule<Node>
 */
class RequestBoundaryModelWriteRule implements Rule
{
    protected const array INSTANCE_WRITES = [
        'save', 'update', 'delete', 'forcedelete', 'restore', 'insert', 'insertgetid', 'insertorignore',
        'updateorinsert', 'upsert', 'create', 'forcecreate', 'createmany', 'savemany', 'push', 'forcefill',
        'increment', 'decrement', 'touch', 'updateorcreate', 'firstorcreate', 'attach', 'detach', 'sync',
        'syncwithoutdetaching', 'toggle', 'associate', 'dissociate', 'truncate', 'incrementeach', 'decrementeach',
        'insertusing', 'createorfirst', 'incrementorcreate', 'saveorignore', 'updateexistingpivot',
        'syncwithpivotvalues', 'updatefrom', 'insertorignorereturning', 'insertorignoreusing', 'restoreorcreate',
        'createorrestore', 'touchowners', 'touchiftouching', 'forcecreatemany', 'disassociate', 'fillandinsert',
        'fillandinsertorignore', 'fillandinsertgetid',
    ];

    protected const array STATIC_WRITES = [
        'create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'updateorinsert', 'upsert',
        'updateorcreate', 'firstorcreate', 'destroy', 'forcedestroy', 'truncate', 'insertusing',
        'insertorignoreusing', 'insertorignorereturning', 'createorfirst', 'incrementorcreate', 'updatefrom',
        'restoreorcreate', 'createorrestore', 'incrementeach', 'decrementeach', 'increment', 'decrement',
        'fillandinsert', 'fillandinsertorignore', 'fillandinsertgetid',
    ];

    protected const array WRITE_RECEIVERS = [Model::class, Builder::class, Relation::class, QueryBuilder::class];

    protected const array RECORD_WRITERS = [
        CreateAction::class, EditAction::class, DeleteAction::class, DeleteBulkAction::class,
        ForceDeleteAction::class, ForceDeleteBulkAction::class, RestoreAction::class, RestoreBulkAction::class,
        ReplicateAction::class, AttachAction::class, DetachAction::class, DetachBulkAction::class,
        AssociateAction::class, DissociateAction::class, DissociateBulkAction::class, ImportAction::class,
        ToggleColumn::class, TextInputColumn::class, CheckboxColumn::class, SelectColumn::class,
    ];

    protected const array RECORD_WRITER_BASES = [
        Resource::class, CreateRecord::class, EditRecord::class, ManageRecords::class,
        ManageRelatedRecords::class, RelationManager::class,
    ];

    protected const string WRITE = 'Request boundary writes a model: %s() on %s. Call a use case instead (coding-conventions §2.15 C, §2.29).';

    protected const string STATIC_WRITE = 'Request boundary writes a model: %s::%s(). Call a use case instead (coding-conventions §2.15 C, §2.29).';

    protected const string USES = "Request boundary uses Filament's record writer %s. Call a use case instead (coding-conventions §2.29).";

    protected const string EXTENDS = "Request boundary extends Filament's record writer %s. Call a use case instead (coding-conventions §2.29).";

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $path = str_replace('\\', '/', $scope->getFile());
        $isPanel = str_contains($path, '/IO/Filament/');
        if (! $isPanel && ! str_contains($path, '/IO/Http/Controllers/')) {
            return [];
        }

        $message = match (true) {
            $node instanceof MethodCall => $this->instanceWrite($node, $scope, $isPanel),
            $node instanceof StaticCall => $this->staticWrite($node, $scope, $isPanel),
            $node instanceof New_ && $isPanel => $this->newRecordWriter($node, $scope),
            $node instanceof Class_ && $isPanel => $this->extendedRecordWriter($node, $scope),
            default => null,
        };

        return $message === null ? [] : [$this->error($message)];
    }

    protected function instanceWrite(MethodCall $methodCall, Scope $scope, bool $isPanel): ?string
    {
        if (! $methodCall->name instanceof Identifier) {
            return null;
        }
        $method = $methodCall->name->toString();
        $type = TypeCombinator::removeNull($scope->getType($methodCall->var));
        if ($isPanel && strtolower($method) === 'saverelationships' && $this->isA($type, Schema::class)) {
            return sprintf(self::WRITE, $method, Schema::class);
        }
        if (! $this->isWrite($method, self::INSTANCE_WRITES, ['quietly', 'orfail'])) {
            return null;
        }
        $receiver = $this->writeReceiver($type);

        return $receiver === null ? null : sprintf(self::WRITE, $method, $receiver);
    }

    protected function staticWrite(StaticCall $staticCall, Scope $scope, bool $isPanel): ?string
    {
        if (! $staticCall->class instanceof Name || ! $staticCall->name instanceof Identifier) {
            return null;
        }
        $class = $scope->resolveName($staticCall->class);
        $method = $staticCall->name->toString();
        if ($this->isWrite($method, self::STATIC_WRITES, ['quietly']) && $this->isA(new ObjectType($class), Model::class)) {
            return sprintf(self::STATIC_WRITE, $class, $method);
        }
        if ($isPanel && strtolower($method) === 'make' && $this->isAnyOf($class, self::RECORD_WRITERS)) {
            return sprintf(self::USES, $class);
        }

        return null;
    }

    protected function newRecordWriter(New_ $new_, Scope $scope): ?string
    {
        $name = $new_->class instanceof Class_ ? $new_->class->extends : $new_->class;
        if (! $name instanceof Name) {
            return null;
        }
        $class = $scope->resolveName($name);

        return $this->isAnyOf($class, self::RECORD_WRITERS) ? sprintf(self::USES, $class) : null;
    }

    protected function extendedRecordWriter(Class_ $class_, Scope $scope): ?string
    {
        if ($class_->extends === null) {
            return null;
        }
        $parent = $scope->resolveName($class_->extends);

        return $this->isAnyOf($parent, self::RECORD_WRITER_BASES) ? sprintf(self::EXTENDS, $parent) : null;
    }

    /**
     * @param  list<string>  $writes
     * @param  list<string>  $suffixes
     */
    protected function isWrite(string $method, array $writes, array $suffixes): bool
    {
        $name = strtolower($method);
        foreach ($suffixes as $suffix) {
            if (str_ends_with($name, $suffix)) {
                $name = substr($name, 0, -strlen($suffix));
            }
        }

        return in_array($name, $writes, true);
    }

    protected function writeReceiver(Type $type): ?string
    {
        if ($this->isA($type, HigherOrderCollectionProxy::class)) {
            $valueType = TypeCombinator::removeNull($type->getTemplateType(HigherOrderCollectionProxy::class, 'TValue'));

            return $this->isA($valueType, Model::class) ? $valueType->getObjectClassNames()[0] : null;
        }
        foreach (self::WRITE_RECEIVERS as $receiver) {
            if ($this->isA($type, $receiver)) {
                return $type->getObjectClassNames()[0];
            }
        }

        return null;
    }

    /**
     * @param  list<class-string>  $classes
     */
    protected function isAnyOf(string $class, array $classes): bool
    {
        foreach ($classes as $candidate) {
            if ($this->isA(new ObjectType($class), $candidate)) {
                return true;
            }
        }

        return false;
    }

    protected function isA(Type $type, string $class): bool
    {
        return (new ObjectType($class))->isSuperTypeOf($type)->yes();
    }

    protected function error(string $message): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('lesily.requestBoundaryModelWrite')->build();
    }
}
