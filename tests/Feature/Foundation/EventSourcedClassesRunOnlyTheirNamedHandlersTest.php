<?php

namespace Tests\Feature\Foundation;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Spatie\BetterTypes\Method;
use Spatie\BetterTypes\Handlers;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;
use Spatie\EventSourcing\AggregateRoots\AggregatePartial;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use Spatie\EventSourcing\EventHandlers\Projectors\EventQuery;

/**
 * The event library hands a stored event to every public or protected method that
 * takes it alone, whatever the method is called. So in a projector, reactor or
 * aggregate only the handler named for an event takes it alone, and on an
 * aggregate only a public method takes a command alone.
 */
class EventSourcedClassesRunOnlyTheirNamedHandlersTest extends FoundationTestCase
{
    protected const int EVENT_SOURCED_CLASSES_AT_LEAST = 30;

    protected const int HANDLERS_AT_LEAST = 100;

    protected const int EVENTS_AT_LEAST = 50;

    protected const int COMMANDS_AT_LEAST = 60;

    protected const int COMMAND_METHODS_AT_LEAST = 15;

    protected const array HANDLER_PREFIXES = ['on', 'apply'];

    protected const array SKIPPED_ON_AGGREGATES = ['handleCommand', 'recordThat', 'apply', 'tap'];

    // Happy
    #[Test]
    public function when_the_event_sourced_classes_are_walked_then_the_library_would_hand_each_event_only_to_its_named_handler(): void
    {
        // Given every projector, reactor and aggregate, and one of every stored event
        $classes = $this->eventSourcedClasses();
        $events = $this->oneOfEach($this->concreteClasses(fn (string $class): bool => is_subclass_of($class, ShouldBeStored::class)));

        // When the library's own matcher says which methods it would hand each event
        $methods = $this->methodsHandedAnEvent($classes, $events);

        // Then the walk read the classes and events, and each such method is the handler named for its event
        $this->assertWalkedAndOnlyNamedHandlersRun($classes, $events, $methods);
    }

    #[Test]
    public function when_the_aggregates_are_walked_then_no_protected_method_takes_only_a_command(): void
    {
        // Given every aggregate and one of every command
        $aggregates = array_values(array_filter($this->eventSourcedClasses(), fn (string $class): bool => is_subclass_of($class, AggregateRoot::class)));
        $commands = $this->oneOfEach($this->concreteClasses(fn (string $class): bool => str_contains($class, '\\UseCases\\Commands\\')));

        // When the library's own matcher says which methods it would hand each command
        $methods = $this->methodsHandedACommand($aggregates, $commands);

        // Then the walk read the commands and their entry points, and every such method is public
        $this->assertGreaterThanOrEqual(self::COMMANDS_AT_LEAST, count($commands));
        $this->assertGreaterThanOrEqual(self::COMMAND_METHODS_AT_LEAST, count(array_filter($methods)));
        $this->assertSame([], array_keys(array_filter($methods, fn (bool $isPublic): bool => ! $isPublic)));
    }

    /**
     * Every projector, reactor and aggregate under app/, found by what it extends.
     *
     * @return list<class-string>
     */
    protected function eventSourcedClasses(): array
    {
        return array_values(array_filter(
            $this->appClasses(),
            fn (string $class): bool => is_subclass_of($class, Projector::class) || is_subclass_of($class, Reactor::class) || is_subclass_of($class, AggregateRoot::class),
        ));
    }

    /**
     * Every class a file under app/ declares.
     *
     * @return list<class-string>
     */
    protected function appClasses(): array
    {
        $classes = [];

        foreach (File::allFiles(app_path()) as $splFileInfo) {
            $class = 'App\\'.str_replace(['/', '\\\\', '.php'], ['\\', '\\', ''], $splFileInfo->getRelativePathname());

            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    /**
     * @param  list<class-string>  $classes
     * @return list<object>
     */
    protected function oneOfEach(array $classes): array
    {
        return array_map(fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor(), $classes);
    }

    /**
     * The classes under app/ that can be built and that the filter keeps.
     *
     * @param  callable(class-string): bool  $filter
     * @return list<class-string>
     */
    protected function concreteClasses(callable $filter): array
    {
        return array_values(array_filter(
            $this->appClasses(),
            fn (string $class): bool => $filter($class) && ! (new ReflectionClass($class))->isAbstract(),
        ));
    }

    /**
     * Each method the library would hand an event, as "Class::method(Type)" => whether it is named for every event it would get.
     *
     * @param  list<class-string>  $classes
     * @param  list<object>  $events
     * @return array<string, bool>
     */
    protected function methodsHandedAnEvent(array $classes, array $events): array
    {
        $methods = [];

        foreach ($classes as $class) {
            foreach ($events as $event) {
                foreach (array_keys($this->methodsTheLibraryHands($class, $event)) as $name) {
                    $handlerNames = array_map(fn (string $prefix): string => $prefix.class_basename($event), self::HANDLER_PREFIXES);
                    $signature = $this->signatureOf($class, $name);
                    $methods[$signature] = ($methods[$signature] ?? true) && in_array($name, $handlerNames, true);
                }
            }
        }

        ksort($methods);

        return $methods;
    }

    /**
     * The methods the library's matcher picks for this input, as name => whether it is public: public or
     * protected, exactly one parameter that is not nullable and accepts it; on an aggregate, minus the names
     * the library skips.
     *
     * @param  class-string  $class
     * @return array<string, bool>
     */
    protected function methodsTheLibraryHands(string $class, object $input): array
    {
        $handlers = Handlers::new($class)->public()->protected()->reject(fn (Method $method): bool => $method->accepts(null));

        if (is_subclass_of($class, AggregateRoot::class)) {
            $handlers = $handlers->reject(fn (Method $method): bool => in_array($method->getName(), self::SKIPPED_ON_AGGREGATES, true));
        }

        $methods = [];

        foreach ($handlers->accepts($input)->all() as $method) {
            $methods[$method->getName()] = $method->isPublic();
        }

        return $methods;
    }

    /**
     * @param  class-string  $class
     */
    protected function signatureOf(string $class, string $name): string
    {
        $reflectionType = ((new ReflectionMethod($class, $name))->getParameters()[0] ?? null)?->getType();
        $type = $reflectionType instanceof ReflectionNamedType ? class_basename($reflectionType->getName()) : (string) $reflectionType;

        return class_basename($class)."::{$name}({$type})";
    }

    /**
     * @param  list<class-string>  $classes
     * @param  list<object>  $events
     * @param  array<string, bool>  $methods
     */
    protected function assertWalkedAndOnlyNamedHandlersRun(array $classes, array $events, array $methods): void
    {
        $this->assertGreaterThanOrEqual(self::EVENT_SOURCED_CLASSES_AT_LEAST, count($classes));
        $this->assertGreaterThanOrEqual(self::EVENTS_AT_LEAST, count($events));
        $this->assertGreaterThanOrEqual(self::HANDLERS_AT_LEAST, count(array_filter($methods)));
        $this->assertSame([], array_keys(array_filter($methods, fn (bool $isNamedHandler): bool => ! $isNamedHandler)));
        $this->assertSame([], $this->eventReceiversOutsideTheWalk(), 'An aggregate partial or an event query receives events too: widen this walk before adding one.');
    }

    /**
     * The library's two other event receivers, which this walk does not read; none exists yet.
     *
     * @return list<class-string>
     */
    protected function eventReceiversOutsideTheWalk(): array
    {
        return array_values(array_filter(
            $this->appClasses(),
            fn (string $class): bool => is_subclass_of($class, AggregatePartial::class) || is_subclass_of($class, EventQuery::class),
        ));
    }

    /**
     * Each aggregate method the library would hand a command, as "Class::method(Type)" => whether it is public.
     *
     * @param  list<class-string>  $aggregates
     * @param  list<object>  $commands
     * @return array<string, bool>
     */
    protected function methodsHandedACommand(array $aggregates, array $commands): array
    {
        $methods = [];

        foreach ($aggregates as $aggregate) {
            foreach ($commands as $command) {
                foreach ($this->methodsTheLibraryHands($aggregate, $command) as $name => $isPublic) {
                    $methods[$this->signatureOf($aggregate, $name)] = $isPublic;
                }
            }
        }

        ksort($methods);

        return $methods;
    }
}
