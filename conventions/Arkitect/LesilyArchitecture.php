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
use Arkitect\Expression\ForClasses\NotDependsOnTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;

class LesilyArchitecture
{
    public const MODULES = [
        'Billing\Invoices', 'Billing\Subscriptions', 'Companies', 'Companies\Memberships',
        'Compliance\Breach', 'Compliance\Dsar', 'Compliance\Privacy', 'Consent', 'Foundation',
        'Foundation\AccessLog', 'Foundation\AuditTrail', 'Foundation\Auth', 'Foundation\Billing',
        'Foundation\CountryConfig', 'Foundation\Health', 'Foundation\Notifications', 'Foundation\RolesPermissions',
    ];

    public const ENTITY_KINDS = ['Entities', 'Events', 'Enums'];

    public const USE_CASE_KINDS = [
        'UseCases', 'Aggregates', 'Projectors', 'Reactors', 'Exceptions', 'Notifications', 'Mail',
        'Services', 'Values', 'Listeners', 'Totp', 'Support', 'Actions', 'Channels',
    ];

    public const IN_THEIR_OWN_FOLDER = 'live in their own folder';

    public static function classSet(string $directory): ClassSet
    {
        return ClassSet::fromDir($directory);
    }

    /**
     * @param  list<string>  $modules
     * @return list<ArchRule>
     */
    public static function rules(string $root, array $modules): array
    {
        $entities = self::entities($root, $modules);
        $useCases = self::useCases($root, $modules);
        $io = self::io($root, $modules);

        return [
            Rule::allClasses()
                ->except(...self::wiring($root, $modules))
                ->that(new HaveNameMatching('*'))
                ->should(new ResideInOneOfTheseNamespaces(...$entities, ...$useCases, ...$io))
                ->because('every class sits in a layer, or is wiring outside the law'),
            Rule::allClasses()
                // Laravel's user model: its framework hooks (password reset, panel access) name outer classes.
                ->except("{$root}\\Models\\User")
                ->that(new ResideInOneOfTheseNamespaces(...$entities))
                ->should(new NotDependsOnTheseNamespaces([...$useCases, ...$io]))
                ->because('dependencies point inward: an entity depends on no use case and no IO class'),
            Rule::allClasses()
                ->that(new ResideInOneOfTheseNamespaces(...$useCases))
                ->should(new NotDependsOnTheseNamespaces($io))
                ->because('dependencies point inward: a use case depends on no IO class'),
            ...self::placementRules($root, $modules),
        ];
    }

    /**
     * @param  list<string>  $modules
     * @return array<string, array{non-empty-list<Expression>, list<string>}>
     */
    public static function placements(string $root, array $modules): array
    {
        return [
            'interactors' => [[new HaveNameMatching('*Interactor')], self::inEveryModule($root, $modules, 'UseCases\Interactors')],
            'commands' => [[new IsA(Data::class), new HaveNameMatching('*Command')], self::inEveryModule($root, $modules, 'UseCases\Commands')],
            'controllers' => [[new HaveNameMatching('*Controller')], self::inEveryModule($root, $modules, 'IO\Http\Controllers')],
            'resources' => [[new IsA(JsonResource::class)], self::inEveryModule($root, $modules, 'IO\Http\Resources')],
            'projectors' => [[new IsA(Projector::class)], self::inEveryModule($root, $modules, 'Projectors')],
            'reactors' => [[new IsA(Reactor::class)], self::inEveryModule($root, $modules, 'Reactors')],
            'console commands' => [[new IsA(Command::class)], self::inEveryModule($root, $modules, 'IO\Console')],
        ];
    }

    /**
     * @param  list<string>  $modules
     * @return list<string>
     */
    public static function entities(string $root, array $modules): array
    {
        return [...self::kinds($root, $modules, self::ENTITY_KINDS), "{$root}\\Models"];
    }

    /**
     * @param  list<string>  $modules
     * @return list<string>
     */
    public static function useCases(string $root, array $modules): array
    {
        return self::kinds($root, $modules, self::USE_CASE_KINDS);
    }

    /**
     * @param  list<string>  $modules
     * @return list<string>
     */
    public static function io(string $root, array $modules): array
    {
        return [...self::inEveryModule($root, $modules, 'IO'), "{$root}\\Foundation\\Http", "{$root}\\Http"];
    }

    /**
     * @param  list<string>  $modules
     * @return list<string>
     */
    public static function wiring(string $root, array $modules): array
    {
        return [
            "{$root}\\Providers",
            "{$root}\\Foundation\\EventStore",
            "{$root}\\Foundation\\Database",
            ...array_map(fn (string $module): string => "{$root}\\{$module}\\".str_replace('\\', '', $module).'ServiceProvider', $modules),
        ];
    }

    /**
     * @param  list<string>  $modules
     * @return list<ArchRule>
     */
    protected static function placementRules(string $root, array $modules): array
    {
        $rules = [];
        foreach (self::placements($root, $modules) as $kind => [$selectors, $folders]) {
            $thatParser = $kind === 'controllers'
                // Laravel's scaffold base controller, outside any module.
                ? Rule::allClasses()->except("{$root}\\Http\\Controllers\\Controller")
                : Rule::allClasses();
            $andThatShouldParser = $thatParser->that(array_shift($selectors));
            foreach ($selectors as $expression) {
                $andThatShouldParser = $andThatShouldParser->andThat($expression);
            }
            $rules[] = $andThatShouldParser->should(new ResideInOneOfTheseNamespaces(...$folders))->because("{$kind} ".self::IN_THEIR_OWN_FOLDER);
        }

        return $rules;
    }

    /**
     * A kind folder that is itself a module (Foundation's Notifications) is that module, not the kind.
     *
     * @param  list<string>  $modules
     * @param  list<string>  $kinds
     * @return list<string>
     */
    protected static function kinds(string $root, array $modules, array $kinds): array
    {
        $namespaces = [];
        foreach ($modules as $module) {
            foreach ($kinds as $kind) {
                if (! in_array("{$module}\\{$kind}", $modules, true)) {
                    $namespaces[] = "{$root}\\{$module}\\{$kind}";
                }
            }
        }

        return $namespaces;
    }

    /**
     * @param  list<string>  $modules
     * @return list<string>
     */
    protected static function inEveryModule(string $root, array $modules, string $folder): array
    {
        return array_map(fn (string $module): string => "{$root}\\{$module}\\{$folder}", $modules);
    }
}
