<?php

namespace App\Foundation\AccessLog\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Auth\Authenticatable;
use App\Foundation\AccessLog\Enums\AccessEvent;
use App\Foundation\AccessLog\Enums\AccessEventReason;
use App\Foundation\AccessLog\UseCases\AccessLogRecorder;
use App\Foundation\RolesPermissions\Services\PlatformAdminAllowlist;

/**
 * The staff console's sign-ins, which Filament performs, noted for the access log
 * as platform rows.
 */
class NoteStaffConsoleSignIns
{
    public function __construct(
        protected AccessLogRecorder $accessLogRecorder,
        protected PlatformAdminAllowlist $platformAdminAllowlist,
    ) {}

    public function handleLogin(Login $login): void
    {
        $this->accessLogRecorder->noteOnThePlatform(AccessEvent::LoginSucceeded, null, $this->userOf($login->user));
    }

    public function handleFailed(Failed $failed): void
    {
        $user = $this->userOf($failed->user);
        $this->accessLogRecorder->noteOnThePlatform(AccessEvent::LoginFailed, $this->reasonFor($user), $user);
    }

    public function handleLogout(Logout $logout): void
    {
        $this->accessLogRecorder->noteOnThePlatform(AccessEvent::LoggedOut, null, $this->userOf($logout->user));
    }

    protected function userOf(?Authenticatable $authenticatable): ?User
    {
        return $authenticatable instanceof User ? $authenticatable : null;
    }

    protected function reasonFor(?User $user): AccessEventReason
    {
        return match (true) {
            $user === null => AccessEventReason::UnknownAccount,
            ! $this->platformAdminAllowlist->includes($user->getKey()) => AccessEventReason::NotStaff,
            default => AccessEventReason::WrongPassword,
        };
    }
}
