<?php

namespace Tests\Unit\Conventions;

use PHPUnit\Framework\TestCase;
use Arkitect\Expression\Expression;
use PHPUnit\Framework\Attributes\Test;
use Conventions\Arkitect\LesilyArchitecture;
use PHPUnit\Framework\Attributes\DataProvider;
use Arkitect\Expression\ForClasses\NotResideInTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;

class InnerLayersNeverDependOnOuterOnesTest extends TestCase
{
    use ChecksTheArchitecture;

    // Sad

    #[Test, DataProvider('provideOutwardDependencies')]
    public function when_a_class_depends_on_a_layer_outside_its_own_then_it_is_reported(string $fixtureFolder, string $class, string $dependency): void
    {
        // Given a class in an inner layer that names a class of an outer one

        // When
        $violations = $this->breachesIn($fixtureFolder);

        // Then
        $this->assertBreaksTheLaw($violations, self::FIXTURES."\\{$fixtureFolder}\\Billing\\{$class}", self::DEPENDS_ON.self::FIXTURES."\\{$fixtureFolder}\\{$dependency}");
    }

    #[Test, DataProvider('provideOtherWaysToNameAClass')]
    public function when_an_outer_class_is_named_another_way_than_an_import_then_it_is_still_reported(string $fixtureFolder): void
    {
        // Given a use case that names an IO class without a plain import and type

        // When
        $violations = $this->breachesIn($fixtureFolder);

        // Then
        $this->assertBreaksTheLaw($violations, self::FIXTURES."\\{$fixtureFolder}\\Billing\\UseCases\\Interactors\\IssueInvoiceInteractor", self::DEPENDS_ON.self::FIXTURES."\\{$fixtureFolder}\\Billing\\IO\\Http\\Resources\\InvoiceResource");
    }

    #[Test, DataProvider('provideUnmappedClasses')]
    public function when_a_class_sits_in_no_layer_then_it_is_reported(string $fixtureFolder, string $class): void
    {
        // Given a class in a folder the layers do not name

        // When
        $violations = $this->breachesIn($fixtureFolder);

        // Then
        $this->assertBreaksTheLaw($violations, self::FIXTURES."\\{$fixtureFolder}\\{$class}", self::RESIDES_IN);
    }

    // Edge

    #[Test]
    public function when_a_service_provider_depends_on_any_layer_then_it_is_not_checked(): void
    {
        // Given a module's service provider that names a use case and an IO class

        // When
        $violations = $this->breachesIn('WiringOutsideTheLaw');

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test]
    public function when_a_foundation_http_class_depends_on_io_then_it_counts_as_io(): void
    {
        // Given an exception under Foundation\Http, which is IO, naming an IO class

        // When
        $violations = $this->breachesIn('FoundationHttpOnIo');

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test]
    public function when_an_io_class_in_an_enums_folder_names_io_then_nothing_is_reported(): void
    {
        // Given an enum under a module's IO, which is IO, naming an IO controller

        // When
        $violations = $this->breachesIn('IoEnumOnIo');

        // Then
        $this->assertNothingBreaks($violations);
    }

    // Happy

    #[Test, DataProvider('provideInwardDependencies')]
    public function when_a_class_depends_inward_or_within_its_layer_then_nothing_is_reported(string $fixtureFolder): void
    {
        // Given a class that names a class of its own layer or of an inner one

        // When
        $violations = $this->breachesIn($fixtureFolder);

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test]
    public function when_the_app_is_checked_then_nothing_depends_outward(): void
    {
        // Given the application's own classes

        // When
        $violations = $this->breachesOfTheApp();

        // Then
        $this->assertNothingBreaks($violations);
    }

    #[Test, DataProvider('provideLayerFloors')]
    public function when_the_app_is_read_then_each_layer_holds_at_least_its_floor(array $selectors, int $floor): void
    {
        // Given the application's own classes and one layer's namespaces

        // When
        $selected = $this->selectedBy(...$selectors);

        // Then
        $this->assertGreaterThanOrEqual($floor, $selected);
    }

    #[Test]
    public function when_the_app_is_read_then_every_class_sits_in_a_layer_or_the_wiring(): void
    {
        // Given the application's own classes, the wiring left out

        // When
        $unmapped = $this->selectedBy(new NotResideInTheseNamespaces(...LesilyArchitecture::entities(self::APP, LesilyArchitecture::MODULES), ...LesilyArchitecture::useCases(self::APP, LesilyArchitecture::MODULES), ...LesilyArchitecture::io(self::APP, LesilyArchitecture::MODULES), ...LesilyArchitecture::wiring(self::APP, LesilyArchitecture::MODULES)));

        // Then
        $this->assertNoClassUnmapped($unmapped);
    }

    /** @return array<string, array{string, string, string}> */
    public static function provideOutwardDependencies(): array
    {
        return [
            'an entity on a use case' => ['EntityOnUseCase', 'Entities\Invoice', 'Billing\UseCases\Interactors\IssueInvoiceInteractor'],
            'an entity on IO' => ['EntityOnIo', 'Entities\Invoice', 'Billing\IO\Http\Controllers\InvoicesController'],
            'an event on a use case' => ['EventOnUseCase', 'Events\InvoiceIssued', 'Billing\UseCases\Interactors\IssueInvoiceInteractor'],
            'an enum on IO' => ['EnumOnIo', 'Enums\InvoiceStatus', 'Billing\IO\Http\Controllers\InvoicesController'],
            'an enum on a use case' => ['EnumOnUseCase', 'Enums\InvoiceStatus', 'Billing\UseCases\Interactors\IssueInvoiceInteractor'],
            'a use case on IO' => ['UseCaseOnIo', 'UseCases\Interactors\IssueInvoiceInteractor', 'Billing\IO\Http\Resources\InvoiceResource'],
            'an aggregate on IO' => ['AggregateOnIo', 'Aggregates\Invoice', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a projector on IO' => ['ProjectorOnIo', 'Projectors\InvoiceProjector', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a reactor on IO' => ['ReactorOnIo', 'Reactors\InvoiceReactor', 'Billing\IO\Http\Resources\InvoiceResource'],
            'an exception on IO' => ['ExceptionOnIo', 'Exceptions\InvoiceNotIssuedException', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a notification on IO' => ['NotificationOnIo', 'Notifications\InvoiceIssuedNotification', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a mail on IO' => ['MailOnIo', 'Mail\InvoiceMail', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a service on IO' => ['ServiceOnIo', 'Services\InvoiceNumbering', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a value on IO' => ['ValueOnIo', 'Values\InvoiceLine', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a listener on IO' => ['ListenerOnIo', 'Listeners\NoteInvoiceViews', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a two-step class on IO' => ['TotpOnIo', 'Totp\InvoiceCode', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a support class on IO' => ['SupportOnIo', 'Support\InvoiceNames', 'Billing\IO\Http\Resources\InvoiceResource'],
            'an action on IO' => ['ActionOnIo', 'Actions\CheckInvoices', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a channel on IO' => ['ChannelOnIo', 'Channels\InvoiceChannel', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a use case on the HTTP foundation' => ['UseCaseOnFoundationHttp', 'UseCases\Interactors\IssueInvoiceInteractor', 'Foundation\Http\Exceptions\RoleInsufficientException'],
            'a use case on the base controller' => ['UseCaseOnTheBaseController', 'UseCases\Interactors\IssueInvoiceInteractor', 'Http\Controllers\Controller'],
            'an entity on an enum under IO' => ['EntityOnAnIoEnum', 'Entities\Invoice', 'Billing\IO\Http\Enums\InvoiceSort'],
            'a use case in a subfolder named IO' => ['UseCaseWithAnIoSubfolder', 'UseCases\IO\InvoiceFormat', 'Billing\IO\Http\Resources\InvoiceResource'],
            'a use case in a folder ending in Providers' => ['ProvidersFolderNotWiring', 'UseCases\DataProviders\InvoiceSource', 'Billing\IO\Http\Resources\InvoiceResource'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function provideOtherWaysToNameAClass(): array
    {
        return [
            'a docblock type' => ['NamedInADocblock'],
            'a full name with no import' => ['NamedByItsFullName'],
            'a class constant' => ['NamedAsAClassConstant'],
            'an attribute' => ['NamedInAnAttribute'],
            'an aliased import' => ['NamedThroughAnAlias'],
            'an instanceof check' => ['NamedInAnInstanceofCheck'],
            'a catch type' => ['NamedInACatch'],
            'a new' => ['NamedInANew'],
            'a static call' => ['NamedInAStaticCall'],
            'a parent class' => ['NamedAsAParent'],
            'an interface' => ['NamedAsAnInterface'],
            'a return type' => ['NamedAsAReturnType'],
            'a property type' => ['NamedAsAPropertyType'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function provideUnmappedClasses(): array
    {
        return [
            'a folder kind the layers do not name' => ['UnmappedKind', 'Billing\Gateways\InvoiceGateway'],
            'a folder inside a module named like a kind' => ['ModuleNamedLikeAKind', 'Foundation\Notifications\Gateways\InvoiceGateway'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function provideInwardDependencies(): array
    {
        return [
            'IO on a use case' => ['IoOnUseCase'],
            'IO on an entity' => ['IoOnEntity'],
            'a use case on an entity' => ['UseCaseOnEntity'],
            'an entity on its own exception' => ['EntityOnEntity'],
            'a use case on an aggregate' => ['UseCaseOnUseCase'],
            'a use case on a model' => ['UseCaseOnModel'],
            'every use-case kind on an interactor' => ['EveryUseCaseKindOnAUseCase'],
        ];
    }

    /** @return array<string, array{list<Expression>, int}> */
    public static function provideLayerFloors(): array
    {
        return [
            'entities' => [[new ResideInOneOfTheseNamespaces(...LesilyArchitecture::entities(self::APP, LesilyArchitecture::MODULES)), new NotResideInTheseNamespaces(...LesilyArchitecture::io(self::APP, LesilyArchitecture::MODULES))], 100],
            'use cases' => [[new ResideInOneOfTheseNamespaces(...LesilyArchitecture::useCases(self::APP, LesilyArchitecture::MODULES)), new NotResideInTheseNamespaces(...LesilyArchitecture::io(self::APP, LesilyArchitecture::MODULES))], 380],
            'IO' => [[new ResideInOneOfTheseNamespaces(...LesilyArchitecture::io(self::APP, LesilyArchitecture::MODULES))], 120],
        ];
    }

    protected function assertNoClassUnmapped(int $unmapped): void
    {
        $this->assertGreaterThan(0, $this->classFilesRead, 'no class file was read');
        $this->assertSame(0, $unmapped);
    }
}
