<?php

namespace App\Providers\Filament;

use Filament\Panel;
use Livewire\Livewire;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Support\Facades\Route;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use App\Companies\IO\Filament\Pages\ListAllCompanies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use App\Companies\IO\Filament\Pages\ViewCompanyDetail;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use App\Foundation\Http\Middleware\RecordAccessOutcome;
use Filament\Http\Middleware\DisableBladeIconComponents;
use App\Billing\Invoices\IO\Filament\Pages\ReviewInvoice;
use App\Companies\IO\Filament\Pages\ViewPlatformDashboard;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use App\Compliance\Dsar\IO\Filament\Pages\ListDsarRequests;
use App\Compliance\Dsar\IO\Filament\Pages\ReviewDsarRequest;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use App\Foundation\Http\Middleware\AuthenticatePlatformAdmin;
use App\Billing\Invoices\IO\Filament\Pages\ListCompanyInvoices;
use App\Companies\IO\Filament\Pages\ListOwnershipTransferCases;
use App\Foundation\AuditTrail\IO\Filament\Pages\ListAuditTrail;
use App\Companies\IO\Filament\Pages\ReviewOwnershipTransferCase;
use App\Compliance\Breach\IO\Filament\Pages\ListBreachIncidents;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use App\Compliance\Breach\IO\Filament\Pages\ReviewBreachIncident;
use App\Foundation\Auth\IO\Filament\Pages\SignInToTheStaffConsole;

class AdminPanelProvider extends PanelProvider
{
    public function register(): void
    {
        parent::register();

        Livewire::setUpdateRoute(function (array $handle, string $path) {
            $route = Route::post($path, $handle);
            $route->domain(config('platform.panel_domain'));
            $route->middleware(RecordAccessOutcome::class);

            return $route;
        });
    }

    public function boot(): void
    {
        Textarea::configureUsing(function (Textarea $textarea): void {
            $textarea->trim();
        });
        TextInput::configureUsing(function (TextInput $textInput): void {
            $textInput->trim(fn (): bool => ! $textInput->isPassword());
        });
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->domain(config('platform.panel_domain'))
            ->path('')
            ->login(SignInToTheStaffConsole::class)
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
            ], isRequired: true)
            ->brandName('Lesily')
            ->colors([
                'primary' => Color::hex('#0D9488'),
            ])
            ->pages([
                ViewPlatformDashboard::class,
                ListAllCompanies::class,
                ViewCompanyDetail::class,
                ListCompanyInvoices::class,
                ReviewInvoice::class,
                ListOwnershipTransferCases::class,
                ReviewOwnershipTransferCase::class,
                ListDsarRequests::class,
                ReviewDsarRequest::class,
                ListBreachIncidents::class,
                ReviewBreachIncident::class,
                ListAuditTrail::class,
            ])
            ->middleware([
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
            ])
            ->authMiddleware([
                AuthenticatePlatformAdmin::class,
            ], isPersistent: true);
    }
}
