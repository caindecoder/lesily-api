<?php

namespace Tests\Unit\Conventions;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\DataProvider;
use Conventions\PHPStan\ModelPropertyBlockRule;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Larastan\Larastan\Properties\ModelPropertyHelper;

/**
 * @extends RuleTestCase<ModelPropertyBlockRule>
 */
class ModelPropertyBlocksMatchTheSchemaTest extends RuleTestCase
{
    private const string FIXTURES = 'Tests\Unit\Conventions\Fixtures\ModelPropertyBlocks\\';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::getContainer();
    }

    public static function tearDownAfterClass(): void
    {
        HandleExceptions::flushState();

        parent::tearDownAfterClass();
    }

    // Sad
    #[Test]
    #[DataProvider('provideModelsWithAGap')]
    public function when_a_model_block_is_not_full_and_true_then_each_gap_is_flagged(string $fixture, string $finding, int $line): void
    {
        // Given a model whose block leaves out a column or relation, or says something its schema does not
        // When the rule analyses it
        // Then that one gap is reported on the model's class line
        $this->assertFlags($fixture, $finding, $line);
    }

    // Edge
    #[Test]
    public function when_a_line_is_narrower_than_its_column_then_it_passes(): void
    {
        // Given an array-cast column written as array<string, mixed>
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('NarrowerThanItsColumn');
    }

    #[Test]
    public function when_a_belongs_to_line_drops_null_over_a_not_null_key_then_it_passes(): void
    {
        // Given a belongs-to line without null over a foreign key that cannot be null
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('BelongsToWithoutNullOverANotNullKey');
    }

    #[Test]
    public function when_a_count_line_names_a_real_relation_then_it_passes(): void
    {
        // Given a read-only roles_count line beside a roles relation
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('CountOfARealRelation');
    }

    #[Test]
    public function when_a_sum_line_names_a_real_relation_and_column_then_it_passes(): void
    {
        // Given a read-only roles_sum_sort_order line beside a roles relation
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('SumOfARealRelation');
    }

    #[Test]
    public function when_a_count_line_names_a_two_word_relation_then_it_passes(): void
    {
        // Given a read-only role_assignments_count line beside a roleAssignments relation
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('CountOfATwoWordRelation');
    }

    #[Test]
    public function when_a_sum_line_names_a_column_ending_in_count_then_it_is_not_read_as_a_count(): void
    {
        // Given a read-only roles_sum_member_count line beside a roles relation
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('SumOverAColumnNamedLikeACount');
    }

    #[Test]
    public function when_a_vendor_parent_carries_the_line_then_it_passes(): void
    {
        // Given a stored-event model whose meta_data line sits on the vendor parent
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('LineFromAVendorParent');
    }

    #[Test]
    public function when_a_timestamp_line_uses_laravels_carbon_then_it_passes(): void
    {
        // Given timestamps written with Laravel's Carbon, a subclass of the one Larastan reads
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('TimestampAsLaravelsCarbon');
    }

    #[Test]
    public function when_a_timestamp_drops_null_on_a_timestamped_model_then_it_passes(): void
    {
        // Given created_at written without null on a model whose timestamps are on
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('TimestampWithoutNullWithTimestampsOn');
    }

    #[Test]
    public function when_a_relation_method_declares_no_generic_type_then_its_nullable_line_passes(): void
    {
        // Given a belongs-to method with no generic return type and a nullable line for it
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('RelationWithoutAGenericType');
    }

    #[Test]
    public function when_a_write_only_line_fits_its_column_then_it_passes(): void
    {
        // Given a column written as a write-only line of the column's type
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('WriteOnlyLine');
    }

    #[Test]
    public function when_a_class_that_is_not_a_model_has_property_lines_then_it_passes(): void
    {
        // Given a plain class with a property line
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('NotAModel');
    }

    #[Test]
    public function when_a_model_class_is_abstract_then_it_is_not_checked(): void
    {
        // Given an abstract model base with no block
        // When the rule analyses it
        // Then nothing is reported, the models below it are checked instead
        $this->assertPasses('AbstractModelBase');
    }

    #[Test]
    public function when_larastan_loads_its_rules_then_the_model_block_rule_is_among_them(): void
    {
        // Given (the project's Larastan configuration)

        // When phpstan.neon is read
        $neon = (string) file_get_contents(__DIR__.'/../../../phpstan.neon');

        // Then it registers the model block rule
        $this->assertStringContainsString('- '.ModelPropertyBlockRule::class, $neon);
    }

    // Happy
    #[Test]
    public function when_a_block_is_full_and_true_then_it_passes(): void
    {
        // Given a model whose block names every column with its type
        // When the rule analyses it
        // Then nothing is reported
        $this->assertPasses('FullAndTrueBlock');
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function provideModelsWithAGap(): array
    {
        return [
            'a column with no line' => ['ColumnWithoutALine', ' has no @property line for column $module.', 17],
            'a relation with no line' => ['RelationWithoutALine', ' has no @property-read line for relation $role.', 18],
            'a string on an enum column' => ['EnumColumnAsAString', ': @property $addon is string, but its column reads as App\Foundation\Billing\Enums\Addon.', 16],
            'null left out of a nullable column' => ['NullableColumnWithoutNull', ': @property $description leaves out null, but its column can be null.', 18],
            'null added to a column that cannot be null' => ['NotNullColumnWithNull', ': @property $code adds null, but its column cannot be null.', 18],
            'a plain int on an unsigned column' => ['UnsignedColumnAsAPlainInt', ': @property $sort_order is int, but its column reads as int<0, max>.', 21],
            'a line for no column' => ['LineForNoColumn', ': @property $title names no column or relation.', 19],
            'a count for no relation' => ['CountForNoRelation', ': @property $roles_count names no column or relation.', 19],
            'a belongs-to without null over a nullable key' => ['BelongsToWithoutNullOverANullableKey', ': @property-read $company leaves out null, but its foreign key company_id can be null.', 23],
            'a has-one without null' => ['HasOneWithoutNull', ': @property-read $role leaves out null, but its relation can be null.', 21],
            'a date without null on a nullable column' => ['DateWithoutNull', ': @property $read_at leaves out null, but its column can be null.', 20],
            'a many relation of the wrong model' => ['ManyRelationOfTheWrongModel', ': @property-read $roles is Illuminate\Database\Eloquent\Collection<int, App\Foundation\RolesPermissions\Entities\Permission>, but its relation reads as Illuminate\Database\Eloquent\Collection<int, App\Foundation\RolesPermissions\Entities\Role>.', 23],
            'a table not in the migrations' => ['TableNotInTheMigrations', ': its table permission is not in the migrations.', 18],
            'a timestamp without null with timestamps off' => ['TimestampWithoutNullWithTimestampsOff', ': @property $created_at leaves out null, but its column can be null.', 18],
            'a count written as a column' => ['CountWrittenAsAColumn', ': @property $roles_count names no column or relation.', 23],
            'null added to a relation that cannot be null' => ['RelationLineWithNull', ': @property-read $roles adds null, but its relation cannot be null.', 22],
            'a belongs-to whose foreign key is no column' => ['ForeignKeyThatIsNoColumn', ': @property-read $role names a foreign key role_id that its table permissions does not have.', 21],
            'a suffix that is no aggregate beside a real relation' => ['SuffixThatIsNoAggregate', ': @property $roles_typo names no column or relation.', 23],
            'a count of the wrong type' => ['CountOfTheWrongType', ': @property-read $roles_count is string, but its count reads as int<0, max>.', 23],
        ];
    }

    protected function assertFlags(string $fixture, string $finding, int $line): void
    {
        $this->analyse([$this->fixturePath($fixture)], [['Model '.self::FIXTURES.$fixture.$finding, $line]]);
    }

    protected function fixturePath(string $fixture): string
    {
        return __DIR__.'/Fixtures/ModelPropertyBlocks/'.$fixture.'.php';
    }

    protected function assertPasses(string $fixture): void
    {
        $this->analyse([$this->fixturePath($fixture)], []);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__.'/../../../vendor/larastan/larastan/extension.neon'];
    }

    protected function getRule(): Rule
    {
        return new ModelPropertyBlockRule(self::getContainer()->getByType(ModelPropertyHelper::class));
    }
}
