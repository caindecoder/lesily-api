<?php

namespace Tests\Feature\PlatformAdmin;

use Filament\Facades\Filament;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use App\Foundation\Http\Middleware\RecordAccessOutcome;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use App\Foundation\Http\Middleware\AuthenticatePlatformAdmin;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

class RunEveryStaffConsoleRequestThroughItsMiddlewareTest extends PlatformAdminTestCase
{
    // Happy
    // Laravel switches the forgery check off under tests, so no request can show it missing.
    #[Test]
    public function when_the_console_is_set_up_then_every_page_runs_its_middleware_in_order(): void
    {
        // Given the staff console as the app registers it
        $panel = Filament::getDefaultPanel();

        // When its middleware is read
        [$middleware, $authMiddleware] = [$panel->getMiddleware(), $panel->getAuthMiddleware()];

        // Then every page runs the session, cookie, forgery and access-log middleware in order, behind the staff check
        $this->assertSame([
            'panel:admin',
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            AuthenticateSession::class,
            ShareErrorsFromSession::class,
            PreventRequestForgery::class,
            SubstituteBindings::class,
            DisableBladeIconComponents::class,
            DispatchServingFilamentEvent::class,
            RecordAccessOutcome::class,
        ], $middleware);
        $this->assertSame([AuthenticatePlatformAdmin::class], $authMiddleware);
    }
}
