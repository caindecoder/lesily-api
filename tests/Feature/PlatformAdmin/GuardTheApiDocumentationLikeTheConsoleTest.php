<?php

namespace Tests\Feature\PlatformAdmin;

use Filament\Panel;
use Illuminate\Routing\Route;
use Filament\Facades\Filament;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Test;

class GuardTheApiDocumentationLikeTheConsoleTest extends PlatformAdminTestCase
{
    protected const array DOCS_ROUTE_NAMES = [
        'l5-swagger.default.api',
        'l5-swagger.default.docs',
        'l5-swagger.default.asset',
        'l5-swagger.default.oauth2_callback',
    ];

    // Happy
    #[Test]
    public function when_the_api_documentation_routes_are_read_then_each_carries_the_consoles_gate(): void
    {
        // Given the routes the application registers

        // When the API documentation's routes are read
        $routes = $this->docsRoutes();

        // Then each sits on the console's domain and runs every middleware the console runs, in the console's order
        $this->assertCarriesTheConsoleGate($routes);
    }

    /**
     * @return list<Route>
     */
    protected function docsRoutes(): array
    {
        $router = $this->app->make(Router::class);

        return array_values(array_filter(array_map(
            fn (string $name) => $router->getRoutes()->getByName($name),
            self::DOCS_ROUTE_NAMES,
        )));
    }

    /**
     * @param  list<Route>  $routes
     */
    protected function assertCarriesTheConsoleGate(array $routes): void
    {
        $router = $this->app->make(Router::class);
        $panel = Filament::getPanel('admin');
        $this->assertInstanceOf(Panel::class, $panel);
        $consoleGate = [
            ...$panel->getMiddleware(),
            ...$panel->getAuthMiddleware(),
            $panel->getMultiFactorAuthenticationRequiredMiddleware(),
        ];

        $this->assertCount(count(self::DOCS_ROUTE_NAMES), $routes);
        foreach ($routes as $route) {
            $this->assertSame(config('platform.panel_domain'), $route->getDomain());
            $this->assertSame($consoleGate, array_values(array_intersect($route->gatherMiddleware(), $consoleGate)));
        }
    }
}
