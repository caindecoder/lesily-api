<?php

namespace App\Foundation\AccessLog;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use App\Foundation\AccessLog\IO\Console\PruneAccessLog;
use App\Foundation\AccessLog\Listeners\NoteStaffConsoleSignIns;

class FoundationAccessLogServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(Login::class, [NoteStaffConsoleSignIns::class, 'handleLogin']);
        Event::listen(Failed::class, [NoteStaffConsoleSignIns::class, 'handleFailed']);
        Event::listen(Logout::class, [NoteStaffConsoleSignIns::class, 'handleLogout']);

        if ($this->app->runningInConsole()) {
            $this->commands([PruneAccessLog::class]);
        }
    }
}
