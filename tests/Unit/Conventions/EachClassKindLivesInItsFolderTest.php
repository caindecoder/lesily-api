<?php

namespace Tests\Unit\Conventions;

use Arkitect\Rules\Violation;
use Arkitect\Rules\Violations;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Conventions\Arkitect\LesilyArchitecture;
use PHPUnit\Framework\Attributes\DataProvider;

class EachClassKindLivesInItsFolderTest extends TestCase
{
    use ChecksTheArchitecture;

    // Sad

    #[Test, DataProvider('provideMisplacedKinds')]
    public function when_a_class_of_a_kind_sits_outside_its_folder_then_it_is_reported(string $fixtureFolder, string $class, string $folder): void
    {
        // Given a class of a known kind outside the folder its kind lives in

        // When
        $violations = $this->breachesIn($fixtureFolder);

        // Then
        $this->assertHeldOutsideItsFolder($violations, self::FIXTURES."\\{$fixtureFolder}\\{$class}", self::FIXTURES."\\{$fixtureFolder}\\Billing\\{$folder}");
    }

    #[Test, DataProvider('provideKindsThroughAParent')]
    public function when_a_class_reaches_its_kind_through_a_parent_then_it_is_still_held_to_its_folder(string $fixtureFolder, string $class, string $folder): void
    {
        // Given a class whose kind comes from a parent of its own, outside the kind's folder

        // When
        $violations = $this->breachesIn($fixtureFolder);

        // Then
        $this->assertHeldOutsideItsFolder($violations, self::FIXTURES."\\{$fixtureFolder}\\{$class}", self::FIXTURES."\\{$fixtureFolder}\\Billing\\{$folder}");
    }

    // Edge

    #[Test]
    public function when_a_data_class_is_not_named_as_a_command_then_it_may_live_anywhere(): void
    {
        // Given a list item under Values that extends Data, as a command does

        // When
        $violations = $this->breachesIn('DataNotNamedAsACommand');

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test]
    public function when_a_class_named_as_a_command_is_no_data_class_then_it_may_live_anywhere(): void
    {
        // Given a plain class under Values whose name ends in Command

        // When
        $violations = $this->breachesIn('PlainCommandInValues');

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test]
    public function when_the_laravel_base_controller_is_checked_then_it_is_excepted(): void
    {
        // Given the application's classes, Laravel's base controller among them

        // When
        $violations = $this->breachesOfTheApp();

        // Then
        $this->assertExceptedFromTheLaw($violations, self::APP.'\Http\Controllers\Controller');
    }

    // Happy

    #[Test]
    public function when_each_kind_sits_in_its_folder_then_nothing_is_reported(): void
    {
        // Given one class of every kind, each in its own folder

        // When
        $violations = $this->breachesIn('KindsInPlace');

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test]
    public function when_the_app_is_checked_then_every_kind_sits_in_its_folder(): void
    {
        // Given the application's own classes

        // When
        $violations = $this->breachesOfTheApp();

        // Then
        $this->assertNoKindOutsideItsFolder($violations);
    }

    #[Test, DataProvider('provideKindFloors')]
    public function when_the_app_is_read_then_each_kind_selects_at_least_its_floor(string $kind, int $floor): void
    {
        // Given the application's own classes and one kind's selectors

        // When
        $selected = $this->selectedBy(...LesilyArchitecture::placements(self::APP, LesilyArchitecture::MODULES)[$kind][0]);

        // Then
        $this->assertGreaterThanOrEqual($floor, $selected);
    }

    /** @return array<string, array{string, string, string}> */
    public static function provideMisplacedKinds(): array
    {
        return [
            'an interactor in IO' => ['InteractorInIo', 'Billing\IO\IssueInvoiceInteractor', 'UseCases\Interactors'],
            'a command in values' => ['CommandInValues', 'Billing\Values\IssueInvoiceCommand', 'UseCases\Commands'],
            'a controller in use cases' => ['ControllerInUseCases', 'Billing\UseCases\InvoicesController', 'IO\Http\Controllers'],
            'a resource in use cases' => ['ResourceInUseCases', 'Billing\UseCases\InvoiceResource', 'IO\Http\Resources'],
            'a projector in reactors' => ['ProjectorInReactors', 'Billing\Reactors\InvoiceProjector', 'Projectors'],
            'a reactor in projectors' => ['ReactorInProjectors', 'Billing\Projectors\InvoiceReactor', 'Reactors'],
            'a console command in use cases' => ['ConsoleCommandInUseCases', 'Billing\UseCases\Console\ExpireInvoices', 'IO\Console'],
            'a resource named as the base controller' => ['BaseControllerAsAResource', 'Http\Controllers\Controller', 'IO\Http\Resources'],
            'an interactor in a use-case folder under IO' => ['InteractorUnderIo', 'Billing\IO\UseCases\Interactors\IssueInvoiceInteractor', 'UseCases\Interactors'],
        ];
    }

    protected function assertHeldOutsideItsFolder(Violations $violations, string $class, string $folder): void
    {
        $this->assertBreaksTheLaw($violations, $class, self::RESIDES_IN.$folder);
        $this->assertBreaksTheLaw($violations, $class, LesilyArchitecture::IN_THEIR_OWN_FOLDER);
    }

    /** @return array<string, array{string, string, string}> */
    public static function provideKindsThroughAParent(): array
    {
        return [
            'a console command through an abstract base' => ['ConsoleCommandThroughABase', 'Billing\UseCases\Console\ExpireInvoices', 'IO\Console'],
            'a command through a parent command' => ['CommandThroughAParent', 'Billing\Values\IssueInvoiceCommand', 'UseCases\Commands'],
            'a resource through a base resource' => ['ResourceThroughABase', 'Billing\UseCases\InvoiceResource', 'IO\Http\Resources'],
        ];
    }

    protected function assertExceptedFromTheLaw(Violations $violations, string $class): void
    {
        $this->assertGreaterThan(0, $this->classFilesRead, 'no class file was read');
        $this->assertTrue(class_exists($class), "{$class} does not exist");
        $this->assertNotContains($class, array_map(fn (Violation $violation): string => $violation->getFqcn(), $violations->toArray()));
    }

    protected function assertNoKindOutsideItsFolder(Violations $violations): void
    {
        $misplaced = array_filter($violations->toArray(), fn (Violation $violation): bool => str_contains($violation->getError(), LesilyArchitecture::IN_THEIR_OWN_FOLDER));

        $this->assertGreaterThan(0, $this->classFilesRead, 'no class file was read');
        $this->assertSame([], array_map(fn (Violation $violation): string => $violation->getFqcn(), array_values($misplaced)));
    }

    /** @return array<string, array{string, int}> */
    public static function provideKindFloors(): array
    {
        return [
            'interactors' => ['interactors', 80],
            'commands' => ['commands', 80],
            'controllers' => ['controllers', 40],
            'resources' => ['resources', 35],
            'projectors' => ['projectors', 12],
            'reactors' => ['reactors', 10],
            'console commands' => ['console commands', 6],
        ];
    }
}
