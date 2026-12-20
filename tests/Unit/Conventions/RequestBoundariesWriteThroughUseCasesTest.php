<?php

namespace Tests\Unit\Conventions;

use App\Models\User;
use PHPStan\Rules\Rule;
use Filament\Schemas\Schema;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use PHPStan\Testing\RuleTestCase;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\ImportAction;
use App\Companies\Entities\Company;
use Filament\Actions\RestoreAction;
use Filament\Actions\AssociateAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use PHPUnit\Framework\Attributes\Test;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreBulkAction;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Filament\Resources\Pages\ManageRelatedRecords;
use Conventions\PHPStan\RequestBoundaryModelWriteRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Tests\Unit\Conventions\Fixtures\RequestBoundaryModelWrites\Panel\IO\Filament\Pages\ArchiveAction;

/**
 * @extends RuleTestCase<RequestBoundaryModelWriteRule>
 */
class RequestBoundariesWriteThroughUseCasesTest extends RuleTestCase
{
    use AnalysesRuleFixtures;

    private const string WRITE = 'Request boundary writes a model: %s() on %s. Call a use case instead (coding-conventions §2.15 C, §2.29).';

    private const string STATIC_WRITE = 'Request boundary writes a model: %s::%s(). Call a use case instead (coding-conventions §2.15 C, §2.29).';

    private const string USES = "Request boundary uses Filament's record writer %s. Call a use case instead (coding-conventions §2.29).";

    private const string EXTENDS = "Request boundary extends Filament's record writer %s. Call a use case instead (coding-conventions §2.29).";

    // Sad

    #[Test, DataProvider('provideModelWriteFixtures')]
    public function when_a_boundary_calls_a_write_method_on_a_model_then_it_is_flagged(string $fixture, array $expected): void
    {
        // Given a request boundary that writes a model itself
        // When the rule analyses it
        // Then each write is reported
        $this->assertFlags($fixture, $expected);
    }

    #[Test]
    public function when_a_boundary_calls_a_write_method_on_a_model_class_then_it_is_flagged(): void
    {
        // Given a page calling each static write on a model class
        // When the rule analyses it
        // Then each call is reported
        $this->assertFlags('Panel/IO/Filament/Pages/StaticVerbs.php', [
            11 => sprintf(self::STATIC_WRITE, User::class, 'create'),
            12 => sprintf(self::STATIC_WRITE, User::class, 'forceCreate'),
            13 => sprintf(self::STATIC_WRITE, User::class, 'insert'),
            14 => sprintf(self::STATIC_WRITE, User::class, 'insertGetId'),
            15 => sprintf(self::STATIC_WRITE, User::class, 'insertOrIgnore'),
            16 => sprintf(self::STATIC_WRITE, User::class, 'updateOrInsert'),
            17 => sprintf(self::STATIC_WRITE, User::class, 'upsert'),
            18 => sprintf(self::STATIC_WRITE, User::class, 'updateOrCreate'),
            19 => sprintf(self::STATIC_WRITE, User::class, 'firstOrCreate'),
            20 => sprintf(self::STATIC_WRITE, User::class, 'destroy'),
            21 => sprintf(self::STATIC_WRITE, User::class, 'createQuietly'),
            22 => sprintf(self::STATIC_WRITE, User::class, 'forceDestroy'),
            23 => sprintf(self::STATIC_WRITE, User::class, 'truncate'),
            24 => sprintf(self::STATIC_WRITE, User::class, 'insertUsing'),
            25 => sprintf(self::STATIC_WRITE, User::class, 'insertOrIgnoreUsing'),
            26 => sprintf(self::STATIC_WRITE, User::class, 'insertOrIgnoreReturning'),
            27 => sprintf(self::STATIC_WRITE, User::class, 'createOrFirst'),
            28 => sprintf(self::STATIC_WRITE, User::class, 'incrementOrCreate'),
            29 => sprintf(self::STATIC_WRITE, User::class, 'updateFrom'),
            30 => sprintf(self::STATIC_WRITE, User::class, 'restoreOrCreate'),
            31 => sprintf(self::STATIC_WRITE, User::class, 'createOrRestore'),
            32 => sprintf(self::STATIC_WRITE, User::class, 'incrementEach'),
            33 => sprintf(self::STATIC_WRITE, User::class, 'decrementEach'),
            34 => sprintf(self::STATIC_WRITE, User::class, 'increment'),
            35 => sprintf(self::STATIC_WRITE, User::class, 'decrement'),
            36 => sprintf(self::STATIC_WRITE, User::class, 'fillAndInsert'),
            37 => sprintf(self::STATIC_WRITE, User::class, 'fillAndInsertOrIgnore'),
            38 => sprintf(self::STATIC_WRITE, User::class, 'fillAndInsertGetId'),
        ]);
    }

    #[Test, DataProvider('provideRecordWriterFixtures')]
    public function when_a_page_uses_a_filament_record_writer_then_it_is_flagged(string $fixture, array $expected): void
    {
        // Given a page using an action, a column or a form that writes its record
        // When the rule analyses it
        // Then each one is reported
        $this->assertFlags($fixture, $expected);
    }

    #[Test, DataProvider('provideRecordWriterBases')]
    public function when_a_page_extends_a_filament_record_writer_then_it_is_flagged(string $fixture, array $expected): void
    {
        // Given a page extending a class that writes records for it
        // When the rule analyses it
        // Then the class is reported
        $this->assertFlags($fixture, $expected);
    }

    // Edge

    #[Test, DataProvider('provideLookAlikeFixtures')]
    public function when_a_write_method_name_is_called_on_another_type_then_it_passes(string $fixture): void
    {
        // Given a write method's name called on something that is not a model
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses($fixture);
    }

    #[Test]
    public function when_a_write_method_name_is_called_on_a_class_that_is_not_a_model_then_it_passes(): void
    {
        // Given a static write method's name called on classes that are not models
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('Panel/IO/Filament/Pages/NonModelStatics.php');
    }

    #[Test]
    public function when_a_boundary_only_reads_models_then_it_passes(): void
    {
        // Given a page that only reads models
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('Panel/IO/Filament/Pages/ModelReads.php');
    }

    #[Test]
    public function when_the_receiver_is_not_known_to_be_a_model_then_it_passes(): void
    {
        // Given a page saving a value whose type is unknown, and one typed by an interface a model may implement
        // When the rule analyses them
        // Then nothing is reported
        $this->assertPasses('Panel/IO/Filament/Pages/MixedReceiver.php', 'Panel/IO/Filament/Pages/InterfaceReceiver.php');
    }

    #[Test, DataProvider('provideOutsideTheBoundaries')]
    public function when_a_model_write_sits_outside_the_two_boundaries_then_it_passes(string $fixture): void
    {
        // Given a model write in a file that is neither a controller nor a panel class
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses($fixture);
    }

    #[Test]
    public function when_a_page_extends_the_staff_sign_in_page_then_it_passes(): void
    {
        // Given a page extending Filament's sign-in page
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('Panel/IO/Filament/Pages/StaffSignInPage.php');
    }

    #[Test]
    public function when_a_controller_uses_a_filament_record_writer_then_it_passes(): void
    {
        // Given controllers making a Filament record action, extending a record page and saving a form's relations
        // When the rule analyses them
        // Then nothing is reported
        $this->assertPasses('Panel/IO/Http/Controllers/MakesARecordAction.php', 'Panel/IO/Http/Controllers/ExtendsEditRecord.php', 'Panel/IO/Http/Controllers/SavesRelationships.php');
    }

    #[Test]
    public function when_larastan_loads_its_rules_then_the_boundary_rule_is_among_them(): void
    {
        // Given the project's phpstan.neon

        // When it is read
        $neon = (string) file_get_contents(__DIR__.'/../../../phpstan.neon');

        // Then the boundary rule is registered
        $this->assertStringContainsString('- '.RequestBoundaryModelWriteRule::class, $neon);
    }

    // Happy

    #[Test]
    public function when_a_boundary_hands_its_command_to_a_use_case_then_it_passes(): void
    {
        // Given a thin page and a thin controller, each calling a use case
        // When the rule analyses them
        // Then nothing is reported
        $this->assertPasses('Panel/IO/Filament/Pages/ThinPage.php', 'Panel/IO/Http/Controllers/ThinController.php');
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function provideModelWriteFixtures(): array
    {
        return [
            'every write method on a model' => ['Panel/IO/Filament/Pages/InstanceVerbs.php', [
                11 => sprintf(self::WRITE, 'save', User::class),
                12 => sprintf(self::WRITE, 'update', User::class),
                13 => sprintf(self::WRITE, 'delete', User::class),
                14 => sprintf(self::WRITE, 'forceDelete', User::class),
                15 => sprintf(self::WRITE, 'restore', User::class),
                16 => sprintf(self::WRITE, 'insert', User::class),
                17 => sprintf(self::WRITE, 'insertGetId', User::class),
                18 => sprintf(self::WRITE, 'insertOrIgnore', User::class),
                19 => sprintf(self::WRITE, 'updateOrInsert', User::class),
                20 => sprintf(self::WRITE, 'upsert', User::class),
                21 => sprintf(self::WRITE, 'create', User::class),
                22 => sprintf(self::WRITE, 'forceCreate', User::class),
                23 => sprintf(self::WRITE, 'createMany', User::class),
                24 => sprintf(self::WRITE, 'saveMany', User::class),
                25 => sprintf(self::WRITE, 'push', User::class),
                26 => sprintf(self::WRITE, 'forceFill', User::class),
                27 => sprintf(self::WRITE, 'increment', User::class),
                28 => sprintf(self::WRITE, 'decrement', User::class),
                29 => sprintf(self::WRITE, 'touch', User::class),
                30 => sprintf(self::WRITE, 'updateOrCreate', User::class),
                31 => sprintf(self::WRITE, 'firstOrCreate', User::class),
                32 => sprintf(self::WRITE, 'attach', User::class),
                33 => sprintf(self::WRITE, 'detach', User::class),
                34 => sprintf(self::WRITE, 'sync', User::class),
                35 => sprintf(self::WRITE, 'syncWithoutDetaching', User::class),
                36 => sprintf(self::WRITE, 'toggle', User::class),
                37 => sprintf(self::WRITE, 'associate', User::class),
                38 => sprintf(self::WRITE, 'dissociate', User::class),
                39 => sprintf(self::WRITE, 'saveQuietly', User::class),
                40 => sprintf(self::WRITE, 'deleteOrFail', User::class),
                41 => sprintf(self::WRITE, 'SAVE', User::class),
                42 => sprintf(self::WRITE, 'truncate', User::class),
                43 => sprintf(self::WRITE, 'incrementEach', User::class),
                44 => sprintf(self::WRITE, 'decrementEach', User::class),
                45 => sprintf(self::WRITE, 'insertUsing', User::class),
                46 => sprintf(self::WRITE, 'createOrFirst', User::class),
                47 => sprintf(self::WRITE, 'incrementOrCreate', User::class),
                48 => sprintf(self::WRITE, 'saveOrIgnore', User::class),
                49 => sprintf(self::WRITE, 'updateExistingPivot', User::class),
                50 => sprintf(self::WRITE, 'syncWithPivotValues', User::class),
                51 => sprintf(self::WRITE, 'updateFrom', User::class),
                52 => sprintf(self::WRITE, 'insertOrIgnoreReturning', User::class),
                53 => sprintf(self::WRITE, 'insertOrIgnoreUsing', User::class),
                54 => sprintf(self::WRITE, 'restoreOrCreate', User::class),
                55 => sprintf(self::WRITE, 'createOrRestore', User::class),
                56 => sprintf(self::WRITE, 'touchOwners', User::class),
                57 => sprintf(self::WRITE, 'touchIfTouching', User::class),
                58 => sprintf(self::WRITE, 'forceCreateMany', User::class),
                59 => sprintf(self::WRITE, 'disassociate', User::class),
                60 => sprintf(self::WRITE, 'fillAndInsert', User::class),
                61 => sprintf(self::WRITE, 'fillAndInsertOrIgnore', User::class),
                62 => sprintf(self::WRITE, 'fillAndInsertGetId', User::class),
            ]],
            'an Eloquent query, a relation and a database query' => ['Panel/IO/Filament/Pages/WriteReceivers.php', [
                12 => sprintf(self::WRITE, 'update', Builder::class),
                13 => sprintf(self::WRITE, 'attach', BelongsToMany::class),
                14 => sprintf(self::WRITE, 'insert', QueryBuilder::class),
            ]],
            'a model that may be null' => ['Panel/IO/Filament/Pages/NullableReceiver.php', [
                11 => sprintf(self::WRITE, 'delete', User::class),
                13 => sprintf(self::WRITE, 'save', User::class),
            ]],
            'a write on every model of a collection' => ['Panel/IO/Filament/Pages/HigherOrderWrite.php', [
                15 => sprintf(self::WRITE, 'delete', User::class),
                23 => sprintf(self::WRITE, 'delete', User::class),
            ]],
            'a controller' => ['Panel/IO/Http/Controllers/SavesAModel.php', [
                11 => sprintf(self::WRITE, 'save', User::class),
                12 => sprintf(self::STATIC_WRITE, User::class, 'create'),
            ]],
            'a component under the panel folder' => ['Panel/IO/Filament/Components/SavesAModel.php', [
                11 => sprintf(self::WRITE, 'save', User::class),
            ]],
            'a write inside an action closure' => ['Panel/IO/Filament/Pages/ClosureWrite.php', [
                12 => sprintf(self::WRITE, 'update', Company::class),
            ]],
        ];
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function provideRecordWriterFixtures(): array
    {
        return [
            'every record action' => ['Panel/IO/Filament/Pages/RecordActions.php', [
                26 => sprintf(self::USES, CreateAction::class),
                27 => sprintf(self::USES, EditAction::class),
                28 => sprintf(self::USES, DeleteAction::class),
                29 => sprintf(self::USES, DeleteBulkAction::class),
                30 => sprintf(self::USES, ForceDeleteAction::class),
                31 => sprintf(self::USES, ForceDeleteBulkAction::class),
                32 => sprintf(self::USES, RestoreAction::class),
                33 => sprintf(self::USES, RestoreBulkAction::class),
                34 => sprintf(self::USES, ReplicateAction::class),
                35 => sprintf(self::USES, AttachAction::class),
                36 => sprintf(self::USES, DetachAction::class),
                37 => sprintf(self::USES, DetachBulkAction::class),
                38 => sprintf(self::USES, AssociateAction::class),
                39 => sprintf(self::USES, DissociateAction::class),
                40 => sprintf(self::USES, DissociateBulkAction::class),
                41 => sprintf(self::USES, ImportAction::class),
            ]],
            'a record action made with new' => ['Panel/IO/Filament/Pages/NewRecordAction.php', [
                11 => sprintf(self::USES, DeleteAction::class),
            ]],
            'a subclass of a record action' => ['Panel/IO/Filament/Pages/RecordActionSubclass.php', [
                9 => sprintf(self::USES, ArchiveAction::class),
            ]],
            'every editable column' => ['Panel/IO/Filament/Pages/EditableColumns.php', [
                14 => sprintf(self::USES, ToggleColumn::class),
                15 => sprintf(self::USES, TextInputColumn::class),
                16 => sprintf(self::USES, CheckboxColumn::class),
                17 => sprintf(self::USES, SelectColumn::class),
            ]],
            'a form saving its relations' => ['Panel/IO/Filament/Pages/SavesRelationships.php', [
                11 => sprintf(self::WRITE, 'saveRelationships', Schema::class),
            ]],
            'an anonymous subclass of a record action' => ['Panel/IO/Filament/Pages/AnonymousRecordAction.php', [
                11 => sprintf(self::USES, DeleteAction::class),
            ]],
            'a record action made in capitals' => ['Panel/IO/Filament/Pages/UpperCaseMake.php', [
                11 => sprintf(self::USES, DeleteAction::class),
            ]],
        ];
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function provideRecordWriterBases(): array
    {
        return [
            'a page extending Resource' => ['Panel/IO/Filament/Pages/ExtendsResource.php', [
                7 => sprintf(self::EXTENDS, Resource::class),
            ]],
            'a page extending CreateRecord' => ['Panel/IO/Filament/Pages/ExtendsCreateRecord.php', [
                7 => sprintf(self::EXTENDS, CreateRecord::class),
            ]],
            'a page extending EditRecord' => ['Panel/IO/Filament/Pages/ExtendsEditRecord.php', [
                7 => sprintf(self::EXTENDS, EditRecord::class),
            ]],
            'a page extending ManageRecords' => ['Panel/IO/Filament/Pages/ExtendsManageRecords.php', [
                7 => sprintf(self::EXTENDS, ManageRecords::class),
            ]],
            'a page extending ManageRelatedRecords' => ['Panel/IO/Filament/Pages/ExtendsManageRelatedRecords.php', [
                7 => sprintf(self::EXTENDS, ManageRelatedRecords::class),
            ]],
            'a page extending RelationManager' => ['Panel/IO/Filament/Pages/ExtendsRelationManager.php', [
                7 => sprintf(self::EXTENDS, RelationManager::class),
            ]],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideLookAlikeFixtures(): array
    {
        return [
            'a filter switch' => ['Panel/IO/Filament/Pages/FilterToggle.php'],
            'a form fill and a collection push' => ['Panel/IO/Filament/Pages/FillAndPush.php'],
            'a save method of the page itself' => ['Panel/IO/Filament/Pages/OwnSaveMethod.php'],
            'a new object that is no record writer' => ['Panel/IO/Filament/Pages/NewPlainObject.php'],
            'a write on every item of a collection that holds no models' => ['Panel/IO/Filament/Pages/HigherOrderNonModel.php'],
            'a method or class named at run time' => ['Panel/IO/Filament/Pages/DynamicNames.php'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideOutsideTheBoundaries(): array
    {
        return [
            'an interactor' => ['Panel/UseCases/Interactors/SavesAModel.php'],
            'a sibling of the panel folder' => ['Panel/IO/FilamentX/SavesAModel.php'],
            'an HTTP resource' => ['Panel/IO/Http/Resources/SavesAModel.php'],
            'a sibling of the controllers folder' => ['Panel/IO/Http/ControllersX/SavesAModel.php'],
            'a folder whose name ends in IO' => ['Panel/XIO/Filament/SavesAModel.php'],
        ];
    }

    protected function getRule(): Rule
    {
        return new RequestBoundaryModelWriteRule;
    }

    protected function fixtureFolder(): string
    {
        return 'RequestBoundaryModelWrites';
    }
}
