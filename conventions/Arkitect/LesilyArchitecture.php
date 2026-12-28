<?php

namespace Conventions\Arkitect;

use Arkitect\ClassSet;
use Arkitect\Rules\Rule;
use Spatie\LaravelData\Data;
use Illuminate\Console\Command;
use Arkitect\Rules\DSL\ArchRule;
use Arkitect\Expression\Expression;
use Arkitect\Expression\ForClasses\IsA;
use Illuminate\Http\Resources\Json\JsonResource;
use Arkitect\Expression\ForClasses\HaveNameMatching;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use Arkitect\Expression\ForClasses\NotResideInTheseNamespaces;
use Arkitect\Expression\ForClasses\NotDependsOnTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;

class LesilyArchitecture
{
    public const ENTITY_KINDS = ['Entities', 'Events', 'Enums'];

    public const IN_THEIR_OWN_FOLDER = 'live in their own folder';

    public const USE_CASE_KINDS = [
        'UseCases', 'Aggregates', 'Projectors', 'Reactors', 'Exceptions', 'Notifications', 'Mail',
        'Services', 'Values', 'Listeners', 'Totp', 'Support', 'Actions', 'Channels',
    ];

    public static function classSet(string $directory): ClassSet
    {
        return ClassSet::fromDir($directory)
            ->excludePath('*ServiceProvider.php')
            ->excludePath('Providers/*')
            ->excludePath('Foundation/EventStore/*')
            ->excludePath('Foundation/Database/*');
    }

    /** @return list<ArchRule> */
    public static function rules(string $root): array
    {
        $entities = self::entities($root);
        $useCases = self::useCases($root);
        $io = self::io($root);

        return [
            Rule::allClasses()
                ->that(new HaveNameMatching('*'))
                ->should(new ResideInOneOfTheseNamespaces(...$entities, ...$useCases, ...$io))
                ->because('every class sits in a layer, or is wiring outside the law'),
            Rule::allClasses()
                // Laravel's user model: its framework hooks (password reset, panel access) name outer classes.
                ->except("{$root}\\Models\\User")
                ->that(new ResideInOneOfTheseNamespaces(...$entities))
                ->andThat(new NotResideInTheseNamespaces(...$io))
                ->should(new NotDependsOnTheseNamespaces([...$useCases, ...$io], $entities))
                ->because('dependencies point inward: an entity depends on no use case and no IO class'),
            Rule::allClasses()
                ->that(new ResideInOneOfTheseNamespaces(...$useCases))
                ->andThat(new NotResideInTheseNamespaces(...$io))
                ->should(new NotDependsOnTheseNamespaces($io))
                ->because('dependencies point inward: a use case depends on no IO class'),
            ...self::placementRules($root),
        ];
    }

    /** @return array<string, array{non-empty-list<Expression>, string}> */
    public static function placements(string $root): array
    {
        return [
            'interactors' => [[new HaveNameMatching('*Interactor')], "{$root}\\*\\UseCases\\Interactors"],
            'commands' => [[new IsA(Data::class), new HaveNameMatching('*Command')], "{$root}\\*\\UseCases\\Commands"],
            'controllers' => [[new HaveNameMatching('*Controller')], "{$root}\\*\\IO\\Http\\Controllers"],
            'resources' => [[new IsA(JsonResource::class)], "{$root}\\*\\IO\\Http\\Resources"],
            'projectors' => [[new IsA(Projector::class)], "{$root}\\*\\Projectors"],
            'reactors' => [[new IsA(Reactor::class)], "{$root}\\*\\Reactors"],
            'console commands' => [[new IsA(Command::class)], "{$root}\\*\\IO\\Console"],
        ];
    }

    /** @return list<ArchRule> */
    protected static function placementRules(string $root): array
    {
        $rules = [];
        foreach (self::placements($root) as $kind => [$selectors, $folder]) {
            $thatParser = $kind === 'controllers'
                // Laravel's scaffold base controller, outside any module.
                ? Rule::allClasses()->except("{$root}\\Http\\Controllers\\Controller")
                : Rule::allClasses();
            $andThatShouldParser = $thatParser->that(array_shift($selectors));
            foreach ($selectors as $expression) {
                $andThatShouldParser = $andThatShouldParser->andThat($expression);
            }
            $rules[] = $andThatShouldParser->should(new ResideInOneOfTheseNamespaces($folder))->because("{$kind} ".self::IN_THEIR_OWN_FOLDER);
        }

        return $rules;
    }

    /** @return list<string> */
    public static function entities(string $root): array
    {
        return [...self::kinds($root, self::ENTITY_KINDS), "{$root}\\Models"];
    }

    /** @return list<string> */
    public static function useCases(string $root): array
    {
        return self::kinds($root, self::USE_CASE_KINDS);
    }

    /** @return list<string> */
    public static function io(string $root): array
    {
        return ["{$root}\\*\\IO", "{$root}\\Foundation\\Http", "{$root}\\Http"];
    }

    /**
     * @param  list<string>  $kinds
     * @return list<string>
     */
    protected static function kinds(string $root, array $kinds): array
    {
        return array_map(fn (string $kind): string => "{$root}\\*\\{$kind}", $kinds);
    }
}
